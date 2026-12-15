<?php
/**
 * Plugin Name: WP Offload GitHub
 * Description: Offload WordPress Media Library attachments to a GitHub repository and serve them from GitHub/jsDelivr/custom CDN domain (Cloudflare Worker). Upgraded: admin settings, original + all generated thumbnails, URL rewriting, batch offload, retry queue, safe local cleanup.
 * Version: 2.2.4
 * Author: YG
 * (GPL2 derivative of wp-offload-github)
 * License: GPL2
 * Text Domain: wp-offload-github
 */

if (!defined('ABSPATH')) exit;

define('WOGH_VER', '2.2.4');
define('WOGH_MAIN_FILE', __FILE__);
define('WOGH_DIR', plugin_dir_path(__FILE__));
define('WOGH_URL', plugin_dir_url(__FILE__));

require_once WOGH_DIR . 'src/github.php';
require_once WOGH_DIR . 'src/offload.php';
require_once WOGH_DIR . 'src/public-endpoint.php';
require_once WOGH_DIR . 'src/settings.php';
require_once WOGH_DIR . 'src/updater.php';

/* ── 选项（运行时缓存 + 即时同步）── */

$GLOBALS['wogh_opts_runtime'] = null;

function wogh_opt($key, $default = '') {
    if ($GLOBALS['wogh_opts_runtime'] === null) {
        $o = get_option('wogh_options', array());
        $GLOBALS['wogh_opts_runtime'] = is_array($o) ? $o : array();
    }
    return isset($GLOBALS['wogh_opts_runtime'][$key]) ? $GLOBALS['wogh_opts_runtime'][$key] : $default;
}

function wogh_set($key, $value) {
    if ($GLOBALS['wogh_opts_runtime'] === null) {
        $o = get_option('wogh_options', array());
        $GLOBALS['wogh_opts_runtime'] = is_array($o) ? $o : array();
    }
    $GLOBALS['wogh_opts_runtime'][$key] = $value;
    update_option('wogh_options', $GLOBALS['wogh_opts_runtime']);
}

function wogh_is_on() { return wogh_opt('offload_enabled', '0') === '1'; }

/* ── 预置配置：首次加载自动写入仓库与 Token（默认 maizll/wp-images，jsDelivr 外链）── */
if (file_exists(WOGH_DIR . 'src/defaults.php')) {
    $GLOBALS['wogh_defaults'] = require WOGH_DIR . 'src/defaults.php';
    $existing = get_option('wogh_options', false);
    if ($existing === false || !is_array($existing) || empty($existing['github_owner'])) {
        update_option('wogh_options', $GLOBALS['wogh_defaults']);
        $GLOBALS['wogh_opts_runtime'] = $GLOBALS['wogh_defaults'];
    }
}

function wogh_is_configured() {
    $c = wogh_conf();
    return $c['owner'] !== '' && $c['repo'] !== '' && $c['token'] !== '';
}

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('wogh_bg_event');
    wp_clear_scheduled_hook('wogh_bg_watchdog');
    delete_option('wogh_bg_job');
});
