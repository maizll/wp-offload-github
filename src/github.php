<?php
/**
 * GitHub 仓库 API 适配（GitHub Contents API）
 * 兼容原版 wp-config 常量：WP_OFFLOAD_GITHUB_REPO（owner/repo）、WP_OFFLOAD_GITHUB_BRANCH、WP_OFFLOAD_GITHUB_TOKEN
 */

if (!defined('ABSPATH')) exit;

function wogh_conf() {
    $owner = trim(wogh_opt('github_owner'));
    $repo  = trim(wogh_opt('github_repo'));
    $branch = trim(wogh_opt('github_branch', 'main')) ?: 'main';
    $token = trim(wogh_opt('github_token'));

    // 原版 wp-config 常量兼容
    if ($owner === '' && $repo === '' && defined('WP_OFFLOAD_GITHUB_REPO')) {
        $parts = explode('/', trim(WP_OFFLOAD_GITHUB_REPO));
        if (count($parts) === 2) { $owner = $parts[0]; $repo = $parts[1]; }
    }
    if ($token === '' && defined('WP_OFFLOAD_GITHUB_TOKEN')) $token = trim(WP_OFFLOAD_GITHUB_TOKEN);
    if ($branch === 'main' && defined('WP_OFFLOAD_GITHUB_BRANCH')) $branch = trim(WP_OFFLOAD_GITHUB_BRANCH) ?: $branch;

    return array(
        'owner'  => $owner,
        'repo'   => $repo,
        'branch' => $branch,
        'token'  => $token,
        'prefix' => trim(wogh_opt('github_prefix', 'uploads'), '/') ?: 'uploads',
        'cdn'    => wogh_opt('cdn_mode', 'jsdelivr'),   // custom | jsdelivr | raw | proxy
        'domain' => rtrim(trim(wogh_opt('cdn_domain')), '/'),
    );
}

/** 调 GitHub API；返回 ['code'=>int,'body'=>string] 或 WP_Error */
function wogh_github_api($method, $path, $body = null) {
    $c = wogh_conf();
    if ($c['owner'] === '' || $c['repo'] === '' || $c['token'] === '') {
        return new WP_Error('wogh_conf', 'GitHub 未配置完整（owner / repo / token）');
    }
    $args = array(
        'method'  => $method,
        'timeout' => 60,
        'headers' => array(
            'Authorization' => 'Bearer ' . $c['token'],
            'Accept'        => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
            'User-Agent'    => 'wogh-wp-plugin',
            'Content-Type'  => 'application/json',
        ),
    );
    if ($body !== null) $args['body'] = wp_json_encode($body);
    $res = wp_remote_request('https://api.github.com' . $path, $args);
    if (is_wp_error($res)) return $res;
    return array(
        'code' => (int) wp_remote_retrieve_response_code($res),
        'body' => (string) wp_remote_retrieve_body($res),
    );
}

/** 仓库内相对路径 → 公开外链 */
function wogh_public_url($path, $conf = null) {
    if ($conf === null) $conf = wogh_conf();
    $path = ltrim($path, '/');
    if ($conf['cdn'] === 'custom' && $conf['domain'] !== '') {
        return $conf['domain'] . '/' . $path;
    }
    if ($conf['cdn'] === 'raw') {
        return 'https://raw.githubusercontent.com/' . rawurlencode($conf['owner']) . '/'
            . rawurlencode($conf['repo']) . '/' . $conf['branch'] . '/' . $path;
    }
    return 'https://cdn.jsdelivr.net/gh/' . rawurlencode($conf['owner']) . '/'
        . rawurlencode($conf['repo']) . '@' . $conf['branch'] . '/' . $path;
}

