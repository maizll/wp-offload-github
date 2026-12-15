<?php
/**
 * Offload 核心：元数据生成后转存（原图 + 全部缩略图）、URL 替换、文章内容改写、
 * 安全删除本地文件、批量转存、失败重试、日志、媒体库列、WP-CLI。
 * 替代原版 wp_handle_upload + unlink 的脆弱流程。
 */

if (!defined('ABSPATH')) exit;

const WOGH_META   = '_wogh_cdn_url';
const WOGH_SIZES  = '_wogh_cdn_sizes';
const WOGH_FAILED = '_wogh_fail';
const WOGH_LOCK   = 'wogh_offload_lock';

/* ── 日志 / 锁 / 最近错误 ── */

function wogh_log($msg) {
    $logs = get_option('wogh_logs', array());
    if (!is_array($logs)) $logs = array();
    array_unshift($logs, array('t' => gmdate('Y-m-d H:i:s'), 'm' => (string)$msg));
    update_option('wogh_logs', array_slice($logs, 0, 100), false);
}

function wogh_lock() {
    if (get_transient(WOGH_LOCK)) return false;
    set_transient(WOGH_LOCK, time(), 90);
    // 请求被中断/致命错误终止时也释放锁，避免刷新页面后卡在"正在运行"
    if (!defined('WOGH_LOCK_SHUTDOWN')) {
        define('WOGH_LOCK_SHUTDOWN', true);
        register_shutdown_function('wogh_unlock');
    }
    return true;
}
function wogh_unlock() { delete_transient(WOGH_LOCK); }

const WOGH_FAIL_MAX = 3;    // 可重试失败最多尝试次数
const WOGH_FAIL_SKIP = 99;  // 永久跳过（本地文件不存在 / 非图片 / 重试超限）

/** 归一化失败计数：旧版本存的时间戳一律按 1 次计 */
function wogh_fail_attempts($id) {
    $v = get_post_meta($id, WOGH_FAILED, true);
    if ($v === '' || $v === false) return 0;
    if ((int)$v === WOGH_FAIL_SKIP) return WOGH_FAIL_SKIP;
    $n = (int)$v;
    return ($n >= 1 && $n <= WOGH_FAIL_MAX) ? $n : 1;
}

/** 记录失败：$permanent=true 直接永久跳过；否则尝试次数 +1，达到上限也转永久跳过 */
function wogh_mark_failed($id, $permanent = false) {
    if ($permanent) {
        update_post_meta($id, WOGH_FAILED, WOGH_FAIL_SKIP);
        return WOGH_FAIL_SKIP;
    }
    $n = wogh_fail_attempts($id);
    if ($n === WOGH_FAIL_SKIP) return WOGH_FAIL_SKIP;
    $n++;
    if ($n > WOGH_FAIL_MAX) { update_post_meta($id, WOGH_FAILED, WOGH_FAIL_SKIP); return WOGH_FAIL_SKIP; }
    update_post_meta($id, WOGH_FAILED, $n);
    return $n;
}

/** 一次性迁移旧的失败时间戳 → 尝试次数 1 */
function wogh_migrate_failed_meta() {
    if (get_option('wogh_fail_migrated', '0') === '1') return;
    global $wpdb;
    $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->postmeta} SET meta_value = '1' WHERE meta_key = %s AND CAST(meta_value AS UNSIGNED) > %d AND meta_value <> '99'",
        WOGH_FAILED, WOGH_FAIL_MAX
    ));
    update_option('wogh_fail_migrated', '1', false);
}
add_action('admin_init', 'wogh_migrate_failed_meta');

function wogh_last_error($error = null, $id = null) {
    if ($error === null) return get_option('wogh_last_error', null);
    if ($error === '') { delete_option('wogh_last_error'); return; }
    update_option('wogh_last_error', array(
        'time' => gmdate('Y-m-d H:i:s'),
        'id'   => (int)$id,
        'msg'  => is_wp_error($error) ? $error->get_error_message() : (string)$error,
    ), false);
}

/* ── 批量转存核心 ──
 * 一次 AJAX 批次内把所有附件的所有文件（原图+缩略图）收集起来走一次 Git Data API 提交，
 * 大幅减少 API 往返；单附件新上传也复用同一路径。
 */

/** 收集一个附件的全部本地文件：['full'=>path, 'thumbnail'=>path, ...] */
function wogh_collect_files($attachment_id) {
    $file = get_attached_file($attachment_id);
    if (!$file || !file_exists($file)) return new WP_Error('wogh_file', '本地文件不存在 #' . $attachment_id);
    $meta = wp_get_attachment_metadata($attachment_id);
    $files = array('full' => $file);
    if (is_array($meta) && !empty($meta['sizes'])) {
        $dir = dirname($file);
        foreach ($meta['sizes'] as $key => $info) {
            if (empty($info['file'])) continue;
            $sf = $dir . '/' . $info['file'];
            if (file_exists($sf)) $files[$key] = $sf;
        }
    }
    return array('file' => $file, 'meta' => is_array($meta) ? $meta : array(), 'files' => $files);
}

