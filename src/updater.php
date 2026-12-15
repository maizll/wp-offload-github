<?php
/**
 * 在线更新：读取 GitHub Releases，接入 WordPress 后台插件更新 UI。
 * 不需要第三方库；Release 资产 zip 的顶层目录必须是 wp-offload-github/。
 */

if (!defined('ABSPATH')) exit;

define('WOGH_UPDATE_REPO', 'maizll/wp-offload-github');

/** 取最新 Release 信息（缓存 6 小时） */
function wogh_update_release($force = false) {
    $key = 'wogh_update_release';
    if (!$force) {
        $cached = get_transient($key);
        if (is_array($cached)) return $cached;
    }
    $res = wp_remote_get('https://api.github.com/repos/' . WOGH_UPDATE_REPO . '/releases/latest', array(
        'timeout' => 20,
        'headers' => array(
            'Accept'     => 'application/vnd.github+json',
            'User-Agent' => 'wogh-wp-plugin',
        ),
    ));
    if (is_wp_error($res) || (int) wp_remote_retrieve_response_code($res) !== 200) return array();
    $data = json_decode(wp_remote_retrieve_body($res), true);
    if (empty($data['tag_name'])) return array();

    $zip = '';
    foreach (($data['assets'] ?? array()) as $a) {
        $name = $a['name'] ?? '';
        if (!empty($a['browser_download_url']) && substr($name, -4) === '.zip' && stripos($name, 'wp-offload-github') !== false) {
            $zip = $a['browser_download_url'];
            break;
        }
    }
    if ($zip === '') {
        foreach (($data['assets'] ?? array()) as $a) {
            if (!empty($a['browser_download_url']) && substr($a['name'] ?? '', -4) === '.zip') { $zip = $a['browser_download_url']; break; }
        }
    }
    if ($zip === '') return array();   // zipball 顶层目录不匹配，不能用

    $out = array(
        'version'   => ltrim($data['tag_name'], 'vV'),
        'zip'       => $zip,
        'url'       => $data['html_url'] ?? '',
        'notes'     => $data['body'] ?? '',
        'published' => $data['published_at'] ?? '',
    );
    set_transient($key, $out, 6 * 3600);
    return $out;
}

/* ── 接入 wp-admin 插件更新检查 ── */

add_filter('pre_set_site_transient_update_plugins', function ($transient) {
    if (!is_object($transient)) return $transient;
    if (!defined('WOGH_MAIN_FILE')) return $transient;

    $rel = wogh_update_release();
    if (!$rel || empty($rel['version']) || empty($rel['zip'])) return $transient;

    if (version_compare($rel['version'], WOGH_VER, '>')) {
        $slug = plugin_basename(WOGH_MAIN_FILE);
        $transient->response[$slug] = (object) array(
            'slug'        => 'wp-offload-github',
            'plugin'      => $slug,
            'new_version' => $rel['version'],
            'url'         => $rel['url'],
            'package'     => $rel['zip'],
            'tested'      => function_exists('get_bloginfo') ? get_bloginfo('version') : '',
            'requires'    => '5.8',
            'requires_php'=> '7.4',
        );
    }
    return $transient;
});

add_filter('plugins_api', function ($result, $action, $args) {
    if ($action !== 'plugin_information' || empty($args->slug) || $args->slug !== 'wp-offload-github') return $result;
    $rel = wogh_update_release();
    if (!$rel) return $result;
    return (object) array(
        'name'          => 'WP Offload GitHub',
        'slug'          => 'wp-offload-github',
        'version'       => $rel['version'],
        'author'        => 'YG',
        'homepage'      => 'https://github.com/' . WOGH_UPDATE_REPO,
        'download_link' => $rel['zip'],
        'sections'      => array(
            'description' => '<p>企业级 GitHub 图床 offload 插件。</p>',
            'changelog'   => wpautop(esc_html($rel['notes'])),
        ),
    );
}, 20, 3);

/* 手动检查更新后清缓存 */
add_action('upgrader_process_complete', function () {
    delete_transient('wogh_update_release');
});


/* ── AJAX：立即检查更新（清缓存 + 强制 wp_update_plugins）── */
add_action('wp_ajax_wogh_check_update', function () {
    check_ajax_referer('wogh_ajax', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('权限不足');

    delete_transient('wogh_update_release');
    delete_site_transient('update_plugins');
    if (!function_exists('wp_update_plugins')) {
        $f = ABSPATH . 'wp-admin/includes/update.php';
        if (file_exists($f)) require_once $f;
    }
    if (function_exists('wp_update_plugins')) wp_update_plugins();

    $rel = wogh_update_release(true);
    $new_version = '';
    if (function_exists('get_site_transient')) {
        $tr = get_site_transient('update_plugins');
        $slug = plugin_basename(WOGH_MAIN_FILE);
        if (is_object($tr) && isset($tr->response[$slug])) $new_version = $tr->response[$slug]->new_version ?? '';
    }
    wp_send_json_success(array(
        'current'     => WOGH_VER,
        'latest'      => $rel['version'] ?? '',
        'has_update'  => $new_version !== '',
        'new_version' => $new_version,
        'release_url' => $rel['url'] ?? '',
        'error'       => empty($rel) ? '无法获取 GitHub Release 信息（服务器到 api.github.com 网络问题或触发了 GitHub API 限流）' : '',
    ));
});