/** 上传一个本地文件到仓库，返回外链；同内容已存在则直接复用 */
function wogh_github_upload($local_path) {
    if (!file_exists($local_path)) return new WP_Error('wogh_file', '文件不存在');
    $conf = wogh_conf();
    if ($conf['owner'] === '' || $conf['repo'] === '' || $conf['token'] === '') {
        return new WP_Error('wogh_conf', 'GitHub 未配置完整');
    }
    $bytes = file_get_contents($local_path);
    if ($bytes === false) return new WP_Error('wogh_read', '读取文件失败');
    $ext = strtolower(pathinfo($local_path, PATHINFO_EXTENSION)) ?: 'jpg';
    $rel = $conf['prefix'] . '/' . gmdate('Y') . '/' . gmdate('m') . '/' . md5($bytes) . '.' . $ext;

    $r = wogh_github_api('PUT', '/repos/' . $conf['owner'] . '/' . $conf['repo'] . '/contents/' . $rel, array(
        'message' => 'chore(wogh): upload ' . basename($local_path),
        'content' => base64_encode($bytes),
        'branch'  => $conf['branch'],
    ));
    if (is_wp_error($r)) return $r;

    if ($r['code'] >= 400) {
        // 422 且返回含 sha → 相同内容文件已存在
        if ($r['code'] === 422 && stripos($r['body'], 'sha') !== false) {
            return wogh_public_url($rel, $conf);
        }
        return new WP_Error('wogh_upload', 'GitHub 上传失败 HTTP ' . $r['code'] . ': ' . substr($r['body'], 0, 200));
    }
    return wogh_public_url($rel, $conf);
}

/** 校验：仓库存在、公开、Token 可写 */
function wogh_github_check() {
    $conf = wogh_conf();
    if ($conf['token'] === '' || $conf['owner'] === '' || $conf['repo'] === '') {
        return array('ok' => false, 'msg' => '请填写 owner / repo / token');
    }
    $r = wogh_github_api('GET', '/repos/' . $conf['owner'] . '/' . $conf['repo']);
    if (is_wp_error($r)) return array('ok' => false, 'msg' => $r->get_error_message());
    if ($r['code'] === 401) return array('ok' => false, 'msg' => 'Token 无效（401）');
    if ($r['code'] === 404) return array('ok' => false, 'msg' => '仓库不存在或无权限（404）');
    if ($r['code'] >= 400)  return array('ok' => false, 'msg' => 'GitHub API 错误 HTTP ' . $r['code']);

    $data = json_decode($r['body'], true);
    if (!empty($data['private']))  return array('ok' => false, 'msg' => '仓库是私有的，CDN 外链无法公开访问，请改用公开仓库');
    if (!empty($data['archived'])) return array('ok' => false, 'msg' => '仓库已归档，不能写入');
    if (empty($data['permissions']['push'])) return array('ok' => false, 'msg' => 'Token 没有写权限（需 Contents: Read and write）');
    if ($conf['cdn'] === 'custom' && $conf['domain'] === '') return array('ok' => false, 'msg' => '外链方式选了自定义域名，但没填域名');

    return array('ok' => true, 'msg' => '仓库可写、公开可读，默认分支 ' . ($data['default_branch'] ?? 'main')
        . '（配置分支 ' . $conf['branch'] . '）');
}

/** 分支名编码（保留 / 层级） */
function wogh_encode_branch($branch) {
    return implode('/', array_map('rawurlencode', explode('/', (string)$branch)));
}


/**
 * 批量创建 Git blobs（base64 发送，GitHub 自动解码为二进制）。
 * 优先用 WordPress 自带的 Requests 并发提交，没有则逐个调用。
 * 返回 [rel => blob_sha] 或 WP_Error。
 */
function wogh_github_create_blobs($base_path, $rel_local, $conf) {
    $headers = array(
        'Authorization' => 'Bearer ' . $conf['token'],
        'Accept'        => 'application/vnd.github+json',
        'X-GitHub-Api-Version' => '2022-11-28',
        'User-Agent'    => 'wogh-wp-plugin',
        'Content-Type'  => 'application/json',
    );

    $cls = '';
    if (class_exists('WpOrg\\Requests\\Requests')) $cls = 'WpOrg\\Requests\\Requests';
    elseif (class_exists('Requests')) $cls = 'Requests';

    if ($cls !== '') {
        $reqs = array();
        foreach ($rel_local as $rel => $lp) {
            $bytes = @file_get_contents($lp);
            if ($bytes === false) return new WP_Error('wogh_read', '读取文件失败');
            $reqs[$rel] = array(
                'url'     => 'https://api.github.com' . $base_path . '/git/blobs',
                'type'    => 'POST',
                'headers' => $headers,
                'data'    => wp_json_encode(array('content' => base64_encode($bytes), 'encoding' => 'base64')),
            );
        }
        $responses = call_user_func(array($cls, 'request_multiple'), $reqs, array('timeout' => 60));
        $out = array();
        foreach ($responses as $rel => $resp) {
            if (is_wp_error($resp)) return $resp;
            $code = (int) $resp->status_code;
            if ($code !== 201) return new WP_Error('wogh_blob', 'blob 创建失败 HTTP ' . $code . ': ' . substr($resp->body, 0, 200));
            $sha = json_decode($resp->body, true)['sha'] ?? '';
            if ($sha === '') return new WP_Error('wogh_blob', 'blob 未返回 sha');
            $out[$rel] = $sha;
        }
        return $out;
    }

    // 逐个回退
    $out = array();
    foreach ($rel_local as $rel => $lp) {
        $bytes = @file_get_contents($lp);
        if ($bytes === false) return new WP_Error('wogh_read', '读取文件失败');
        $r = wogh_github_api('POST', $base_path . '/git/blobs', array('content' => base64_encode($bytes), 'encoding' => 'base64'));
        if (is_wp_error($r)) return $r;
        if ($r['code'] !== 201) return new WP_Error('wogh_blob', 'blob 创建失败 HTTP ' . $r['code'] . ': ' . substr($r['body'], 0, 200));
        $sha = json_decode($r['body'], true)['sha'] ?? '';
        if ($sha === '') return new WP_Error('wogh_blob', 'blob 未返回 sha');
        $out[$rel] = $sha;
    }
    return $out;
}