/**
 * 批量转存多个附件。返回 [id => url|WP_Error]（已转存过的直接返回已有 url，不重传）。
 */
function wogh_offload_ids(array $ids) {
    $results = array();
    if (!wogh_is_on()) {
        foreach ($ids as $id) $results[$id] = new WP_Error('wogh_off', '插件未启用（自动转存开关关闭）');
        return $results;
    }
    if (!wogh_is_configured()) {
        foreach ($ids as $id) $results[$id] = new WP_Error('wogh_conf', 'GitHub 未配置完整');
        return $results;
    }
    if (!wogh_lock()) {
        foreach ($ids as $id) $results[$id] = new WP_Error('wogh_lock', '另一个转存任务正在运行，请稍后再试');
        return $results;
    }

    try {
        $jobs = array();      // id => ['file'=>, 'meta'=>, 'files'=>]
        $all_files = array(); // local path => true（批次内去重）
        foreach ($ids as $id) {
            $id = (int)$id;
            $done = get_post_meta($id, WOGH_META, true);
            if ($done) { $results[$id] = $done; continue; }

            $mime = get_post_mime_type($id);
            if (strpos((string)$mime, 'image/') !== 0) {
                wogh_mark_failed($id, true);
                $results[$id] = new WP_Error('wogh_mime', '非图片类型: ' . $mime);
                continue;
            }
            $col = wogh_collect_files($id);
            if (is_wp_error($col)) {
                wogh_mark_failed($id, true);   // 本地文件不存在 / 非图片 → 永久跳过，不再反复尝试
                wogh_last_error($col, $id);
                wogh_log("附件 #{$id} 已跳过: " . $col->get_error_message());
                $results[$id] = $col;
                continue;
            }
            $jobs[$id] = $col;
            foreach ($col['files'] as $lp) $all_files[$lp] = true;
        }

        if ($jobs) {
            $upload = wogh_github_upload_batch(array_keys($all_files));
            $ok_map = $upload['ok'];
            $fail_map = $upload['fail'];

            foreach ($jobs as $id => $job) {
                $sizes_map = array();
                $full_err = null;

                foreach ($job['files'] as $key => $lp) {
                    if (isset($ok_map[$lp])) {
                        $sizes_map[$key] = $ok_map[$lp];
                    } else {
                        $err = $fail_map[$lp] ?? new WP_Error('wogh_upload', '上传失败');
                        if ($key === 'full') { $full_err = $err; break; }
                        wogh_log("附件 #{$id} 尺寸 {$key} 转存失败: " . $err->get_error_message());
                    }
                }

                if ($full_err) {
                    $n = wogh_mark_failed($id);
                    wogh_last_error($full_err, $id);
                    $tail = ($n === WOGH_FAIL_SKIP) ? '（已达最大重试次数，永久跳过）' : "（第 {$n} 次）";
                    wogh_log("附件 #{$id} 转存失败{$tail}: " . $full_err->get_error_message());
                    $results[$id] = $full_err;
                    continue;
                }

                update_post_meta($id, WOGH_META, $sizes_map['full']);
                update_post_meta($id, WOGH_SIZES, $sizes_map);
                delete_post_meta($id, WOGH_FAILED);
                wogh_last_error('', 0);
                wogh_log("附件 #{$id} 转存成功（" . count($sizes_map) . " 个文件）: {$sizes_map['full']}");

                wogh_rewrite_content($id, $sizes_map);
                if (wogh_opt('delete_local', '0') === '1') {
                    wogh_delete_local($id, $job['file'], $job['meta'], $sizes_map['full']);
                }
                $results[$id] = $sizes_map['full'];
            }
        }
        return $results;
    } finally {
        wogh_unlock();
    }
}

/** 单个附件转存（新上传自动转存用） */
function wogh_offload_attachment($attachment_id) {
    $r = wogh_offload_ids(array((int)$attachment_id));
    $v = reset($r);
    return $v !== false ? $v : new WP_Error('wogh', '转存失败');
}

/* ── 文章内容 URL 改写（本地 → CDN）── */

