<?php
/**
 * Plugin Name: APDA Forum Fast Boot
 * Description: Skips unrelated WordPress plugins on read-only /forum/* GET/HEAD requests to cut PHP boot CPU and memory.
 *
 * Install to wp-content/mu-plugins/forum-fast-boot.php.
 * Never alters POSTs, wp-admin, REST API, login, OAuth, CLI, or non-forum routes.
 */

if (!defined('ABSPATH')) {
    // Allow direct inclusion from unit tests when APDA_FORUM_FAST_BOOT_TEST is defined.
    if (!defined('APDA_FORUM_FAST_BOOT_TEST')) {
        exit;
    }
}

if (!function_exists('apda_forum_fast_boot_default_allowlist')) {
    function apda_forum_fast_boot_default_allowlist() {
        return array(
            'asgaros-forum',
            'restrict-content-by-role',
            'members',
            'really-simple-ssl',
            'wpmastertoolkit',
            'wps-hide-login',
            'peters-login-redirect',
            'oauth2-provider',
            'redis-cache',
            'custom-css-js',
            'page-links-to',
        );
    }
}

if (!function_exists('apda_forum_fast_boot_should_strip')) {
    /**
     * Decide whether the current request is a read-only forum route safe for plugin stripping.
     */
    function apda_forum_fast_boot_should_strip($method, $request_uri, $is_cli = false, $forum_path_prefix = '/forum') {
        if ($is_cli) {
            return false;
        }

        $method = strtoupper((string) $method);
        if ($method !== 'GET' && $method !== 'HEAD') {
            return false;
        }

        $uri = (string) $request_uri;
        if ($uri === '') {
            return false;
        }

        $parsed = parse_url($uri);
        $path   = isset($parsed['path']) ? (string) $parsed['path'] : '';
        $query  = isset($parsed['query']) ? (string) $parsed['query'] : '';

        $prefix = '/'.trim((string) $forum_path_prefix, '/');
        if ($prefix === '/') {
            return false;
        }

        // Only match the forum path itself or subpaths under it.
        if ($path !== $prefix && strpos($path, $prefix.'/') !== 0) {
            return false;
        }

        // Never strip on admin, API, login, OAuth, or mutating/editor forum routes.
        $blocked_tokens = array(
            'wp-admin',
            'wp-login',
            'wp-json',
            'wp-cron',
            'xmlrpc',
            'oauth',
            '_wpnonce=',
            'delete_topic=',
            'remove_post=',
            'move_topic=',
            'sticky_topic=',
            'unsticky_topic=',
            'open_topic=',
            'close_topic=',
            'approve_topic=',
            'subscribe_',
            'unsubscribe_',
            'report_',
            'markallread',
            'addtopic',
            'addpost',
            'editpost',
            'movetopic',
            'reply=1',
            'newtopic=1',
        );

        $haystack = strtolower($path.'?'.$query);
        foreach ($blocked_tokens as $token) {
            if (strpos($haystack, $token) !== false) {
                return false;
            }
        }

        return true;
    }
}

if (!function_exists('apda_forum_fast_boot_filter_plugins')) {
    /**
     * Filter an active_plugins list down to plugins whose directory slug is in $allowlist.
     */
    function apda_forum_fast_boot_filter_plugins($plugins, $allowlist = null) {
        if (!is_array($plugins)) {
            return $plugins;
        }
        if ($allowlist === null) {
            $allowlist = defined('APDA_FORUM_FAST_BOOT_ALLOWLIST') && is_array(APDA_FORUM_FAST_BOOT_ALLOWLIST)
                ? APDA_FORUM_FAST_BOOT_ALLOWLIST
                : apda_forum_fast_boot_default_allowlist();
        }
        $allowed_map = array_fill_keys($allowlist, true);
        $kept        = array();
        foreach ($plugins as $plugin_file) {
            $slug = strpos($plugin_file, '/') !== false
                ? substr($plugin_file, 0, strpos($plugin_file, '/'))
                : preg_replace('/\.php$/', '', (string) $plugin_file);
            if (isset($allowed_map[$slug])) {
                $kept[] = $plugin_file;
            }
        }
        return $kept;
    }
}

if (defined('ABSPATH') && function_exists('add_filter')) {
    $apda_fast_boot_prefix = defined('APDA_FORUM_FAST_BOOT_PREFIX') ? APDA_FORUM_FAST_BOOT_PREFIX : '/forum';
    $apda_fast_boot_method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '';
    $apda_fast_boot_uri    = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
    $apda_fast_boot_cli    = (defined('WP_CLI') && WP_CLI)
        || ((PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') && $apda_fast_boot_method === '');

    if (apda_forum_fast_boot_should_strip($apda_fast_boot_method, $apda_fast_boot_uri, $apda_fast_boot_cli, $apda_fast_boot_prefix)) {
        add_filter('option_active_plugins', 'apda_forum_fast_boot_filter_plugins', 1);
    }
}