/**
 * 批量上传多个本地文件到仓库：
 *   - 多个文件 → Git Data API 一次提交（GET ref → GET commit → POST tree → POST commit → PATCH ref），
 *     一次 API 往返处理 N 个文件，不再每个文件一个 commit
 *   - 单文件 / 批量失败回退 → 逐文件 PUT（兼容空仓库 / ref 冲突）
 * 返回 array('ok' => [local_path => url], 'fail' => [local_path => WP_Error])
 */
function wogh_github_upload_batch(array $local_paths) {
    $res = array('ok' => array(), 'fail' => array());
    $conf = wogh_conf();
    if ($conf['owner'] === '' || $conf['repo'] === '' || $conf['token'] === '') {
        foreach ($local_paths as $lp) $res['fail'][$lp] = new WP_Error('wogh_conf', 'GitHub 未配置完整');
        return $res;
    }

    // 1) 计算内容寻址路径，去重
    $rel_local = array();   // rel => local_path
    foreach ($local_paths as $lp) {
        if (!file_exists($lp)) { $res['fail'][$lp] = new WP_Error('wogh_file', '文件不存在'); continue; }
        $bytes = @file_get_contents($lp);
        if ($bytes === false) { $res['fail'][$lp] = new WP_Error('wogh_read', '读取文件失败'); continue; }
        $ext = strtolower(pathinfo($lp, PATHINFO_EXTENSION)) ?: 'jpg';
        $rel = $conf['prefix'] . '/' . gmdate('Y') . '/' . gmdate('m') . '/' . md5($bytes) . '.' . $ext;
        $rel_local[$rel] = $lp;
    }
    if (!$rel_local) return $res;

    $rel_urls = array();

    // 2) 多文件走 Git Data API 一次提交
    if (count($rel_local) >= 2) {
        $branch_enc = wogh_encode_branch($conf['branch']);
        $base_path  = '/repos/' . $conf['owner'] . '/' . $conf['repo'];

        for ($attempt = 0; $attempt < 2 && !$rel_urls; $attempt++) {
            $ref = wogh_github_api('GET', $base_path . '/git/ref/heads/' . $branch_enc);
            if (is_wp_error($ref) || $ref['code'] !== 200) break;
            $ref_data = json_decode($ref['body'], true);
            $commit_sha = $ref_data['object']['sha'] ?? '';
            if ($commit_sha === '') break;

            $cm = wogh_github_api('GET', $base_path . '/git/commits/' . $commit_sha);
            if (is_wp_error($cm) || $cm['code'] !== 200) break;
            $cm_data = json_decode($cm['body'], true);
            $base_tree = $cm_data['tree']['sha'] ?? '';
            if ($base_tree === '') break;

            // ⚠️ 二进制文件必须先建 blob（GitHub 解码 base64），
            // createTree 的 content 字段只接受原始文本，不能直接塞 base64
            $blobs = wogh_github_create_blobs($base_path, $rel_local, $conf);
            if (is_wp_error($blobs)) break;

            $tree_entries = array();
            foreach ($rel_local as $rel => $lp) {
                $tree_entries[] = array(
                    'path' => $rel,
                    'mode' => '100644',
                    'type' => 'blob',
                    'sha'  => $blobs[$rel],
                );
            }
            $tree = wogh_github_api('POST', $base_path . '/git/trees', array(
                'base_tree' => $base_tree,
                'tree'      => $tree_entries,
            ));
            if (is_wp_error($tree) || $tree['code'] !== 201) break;
            $tree_sha = json_decode($tree['body'], true)['sha'] ?? '';
            if ($tree_sha === '') break;

            $commit = wogh_github_api('POST', $base_path . '/git/commits', array(
                'message' => 'chore(wogh): upload ' . count($rel_local) . ' file(s)',
                'tree'    => $tree_sha,
                'parents' => array($commit_sha),
            ));
            if (is_wp_error($commit) || $commit['code'] !== 201) break;
            $new_commit = json_decode($commit['body'], true)['sha'] ?? '';
            if ($new_commit === '') break;

            $patch = wogh_github_api('PATCH', $base_path . '/git/refs/heads/' . $branch_enc, array(
                'sha'   => $new_commit,
                'force' => false,
            ));
            if (is_wp_error($patch) || $patch['code'] !== 200) continue; // 可能 ref 冲突 → 重试

            foreach ($rel_local as $rel => $lp) {
                $rel_urls[$lp] = wogh_public_url($rel, $conf);
            }
        }
    }

    // 3) 单文件，或批量失败回退：逐文件 PUT（wogh_github_upload 内含 422 已存在复用逻辑）
    if (!$rel_urls) {
        foreach ($rel_local as $rel => $lp) {
            $u = wogh_github_upload($lp);
            if (is_wp_error($u)) { $res['fail'][$lp] = $u; }
            else { $rel_urls[$lp] = $u; }
        }
    }

    // 4) 汇总：本地路径 → URL / 错误
    foreach ($local_paths as $lp) {
        if (isset($res['fail'][$lp])) continue;
        if (isset($rel_urls[$lp])) $res['ok'][$lp] = $rel_urls[$lp];
        elseif (!isset($res['fail'][$lp])) $res['fail'][$lp] = new WP_Error('wogh_batch', '上传未返回结果');
    }
    return $res;
}

