<?php
/**
 * 本站代理模式：/?wogh_img={ID}&size={size}
 * 拉取 CDN 图片并本地缓存到 uploads/wogh-cache/，适合 CDN 域名不可用时的兜底。
 * （原版通过拦截 /wp-content/uploads/ 路径实时回源 raw.githubusercontent.com，无缓存且依赖
 *  webserver 把不存在的静态文件转发给 WordPress，多数站点直接 404 —— 已弃用该方式。）
 */

if (!defined('ABSPATH')) exit;

function wogh_cache_dir() {
    $dir = wp_upload_dir()['basedir'] . '/wogh-cache';
    if (!is_dir($dir)) wp_mkdir_p($dir);
    if (!file_exists($dir . '/index.html')) @touch($dir . '/index.html');
    return $dir;
}

function wogh_cache_file($id, $size) {
    return wogh_cache_dir() . '/' . (int)$id . '_' . preg_replace('/[^a-z0-9_-]/i', '', $size) . '.img';
}

function wogh_local_file_for($id, $size) {
    $file = get_attached_file($id);
    if (!$file) return '';
    if ($size === 'full') return file_exists($file) ? $file : '';
    $meta = wp_get_attachment_metadata($id);
    if (!empty($meta['sizes'][$size]['file'])) {
        $p = dirname($file) . '/' . $meta['sizes'][$size]['file'];
        return file_exists($p) ? $p : '';
    }
    return '';
}

function wogh_get_or_fetch($id, $size) {
    $cache = wogh_cache_file($id, $size);
    if (file_exists($cache) && filesize($cache) > 0) return $cache;

    $map = get_post_meta($id, WOGH_SIZES, true);
    $src = is_array($map) && isset($map[$size]) ? $map[$size] : get_post_meta($id, WOGH_META, true);
    if (!$src) {
        $local = wogh_local_file_for($id, $size);
        if ($local) return $local;
        return new WP_Error('wogh_nosrc', '无 CDN 地址');
    }

    $tmp = $cache . '.tmp';
    $res = wp_remote_get($src, array(
        'timeout' => 45, 'redirection' => 5, 'user-agent' => 'wogh-wp-plugin',
        'stream' => true, 'filename' => $tmp,
    ));
    $code = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
    if ($code !== 200 || !file_exists($tmp) || filesize($tmp) === 0) {
        @unlink($tmp);
        $local = wogh_local_file_for($id, $size);
        if ($local) return $local;
        return new WP_Error('wogh_fetch', '回源失败 HTTP ' . $code);
    }
    rename($tmp, $cache);
    return $cache;
}

add_action('init', function () {
    if (empty($_GET['wogh_img'])) return;
    $id = absint($_GET['wogh_img']);
    if ($id <= 0) { status_header(404); exit; }
    $size = isset($_GET['size']) ? sanitize_key($_GET['size']) : 'full';

    $path = wogh_get_or_fetch($id, $size);
    if (is_wp_error($path) || !is_readable($path)) {
        status_header(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Not Found';
        exit;
    }
    $mime = get_post_mime_type($id) ?: 'image/jpeg';
    status_header(200);
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: public, max-age=604800');
    if (ob_get_level()) @ob_end_clean();
    readfile($path);
    exit;
}, 1);