function wogh_rewrite_content($attachment_id, $sizes_map) {
    if (wogh_opt('rewrite_content', '1') !== '1') return;
    global $wpdb;

    $uploads = wp_upload_dir();
    $baseurl = trailingslashit($uploads['baseurl']);
    $basedir = wp_normalize_path(trailingslashit($uploads['basedir']));
    $file    = get_attached_file($attachment_id);
    if (!$file) return;
    $rel = ltrim(str_replace($basedir, '', wp_normalize_path($file)), '/');

    $replace = array($baseurl . $rel => $sizes_map['full']);

    $meta = wp_get_attachment_metadata($attachment_id);
    if (!empty($meta['sizes'])) {
        foreach ($meta['sizes'] as $key => $info) {
            if (empty($info['file']) || empty($sizes_map[$key])) continue;
            $dir_rel = dirname($rel);
            $srel = ($dir_rel === '.' ? '' : trailingslashit($dir_rel)) . $info['file'];
            $replace[$baseurl . $srel] = $sizes_map[$key];
        }
    }

    foreach ($replace as $from => $to) {
        if ($from === $to) continue;
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->posts} SET post_content = REPLACE(post_content, %s, %s)
             WHERE post_content LIKE %s AND post_status NOT IN ('inherit','auto-draft','trash')",
            $from, $to, '%' . $wpdb->esc_like($from) . '%'
        ));
    }
}

/* ── 删除本地文件：先确认远端 200 才删 ── */

function wogh_delete_local($attachment_id, $file, $meta, $full_url) {
    $probe = wp_remote_head($full_url, array('timeout' => 20, 'redirection' => 5, 'user-agent' => 'wogh-wp-plugin'));
    $code = is_wp_error($probe) ? 0 : (int) wp_remote_retrieve_response_code($probe);
    if ($code !== 200) {
        wogh_log("附件 #{$attachment_id} 本地文件保留（远端暂不可访问 HTTP {$code}）");
        return;
    }
    @unlink($file);
    $dir  = dirname($file);
    $base = basename($file);
    $name = pathinfo($base, PATHINFO_FILENAME);
    $ext  = pathinfo($base, PATHINFO_EXTENSION);
    if (!empty($meta['sizes'])) {
        foreach ($meta['sizes'] as $info) {
            if (!empty($info['file'])) @unlink($dir . '/' . $info['file']);
        }
    }
    foreach (glob($dir . '/' . $name . '-*.' . $ext) ?: array() as $f) @unlink($f);
    wogh_log("附件 #{$attachment_id} 本地文件已删除");
}

/* ── 元数据生成完成后自动转存（原版此处会 unlink 本地文件）── */

add_filter('wp_generate_attachment_metadata', function ($metadata, $attachment_id) {
    if (wogh_is_on() && wogh_is_configured()) wogh_offload_attachment($attachment_id);
    return $metadata;
}, 10, 2);

/* ── 外链输出（CDN / 本站代理）── */

function wogh_final_url($id, $size = 'full') {
    $map = get_post_meta($id, WOGH_SIZES, true);
    $url = is_array($map) && isset($map[$size]) ? $map[$size] : get_post_meta($id, WOGH_META, true);
    if (!$url) return '';
    if (wogh_conf()['cdn'] === 'proxy') {
        $args = array('wogh_img' => $id);
        if ($size !== 'full') $args['size'] = $size;
        return add_query_arg($args, home_url('/'));
    }
    // 按当前外链配置重建（切换域名/jsDelivr/raw 后旧附件 URL 自动统一）
    $rebuilt = wogh_rebuild_url($url);
    return $rebuilt !== '' ? $rebuilt : $url;
}

/**
 * 统一/修复外链：覆盖
 *   - 文章内容（旧 jsDelivr/raw → 当前域名；本地 uploads URL → 对应 CDN URL）
 *   - 主题/插件 options（zibll_options、theme_mods、小工具、zibll 广告等，序列化安全）
 *   - postmeta / termmeta（主题封面、分类图、页面构建器数据，序列化安全）
 * 返回 ['posts'=>n,'options'=>n,'postmeta'=>n,'termmeta'=>n,'total'=>n]
 */