/** 从任意已存的外链 URL 反解出仓库内相对路径（用于切换 CDN 域名后重建链接） */
function wogh_repo_path_from_url($url) {
    $url = (string)$url;
    if ($url === '') return '';
    $conf = wogh_conf();
    $o = preg_quote($conf['owner'], '#');
    $r = preg_quote($conf['repo'], '#');
    $b = preg_quote($conf['branch'], '#');
    // jsDelivr: https://cdn.jsdelivr.net/gh/owner/repo@branch/path
    if (preg_match('#cdn\.jsdelivr\.net/gh/' . $o . '/' . $r . '@[^/]+/(.+)$#i', $url, $m)) return ltrim($m[1], '/');
    // raw.githubusercontent: https://raw.githubusercontent.com/owner/repo/branch/path
    if (preg_match('#raw\.githubusercontent\.com/' . $o . '/' . $r . '/' . $b . '/(.+)$#i', $url, $m)) return ltrim($m[1], '/');
    // 旧自定义域名 / 任意域名：取 path 中 prefix 之后的部分
    $path = parse_url($url, PHP_URL_PATH);
    if (is_string($path) && $path !== '') {
        $prefix = '/' . trim($conf['prefix'], '/') . '/';
        $pos = strpos($path, $prefix);
        if ($pos !== false) return ltrim(substr($path, $pos + 1), '/');
        return '';
    }
    return '';
}

/** 按当前外链配置重建 URL；无法识别返回原值 */
function wogh_rebuild_url($url) {
    if ($url === '') return $url;
    if (wogh_conf()['cdn'] === 'proxy') return $url;   // 代理模式由调用方处理
    $rel = wogh_repo_path_from_url($url);
    if ($rel === '') return $url;
    $new = wogh_public_url($rel);
    return $new !== '' ? $new : $url;
}

/** 当前外链方式对应的 URL 前缀（用于批量改写文章内容里的旧链接） */
function wogh_cdn_base() {
    $conf = wogh_conf();
    if ($conf['cdn'] === 'custom' && $conf['domain'] !== '') return $conf['domain'] . '/';
    if ($conf['cdn'] === 'raw') return 'https://raw.githubusercontent.com/' . $conf['owner'] . '/' . $conf['repo'] . '/' . $conf['branch'] . '/';
    return 'https://cdn.jsdelivr.net/gh/' . $conf['owner'] . '/' . $conf['repo'] . '@' . $conf['branch'] . '/';
}
