<?php
/**
 * 后台设置页（设置 → WP Offload GitHub）+ AJAX（连接测试 / 测试上传）
 * 顺带兼容原版：选项留空时会读取 wp-config 的 WP_OFFLOAD_GITHUB_* 常量
 */

if (!defined('ABSPATH')) exit;

add_action('admin_menu', function () {
    add_options_page('WP Offload GitHub', 'WP Offload GitHub', 'manage_options', 'wogh', 'wogh_render_settings');
});

add_action('admin_enqueue_scripts', function ($hook) {
    if (strpos((string)$hook, 'wogh') === false) return;
    wp_enqueue_script('wogh-admin', WOGH_URL . 'assets/admin.js', array('jquery'), WOGH_VER, true);
    wp_localize_script('wogh-admin', 'woghCfg', array(
        'ajaxUrl' => admin_url('admin-ajax.php'),
        'nonce'   => wp_create_nonce('wogh_ajax'),
    ));
});

add_action('admin_init', function () {
    register_setting('wogh_group', 'wogh_options', array(
        'type' => 'array',
        'sanitize_callback' => function ($in) {
            $cur = get_option('wogh_options', array());
            if (!is_array($cur)) $cur = array();
            if (!is_array($in)) $in = array();

            $cur['github_owner']  = sanitize_text_field($in['github_owner'] ?? ($cur['github_owner'] ?? ''));
            $cur['github_repo']   = sanitize_text_field($in['github_repo'] ?? ($cur['github_repo'] ?? ''));
            $cur['github_branch'] = sanitize_text_field($in['github_branch'] ?? ($cur['github_branch'] ?? 'main')) ?: 'main';
            if (isset($in['github_token']) && $in['github_token'] !== '') $cur['github_token'] = trim($in['github_token']);
            $cur['github_prefix'] = trim(sanitize_text_field($in['github_prefix'] ?? ($cur['github_prefix'] ?? 'uploads')), '/') ?: 'uploads';
            $mode = $in['cdn_mode'] ?? ($cur['cdn_mode'] ?? 'jsdelivr');
            $cur['cdn_mode'] = in_array($mode, array('custom', 'jsdelivr', 'raw', 'proxy'), true) ? $mode : 'jsdelivr';
            $cur['cdn_domain'] = esc_url_raw($in['cdn_domain'] ?? ($cur['cdn_domain'] ?? ''));
            $cur['offload_enabled'] = !empty($in['offload_enabled']) ? '1' : '0';
            $cur['delete_local']    = !empty($in['delete_local']) ? '1' : '0';
            $cur['rewrite_content'] = !empty($in['rewrite_content']) ? '1' : '0';
            return $cur;
        },
    ));
});