function wogh_unify_all_urls() {
    $conf = wogh_conf();
    if ($conf['cdn'] === 'proxy') return new WP_Error('wogh_proxy', '当前是本站代理模式，无需改写');
    global $wpdb;

    $old_bases = array_unique(array(
        'https://cdn.jsdelivr.net/gh/' . $conf['owner'] . '/' . $conf['repo'] . '@' . $conf['branch'] . '/',
        'https://raw.githubusercontent.com/' . $conf['owner'] . '/' . $conf['repo'] . '/' . $conf['branch'] . '/',
        'https://github.com/' . $conf['owner'] . '/' . $conf['repo'] . '/raw/' . $conf['branch'] . '/',
    ));
    $new_base = wogh_cdn_base();

    // 已转存附件的 本地 uploads URL → CDN URL 映射（原图 + 缩略图）
    $local_map = array();
    $ids = get_posts(array('post_type' => 'attachment', 'post_mime_type' => 'image', 'fields' => 'ids', 'numberposts' => -1,
        'meta_key' => WOGH_META, 'meta_compare' => 'EXISTS'));
    $up = wp_upload_dir();
    $baseurl = trailingslashit($up['baseurl']);
    $basedir = wp_normalize_path(trailingslashit($up['basedir']));
    foreach ($ids as $id) {
        $file = get_attached_file($id);
        if (!$file) continue;
        $rel  = ltrim(str_replace($basedir, '', wp_normalize_path($file)), '/');
        $smap = get_post_meta($id, WOGH_SIZES, true);
        if (!is_array($smap)) continue;
        if (isset($smap['full'])) $local_map[$baseurl . $rel] = wogh_final_url($id, 'full');
        $meta = wp_get_attachment_metadata($id);
        if (!empty($meta['sizes'])) {
            foreach ($meta['sizes'] as $k => $info) {
                if (empty($info['file']) || empty($smap[$k])) continue;
                $dir = dirname($rel);
                $srel = ($dir === '.' ? '' : trailingslashit($dir)) . $info['file'];
                $local_map[$baseurl . $srel] = wogh_final_url($id, $k);
            }
        }
    }

    $maps = compact('old_bases', 'new_base', 'local_map');

    // 字符串级改写：URL 逐个解析
    $rewrite = function ($str) use ($maps) {
        if (!is_string($str) || $str === '') return $str;
        if (strpos($str, '://') === false) return $str;
        foreach ($maps['old_bases'] as $ob) {
            if ($ob !== $maps['new_base'] && strpos($str, $ob) !== false) $str = str_replace($ob, $maps['new_base'], $str);
        }
        return preg_replace_callback('#https?://[^\s"\'<>()\\\\]+#', function ($m) use ($maps) {
            $u = $m[0];
            if (isset($maps['local_map'][$u])) return $maps['local_map'][$u];
            $rebuilt = wogh_rebuild_url($u);
            return ($rebuilt !== '' && $rebuilt !== $u) ? $rebuilt : $u;
        }, $str);
    };

    $walk = function ($v, &$changed) use (&$walk, $rewrite) {
        if (is_string($v)) {
            $n = $rewrite($v);
            if ($n !== $v) $changed++;
            return $n;
        }
        if (is_array($v)) {
            foreach ($v as $k => $x) $v[$k] = $walk($x, $changed);
        } elseif (is_object($v)) {
            foreach (get_object_vars($v) as $k => $x) $v->$k = $walk($x, $changed);
        }
        return $v;
    };

    $out = array('posts' => 0, 'options' => 0, 'postmeta' => 0, 'termmeta' => 0, 'total' => 0);

    // 1) 文章内容（SQL 前缀替换 + PHP 本地 URL 映射）
    foreach ($maps['old_bases'] as $ob) {
        if ($ob === $maps['new_base']) continue;
        $n = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->posts} SET post_content = REPLACE(post_content, %s, %s)
             WHERE post_content LIKE %s AND post_status NOT IN ('inherit','auto-draft','trash')",
            $ob, $maps['new_base'], '%' . $wpdb->esc_like($ob) . '%'
        ));
        $out['posts'] += (int)$n;
    }
    // 本地 URL 出现在文章里的情况（历史上没开内容改写 / 主题自己拼的）
    if ($local_map && method_exists($wpdb, 'get_results')) {
        $last_id = 0;
        while (true) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT ID, post_content FROM {$wpdb->posts}
                 WHERE ID > %d AND post_content LIKE %s AND post_status NOT IN ('inherit','auto-draft','trash','revision')
                 ORDER BY ID ASC LIMIT 100", $last_id, '%' . $wpdb->esc_like('/uploads/') . '%'
            ), ARRAY_A);
            if (!$rows) break;
            foreach ($rows as $row) {
                $last_id = (int)$row['ID'];
                $changed = 0;
                $newc = $walk($row['post_content'], $changed);
                if ($changed) {
                    $wpdb->update($wpdb->posts, array('post_content' => $newc), array('ID' => (int)$row['ID']));
                    $out['posts']++;
                }
            }
        }
    }

    // 2) wp_options（主题选项、widget、theme_mods；跳过 transient 和本插件选项）
    if (method_exists($wpdb, 'get_results')) {
        $names = $wpdb->get_col(
            "SELECT option_name FROM {$wpdb->options}
             WHERE option_name NOT LIKE '%transient%' AND option_name NOT LIKE 'wogh_%'
               AND (option_value LIKE '%cdn.jsdelivr.net%' OR option_value LIKE '%raw.githubusercontent.com%' OR option_value LIKE '%/uploads/%')"
        );
        foreach ((array)$names as $name) {
            $val = get_option($name);
            $changed = 0;
            $new = $walk($val, $changed);
            if ($changed) { update_option($name, $new); $out['options']++; }
            if ($out['options'] >= 500) break;
        }

        // 3) postmeta（主题/构建器 meta，序列化安全）
        $meta_keys = $wpdb->get_col(
            "SELECT DISTINCT meta_key FROM {$wpdb->postmeta}
             WHERE meta_key NOT LIKE '\\_edit%' AND meta_key NOT LIKE '\\_wogh\\_%'
               AND (meta_value LIKE '%cdn.jsdelivr.net%' OR meta_value LIKE '%raw.githubusercontent.com%' OR meta_value LIKE '%/uploads/%')"
        );
        foreach ((array)$meta_keys as $mk) {
            $ids2 = $wpdb->get_col($wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s
                 AND (meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s)", $mk,
                '%cdn.jsdelivr.net%', '%raw.githubusercontent.com%', '%/uploads/%'
            ));
            foreach ((array)$ids2 as $pid) {
                $val = get_post_meta((int)$pid, $mk, true);
                $changed = 0;
                $new = $walk($val, $changed);
                if ($changed) { update_post_meta((int)$pid, $mk, $new); $out['postmeta']++; }
            }
        }

        // 4) termmeta（分类/标签封面，子比分类图等）
        if (isset($wpdb->termmeta)) {
            $ids3 = $wpdb->get_col(
                "SELECT DISTINCT term_id FROM {$wpdb->termmeta}
                 WHERE meta_value LIKE '%cdn.jsdelivr.net%' OR meta_value LIKE '%raw.githubusercontent.com%' OR meta_value LIKE '%/uploads/%'"
            );
            foreach ((array)$ids3 as $tid) {
                $all = get_term_meta((int)$tid);
                if (!is_array($all)) continue;
                foreach ($all as $mk => $vals) {
                    foreach ((array)$vals as $v) {
                        $changed = 0;
                        $new = $walk($v, $changed);
                        if ($changed) { update_term_meta((int)$tid, $mk, $new); $out['termmeta']++; }
                    }
                }
            }
        }
    }

    $out['total'] = $out['posts'] + $out['options'] + $out['postmeta'] + $out['termmeta'];
    wogh_log("统一外链域名 → {$new_base}：文章 {$out['posts']}，选项 {$out['options']}，文章meta {$out['postmeta']}，分类meta {$out['termmeta']}");
    return $out;
}