/* ── AJAX：测试连接 ── */
add_action('wp_ajax_wogh_test_conn', function () {
    check_ajax_referer('wogh_ajax', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('权限不足');
    wp_send_json_success(wogh_github_check());
});

/* ── AJAX：测试上传（真实走上传链路并验证外链）── */
add_action('wp_ajax_wogh_upload_test', function () {
    check_ajax_referer('wogh_ajax', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('权限不足');
    if (empty($_FILES['image_file']['tmp_name'])) wp_send_json_error('没有收到文件');

    require_once ABSPATH . 'wp-admin/includes/file.php';
    $f = wp_handle_upload($_FILES['image_file'], array('test_form' => false));
    if (isset($f['error'])) wp_send_json_error('保存上传失败: ' . $f['error']);
    if (empty($f['type']) || strpos($f['type'], 'image/') !== 0) {
        @unlink($f['file']);
        wp_send_json_error('只支持图片文件');
    }

    $r = wogh_github_upload($f['file']);
    @unlink($f['file']);
    if (is_wp_error($r)) {
        $msg = '上传失败: ' . $r->get_error_message();
        wogh_log('测试上传失败: ' . $msg);
        wp_send_json_error($msg);
    }

    $head = wp_remote_head($r, array('timeout' => 20, 'redirection' => 5, 'user-agent' => 'wogh-wp-plugin'));
    $code = is_wp_error($head) ? 0 : (int) wp_remote_retrieve_response_code($head);
    wogh_log("测试上传成功: {$r}（外链 HTTP {$code}）");
    wp_send_json_success(array(
        'url'  => $r,
        'http' => $code,
        'note' => ($code >= 200 && $code < 400) ? '外链可访问' : '上传成功但外链暂不可访问（CDN 缓存未生效或域名未配好）',
    ));
});

/* ── 设置页 ── */
function wogh_render_settings() {
    $c   = wogh_conf();
    $on  = wogh_is_on();
    $logs = get_option('wogh_logs', array());
    $err = wogh_last_error();
    ?>
    <div class="wrap">
        <h1>WP Offload GitHub <small style="font-weight:400;color:#888">v<?php echo esc_html(WOGH_VER) ?></small></h1>
        <p>媒体库上传自动转存到 GitHub 公开仓库（原图 + 全部缩略图），外链支持自定义 CDN 域名（Cloudflare Worker 反代）、jsDelivr、raw、本站代理。</p>

        <!-- 站点推广（可在 filters 中通过 wogh_ad 修改） -->
        <?php $ad = apply_filters('wogh_ad', array(
            'title' => '🌾 麦子社区', 'desc' => '插件作者站点 · 技术交流 · 更多实用插件',
            'url' => 'https://www.maizll.com/', 'label' => '访问 www.maizll.com',
        )); ?>
        <?php if (!empty($ad['url'])) : ?>
        <div style="display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;border:1px solid #e6d8a8;background:linear-gradient(135deg,#fffbe6,#fff4cc);border-radius:8px;padding:14px 18px;margin:14px 0">
            <div>
                <strong style="font-size:15px;color:#1d2327"><?php echo esc_html($ad['title']); ?></strong>
                <span style="color:#6b5d33;font-size:13px;margin-left:10px"><?php echo esc_html($ad['desc']); ?></span>
            </div>
            <a class="button button-primary" href="<?php echo esc_url($ad['url']); ?>" target="_blank" rel="noopener"><?php echo esc_html($ad['label']); ?></a>
        </div>
        <?php endif; ?>

        <form method="post" action="options.php">
            <?php settings_fields('wogh_group'); ?>

            <h2>GitHub 仓库</h2>
            <table class="form-table">
                <tr><th>用户名 Owner</th><td><input type="text" name="wogh_options[github_owner]" class="regular-text" value="<?php echo esc_attr($c['owner']) ?>" /></td></tr>
                <tr><th>仓库名 Repo</th><td><input type="text" name="wogh_options[github_repo]" class="regular-text" value="<?php echo esc_attr($c['repo']) ?>" /></td></tr>
                <tr><th>分支 Branch</th><td><input type="text" name="wogh_options[github_branch]" class="regular-text" value="<?php echo esc_attr($c['branch']) ?>" /></td></tr>
                <tr>
                    <th>Token</th>
                    <td>
                        <input type="password" name="wogh_options[github_token]" class="regular-text" value="" autocomplete="off"
                            placeholder="<?php echo $c['token'] !== '' ? '已保存（留空表示不修改）' : 'github_pat_...' ?>" />
                        <p class="description">Fine-grained PAT，仅该仓库 Contents: Read and write；仓库必须公开。也可在 wp-config 定义 WP_OFFLOAD_GITHUB_* 常量</p>
                    </td>
                </tr>
                <tr><th>存储子目录</th><td><input type="text" name="wogh_options[github_prefix]" class="regular-text" value="<?php echo esc_attr($c['prefix']) ?>" /></td></tr>
            </table>

            <h2>外链与转存</h2>
            <table class="form-table">
                <tr>
                    <th>外链方式</th>
                    <td>
                        <select name="wogh_options[cdn_mode]">
                            <option value="custom"  <?php selected($c['cdn'], 'custom') ?>>自定义域名（Cloudflare Worker 反代，推荐）</option>
                            <option value="jsdelivr"<?php selected($c['cdn'], 'jsdelivr') ?>>jsDelivr CDN</option>
                            <option value="raw"     <?php selected($c['cdn'], 'raw') ?>>GitHub raw</option>
                            <option value="proxy"   <?php selected($c['cdn'], 'proxy') ?>>本站代理（/?wogh_img=ID，服务器回源+缓存）</option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th>自定义域名</th>
                    <td>
                        <input type="url" name="wogh_options[cdn_domain]" class="regular-text" placeholder="https://img.example.com" value="<?php echo esc_attr($c['domain']) ?>" />
                        <p class="description">选「自定义域名」时使用；该域名由 Cloudflare Worker 反代到 raw.githubusercontent.com（失败自动回退 jsDelivr）</p>
                    </td>
                </tr>
                <tr><th>自动转存</th><td><label><input type="checkbox" name="wogh_options[offload_enabled]" value="1" <?php checked($on) ?> /> 媒体库上传图片自动转存 GitHub 仓库</label></td></tr>
                <tr><th>转存后删本地</th><td><label><input type="checkbox" name="wogh_options[delete_local]" value="1" <?php checked(wogh_opt('delete_local', '0') === '1') ?> /> 远端确认 200 后删除本地原图与缩略图（失败则保留）</label></td></tr>
                <tr><th>改写文章内容</th><td><label><input type="checkbox" name="wogh_options[rewrite_content]" value="1" <?php checked(wogh_opt('rewrite_content', '1') === '1') ?> /> 转存后把文章里的本地图片 URL 批量替换为 CDN URL</label></td></tr>
            </table>

            <?php submit_button('保存设置'); ?>
        </form>

        <p>
            <button type="button" class="button" id="wogh-test-conn">测试 GitHub 连接</button>
            <span id="wogh-conn-result" style="margin-left:10px;font-size:12px"></span>
        </p>
        <p>
            当前版本 <b>v<?php echo esc_html(WOGH_VER); ?></b>
            <button type="button" class="button" id="wogh-check-update">立即检查更新</button>
            <span id="wogh-update-result" style="margin-left:10px;font-size:12px"></span>
        </p>

        <h2>测试上传</h2>
        <p>
            <input type="file" id="wogh-test-file" accept="image/*" />
            <button type="button" class="button button-primary" id="wogh-test-upload">上传测试</button>
            <span id="wogh-upload-result" style="margin-left:10px;font-size:12px"></span>
        </p>

        <h2>批量操作</h2>
        <p>
            <button type="button" class="button button-primary" id="wogh-sync">批量转存未转存图片</button>
            <button type="button" class="button" id="wogh-retry">重试失败任务</button>
            <button type="button" class="button" id="wogh-check">外链健康检测</button>
            <button type="button" class="button" id="wogh-unify">统一外链（文章 + 主题/分类图片）</button>
            <button type="button" class="button" id="wogh-cancel-bg">取消后台任务</button>
            <button type="button" class="button" id="wogh-clear">清除转存记录</button>
            <span id="wogh-status" style="margin-left:10px;color:#666"></span>
        </p>
        <pre id="wogh-log" style="background:#f6f7f7;padding:10px;max-height:220px;overflow:auto;font-size:12px;display:none"></pre>

        <?php if (is_array($err) && !empty($err['msg'])) : ?>
        <p style="color:#b32d2e">最近一次失败（<?php echo esc_html($err['time']); ?>，附件 #<?php echo (int)$err['id']; ?>）：<?php echo esc_html($err['msg']); ?></p>
        <?php endif; ?>

        <h2>最近日志</h2>
        <pre style="background:#f6f7f7;padding:10px;max-height:200px;overflow:auto;font-size:12px"><?php
            if (is_array($logs) && $logs) foreach ($logs as $l) echo esc_html($l['t'] . '  ' . $l['m']) . "\n";
            else echo '暂无日志';
        ?></pre>

        <h2>Cloudflare Worker 反代脚本</h2>
        <details>
            <summary>展开部署步骤与 Worker 代码</summary>
            <ol style="font-size:13px">
                <li>Cloudflare 控制台 → Workers &amp; Pages → Create Worker → 粘贴下面代码，把 USER / REPO / BRANCH 换成你的</li>
                <li>Worker → 设置 → 触发器 → 添加自定义域（如 <code>img.你的域名</code>，域名 DNS 托管在 Cloudflare，免费无需信用卡）</li>
                <li>回到这里，外链方式选「自定义域名」，填 <code>https://img.你的域名</code>，保存</li>
            </ol>
            <pre style="background:#f6f7f7;padding:10px;max-height:300px;overflow:auto;font-size:11px"><?php echo esc_html(file_get_contents(WOGH_DIR . 'cloudflare-worker/worker.js')); ?></pre>
        </details>
    </div>
    <?php
}

/* 插件列表行 "麦子社区" 链接 */
add_filter('plugin_action_links_' . plugin_basename(WOGH_MAIN_FILE), function ($links) {
    $ad = apply_filters('wogh_ad', array('url' => 'https://www.maizll.com/', 'label' => '访问麦子社区'));
    if (!empty($ad['url'])) {
        $links[] = '<a href="' . esc_url($ad['url']) . '" target="_blank" rel="noopener">' . esc_html($ad['label']) . '</a>';
    }
    return $links;
});