/** 兼容旧调用 */
function wogh_unify_content_urls() {
    $r = wogh_unify_all_urls();
    return is_wp_error($r) ? $r : $r['posts'];
}

add_action('wp_ajax_wogh_unify_urls', function () {
    check_ajax_referer('wogh_ajax', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('权限不足');
    $r = wogh_unify_all_urls();
    if (is_wp_error($r)) wp_send_json_error($r->get_error_message());
    wp_send_json_success(array(
        'message' => "已统一外链：文章 {$r['posts']}、主题/插件选项 {$r['options']}、文章meta {$r['postmeta']}、分类meta {$r['termmeta']}",
        'urls' => $r['total'],
        'base' => wogh_cdn_base(),
    ));
});

add_filter('wp_get_attachment_url', function ($url, $id) {
    if (!get_post_meta($id, WOGH_META, true)) return $url;
    return wogh_final_url($id, 'full') ?: $url;
}, 10, 2);

add_filter('wp_get_attachment_image_src', function ($image, $id, $size, $icon) {
    if (!is_array($image)) return $image;
    $map = get_post_meta($id, WOGH_SIZES, true);
    if (!is_array($map) || !$map) return $image;
    $key = is_array($size) ? wogh_size_by_width($id, $size[0]) : $size;
    if (!isset($map[$key])) $key = 'full';
    $image[0] = wogh_final_url($id, $key) ?: $image[0];
    return $image;
}, 10, 4);

add_filter('wp_calculate_image_srcset', function ($sources, $size_array, $image_src, $image_meta, $id) {
    $map = get_post_meta($id, WOGH_SIZES, true);
    if (!is_array($map) || !$map) return $sources;
    foreach ($sources as $width => $src) {
        $key = wogh_size_by_width($id, $width);
        if (!isset($map[$key])) $key = 'full';
        if (isset($map[$key])) $sources[$width]['url'] = wogh_final_url($id, $key) ?: $src['url'];
    }
    return $sources;
}, 10, 5);

function wogh_size_by_width($id, $width) {
    $meta = wp_get_attachment_metadata($id);
    if (empty($meta['sizes'])) return 'full';
    foreach ($meta['sizes'] as $k => $info) {
        if (isset($info['width']) && (int)$info['width'] === (int)$width) return $k;
    }
    return 'full';
}

/* ── 媒体库状态列 ── */

add_filter('manage_media_columns', function ($cols) { $cols['wogh'] = '图床'; return $cols; });
add_action('manage_media_custom_column', function ($col, $id) {
    if ($col !== 'wogh') return;
    if (get_post_meta($id, WOGH_META, true)) {
        echo '<span style="color:#00a32a">✓ 已转存</span>';
    } elseif (get_post_meta($id, WOGH_FAILED, true)) {
        echo '<span style="color:#b32d2e">✗ 失败</span>';
    } else {
        echo '<span style="color:#888">本地</span>';
    }
}, 10, 2);

/* ── AJAX：状态 / 批量 / 重试 / 清记录 / 检测 ── */

add_action('wp_ajax_wogh_sync_status', function () {
    check_ajax_referer('wogh_ajax', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('权限不足');
    $base = array('post_type' => 'attachment', 'post_mime_type' => 'image', 'fields' => 'ids', 'numberposts' => -1);
    $total   = count(get_posts($base));
    $done    = count(get_posts($base + array('meta_key' => WOGH_META, 'meta_compare' => 'EXISTS')));
    $failed  = count(get_posts($base + array('meta_key' => WOGH_FAILED, 'meta_value' => WOGH_FAIL_SKIP, 'meta_compare' => '!=', 'meta_type' => 'NUMERIC')));
    $skipped = count(get_posts($base + array('meta_key' => WOGH_FAILED, 'meta_value' => WOGH_FAIL_SKIP, 'meta_compare' => '=', 'meta_type' => 'NUMERIC')));
    $logs = get_option('wogh_logs', array());
    wp_send_json_success(array(
        'total' => $total, 'done' => $done, 'failed' => $failed, 'skipped' => $skipped,
        'backend' => wogh_conf()['cdn'],
        'ready' => wogh_is_on() && wogh_is_configured(),
        'last_error' => wogh_last_error(),
        'logs' => is_array($logs) ? array_slice($logs, 0, 10) : array(),
    ));
});

add_action('wp_ajax_wogh_sync_batch', function () {
    check_ajax_referer('wogh_ajax', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('权限不足');
    if (function_exists('set_time_limit')) @set_time_limit(0);
    $ids = get_posts(array(
        'post_type' => 'attachment', 'post_mime_type' => 'image', 'fields' => 'ids', 'numberposts' => 12,
        'meta_query' => array(
            'relation' => 'AND',
            array('key' => WOGH_META,   'compare' => 'NOT EXISTS'),
            array('key' => WOGH_FAILED, 'compare' => 'NOT EXISTS'),
        ),
        'orderby' => 'ID', 'order' => 'ASC',
    ));
    if (!$ids) wp_send_json_success(array('finished' => true, 'ok' => 0, 'fail' => 0, 'log' => array('全部处理完毕')));
    $ok = 0; $fail = 0; $log = array();
    foreach (wogh_offload_ids($ids) as $id => $r) {
        if (is_wp_error($r)) { $fail++; $log[] = "#{$id} 失败: " . $r->get_error_message(); }
        else { $ok++; $log[] = "#{$id} ✓ {$r}"; }
    }
    wp_send_json_success(array('finished' => false, 'ok' => $ok, 'fail' => $fail, 'log' => $log));
});

add_action('wp_ajax_wogh_retry_failed', function () {
    check_ajax_referer('wogh_ajax', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('权限不足');
    if (function_exists('set_time_limit')) @set_time_limit(0);
    $ids = get_posts(array(
        'post_type' => 'attachment', 'post_mime_type' => 'image', 'fields' => 'ids', 'numberposts' => 12,
        'meta_key' => WOGH_FAILED, 'meta_value' => WOGH_FAIL_MAX, 'meta_compare' => '<', 'meta_type' => 'NUMERIC',
        'orderby' => 'ID', 'order' => 'ASC',
    ));
    if (!$ids) wp_send_json_success(array('finished' => true, 'log' => array('没有可重试的失败任务')));
    $log = array();
    foreach (wogh_offload_ids($ids) as $id => $r) {
        if (is_wp_error($r)) {
            $n = wogh_fail_attempts($id);
            $log[] = ($n === WOGH_FAIL_SKIP)
                ? "#{$id} 仍失败且已达上限，永久跳过: " . $r->get_error_message()
                : "#{$id} 仍失败（第 {$n} 次）: " . $r->get_error_message();
        } else {
            $log[] = "#{$id} ✓ {$r}";
        }
    }
    wp_send_json_success(array('finished' => false, 'log' => $log));
});

add_action('wp_ajax_wogh_clear_records', function () {
    check_ajax_referer('wogh_ajax', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('权限不足');
    global $wpdb;
    $n = $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE meta_key IN (%s,%s,%s)", WOGH_META, WOGH_SIZES, WOGH_FAILED));
    delete_option('wogh_fail_migrated');
    wp_send_json_success("已清除 {$n} 条转存记录（GitHub 仓库文件不受影响）");
});

add_action('wp_ajax_wogh_check_links', function () {
    check_ajax_referer('wogh_ajax', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('权限不足');
    $ids = get_posts(array(
        'post_type' => 'attachment', 'post_mime_type' => 'image', 'fields' => 'ids', 'numberposts' => 5,
        'meta_key' => WOGH_META, 'meta_compare' => 'EXISTS',
    ));
    if (!$ids) wp_send_json_success(array('finished' => true, 'ok' => 0, 'bad' => 0, 'log' => array('全部检测完毕')));
    $ok = 0; $bad = 0; $log = array();
    foreach ($ids as $id) {
        $url = get_post_meta($id, WOGH_META, true);
        $r = wp_remote_head($url, array('timeout' => 15, 'redirection' => 5, 'user-agent' => 'wogh-wp-plugin'));
        $code = is_wp_error($r) ? 0 : (int) wp_remote_retrieve_response_code($r);
        if ($code >= 200 && $code < 400) { $ok++; $log[] = "#{$id} ✓ HTTP {$code}"; }
        else { $bad++; wogh_mark_failed($id); $log[] = "#{$id} ✗ HTTP {$code}（已标记失败，可一键重试）"; }
    }
    wp_send_json_success(array('finished' => false, 'ok' => $ok, 'bad' => $bad, 'log' => $log));
});

/* ── 后台任务（WP-Cron 链式调度）：点一次后服务器自己跑完，关浏览器不影响 ── */

const WOGH_BG_JOB = 'wogh_bg_job';
const WOGH_BG_HOOK = 'wogh_bg_event';
const WOGH_BG_CHUNK = 12;

function wogh_bg_get() {
    $j = get_option(WOGH_BG_JOB, null);
    return is_array($j) ? $j : null;
}
function wogh_bg_save($job) { update_option(WOGH_BG_JOB, $job, false); }

function wogh_bg_query_ids($action, $limit = WOGH_BG_CHUNK) {
    if ($action === 'retry') {
        return get_posts(array(
            'post_type' => 'attachment', 'post_mime_type' => 'image', 'fields' => 'ids', 'numberposts' => $limit,
            'meta_key' => WOGH_FAILED, 'meta_value' => WOGH_FAIL_MAX, 'meta_compare' => '<', 'meta_type' => 'NUMERIC',
            'orderby' => 'ID', 'order' => 'ASC',
        ));
    }
    return get_posts(array(
        'post_type' => 'attachment', 'post_mime_type' => 'image', 'fields' => 'ids', 'numberposts' => $limit,
        'meta_query' => array(
            'relation' => 'AND',
            array('key' => WOGH_META,   'compare' => 'NOT EXISTS'),
            array('key' => WOGH_FAILED, 'compare' => 'NOT EXISTS'),
        ),
        'orderby' => 'ID', 'order' => 'ASC',
    ));
}

function wogh_bg_start($action) {
    if (!wogh_is_on() || !wogh_is_configured()) return new WP_Error('wogh_off', '插件未启用或 GitHub 未配置完整');
    $job = wogh_bg_get();
    if ($job && empty($job['done']) && (time() - (int)($job['last_tick'] ?? 0)) < 120) {
        return new WP_Error('wogh_bg_running', '已有后台任务在运行（' . $job['action'] . '），请等待完成');
    }
    $job = array(
        'action' => $action,
        'started' => time(),
        'last_tick' => time(),
        'done' => false,
        'cancelled' => false,
        'processed' => 0,
        'failed' => 0,
        'rounds' => 0,
        'message' => '',
    );
    wogh_bg_save($job);
    wp_clear_scheduled_hook(WOGH_BG_HOOK);
    wp_schedule_single_event(time() + 1, WOGH_BG_HOOK);
    if (function_exists('spawn_cron')) spawn_cron();   // 异步触发一次 wp-cron，不依赖访客
    wogh_log('后台任务已启动: ' . $action);
    return $job;
}

/** Cron 单次执行：处理一批，没跑完就再排下一次 */
function wogh_bg_tick() {
    $job = wogh_bg_get();
    if (!$job || !empty($job['done']) || !empty($job['cancelled'])) return;
    if (function_exists('set_time_limit')) @set_time_limit(0);

    $ids = wogh_bg_query_ids($job['action']);
    if (!$ids) {
        $job['done'] = true;
        $job['finished'] = time();
        $job['message'] = '没有需要处理的附件，任务结束';
        wogh_bg_save($job);
        wogh_log('后台任务完成（无剩余）: ' . $job['action']);
        return;
    }

    $results = wogh_offload_ids($ids);
    $ok = 0; $fail = 0;
    foreach ($results as $r) { if (is_wp_error($r)) $fail++; else $ok++; }

    $job['processed'] = (int)$job['processed'] + $ok + $fail;
    $job['failed'] = (int)$job['failed'] + $fail;
    $job['rounds'] = (int)$job['rounds'] + 1;
    $job['last_ok'] = $ok;
    $job['last_fail'] = $fail;
    $job['last_tick'] = time();
    $job['message'] = "处理中：累计 " . $job['processed'] . " 张，失败 {$job['failed']} 张";

    // 本批返回满 12 张 → 还有下一批，1 秒后再跑
    if (count($ids) >= WOGH_BG_CHUNK) {
        wogh_bg_save($job);
        wp_schedule_single_event(time() + 1, WOGH_BG_HOOK);
        if (function_exists('spawn_cron')) spawn_cron();
    } else {
        $job['done'] = true;
        $job['finished'] = time();
        $job['message'] = "完成：共处理 {$job['processed']} 张，失败 {$job['failed']} 张";
        wogh_bg_save($job);
        wogh_log('后台任务完成: ' . $job['action'] . "（{$job['processed']} 张）");
    }
}
add_action(WOGH_BG_HOOK, 'wogh_bg_tick');

/* 每 5 分钟兜底唤醒一次，防止 cron 链在某个 tick 被中断后卡住 */
add_action('wogh_bg_watchdog', function () {
    $job = wogh_bg_get();
    if ($job && empty($job['done']) && empty($job['cancelled']) && (time() - (int)$job['last_tick'] > 120)) {
        wp_schedule_single_event(time() + 1, WOGH_BG_HOOK);
        if (function_exists('spawn_cron')) spawn_cron();
    }
});
add_action('init', function () {
    if (!wp_next_scheduled('wogh_bg_watchdog')) wp_schedule_event(time() + 300, 'five_minutes', 'wogh_bg_watchdog');
});
add_filter('cron_schedules', function ($s) {
    $s['five_minutes'] = array('interval' => 300, 'display' => 'Every 5 Minutes');
    return $s;
});

/* 后台任务 AJAX */
add_action('wp_ajax_wogh_bg_start', function () {
    check_ajax_referer('wogh_ajax', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('权限不足');
    $action = ($_POST['task'] ?? '') === 'retry' ? 'retry' : 'sync';
    $r = wogh_bg_start($action);
    if (is_wp_error($r)) wp_send_json_error($r->get_error_message());
    wp_send_json_success(array('job' => $r));
});

add_action('wp_ajax_wogh_bg_status', function () {
    check_ajax_referer('wogh_ajax', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('权限不足');
    $job = wogh_bg_get();
    wp_send_json_success(array(
        'job' => $job,
        'running' => $job && empty($job['done']) && empty($job['cancelled']),
    ));
});

add_action('wp_ajax_wogh_bg_cancel', function () {
    check_ajax_referer('wogh_ajax', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('权限不足');
    wp_clear_scheduled_hook(WOGH_BG_HOOK);
    $job = wogh_bg_get();
    if ($job) { $job['done'] = true; $job['cancelled'] = true; $job['message'] = '已取消'; wogh_bg_save($job); }
    wp_send_json_success(array('message' => '后台任务已取消'));
});

/* ── WP-CLI ── */

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('wogh offload', function () {
        $ids = get_posts(array('post_type' => 'attachment', 'post_mime_type' => 'image', 'fields' => 'ids', 'numberposts' => -1,
            'meta_key' => WOGH_META, 'meta_compare' => 'NOT EXISTS'));
        $ok = 0; $fail = 0;
        foreach ($ids as $id) {
            $r = wogh_offload_attachment($id);
            if (is_wp_error($r)) { $fail++; WP_CLI::warning("#{$id} " . $r->get_error_message()); }
            else { $ok++; WP_CLI::log("#{$id} ✓ {$r}"); }
        }
        WP_CLI::success("完成: 成功 {$ok} 失败 {$fail}");
    });
    WP_CLI::add_command('wogh status', function () {
        WP_CLI::log('自动转存: ' . (wogh_is_on() ? '开' : '关') . '，外链方式: ' . wogh_conf()['cdn']);
    });
}
