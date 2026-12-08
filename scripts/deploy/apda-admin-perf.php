<?php
/**
 * Plugin Name: APDA Admin Dashboard Performance
 * Description: Eliminates wp-admin bottlenecks on apda.online: lazy-skips heavy non-essential plugins on read-only Dashboard/Posts/Pages/Users/Forum-Admin GETs (preserving clickable sidebar links), caches count_users() & wp_count_comments() in Redis, removes 70+ Command Palette React scripts outside block editors, cleans up heavy Dashboard widgets, and throttles Heartbeat.
 *
 * Install to wp-content/mu-plugins/apda-admin-perf.php.
 * On ALL POSTs, AJAX, REST, Cron, Block Editor, Plugins, Updates, Settings, and any plugin's own page: 100% of plugins boot untouched.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('ApdaAdminPerf')) {
    class ApdaAdminPerf {
        const CACHE_GROUP = 'apda_admin_perf';
        const COUNT_TTL   = 300;

        public static $lazy_active = false;

        public static function is_safe_admin_fast_get() {
            if ((defined('WP_CLI') && WP_CLI) || (defined('DOING_AJAX') && DOING_AJAX) || (defined('DOING_CRON') && DOING_CRON)) {
                return false;
            }
            $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : '';
            if ($method !== 'GET') {
                return false;
            }
            $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
            $parsed = parse_url($uri);
            $path = isset($parsed['path']) ? strtolower((string) $parsed['path']) : '';
            $query = isset($parsed['query']) ? strtolower((string) $parsed['query']) : '';

            // Never interfere with actions (activate, delete, trash, bulk, export, nonce operations, etc.)
            if (strpos($query, 'action=') !== false || strpos($query, '_wpnonce=') !== false || strpos($query, 'trashed=') !== false || strpos($query, 'deleted=') !== false) {
                return false;
            }

            // Strictly allowlist read-only browsing screens where MailPoet/PostSMTP/ExactMetrics/RSSSL/importers are not needed.
            if ($path === '/wp-admin' || $path === '/wp-admin/' || $path === '/wp-admin/index.php') {
                return true;
            }
            if ($path === '/wp-admin/edit.php' || $path === '/wp-admin/users.php' || $path === '/wp-admin/upload.php') {
                return true;
            }
            if ($path === '/wp-admin/admin.php' && strpos($query, 'page=asgarosforum') !== false) {
                return true;
            }
            return false;
        }

        public static function is_block_editor_page($hook_suffix = '') {
            $page = $hook_suffix !== '' ? (string) $hook_suffix : (isset($GLOBALS['pagenow']) ? (string) $GLOBALS['pagenow'] : '');
            return in_array($page, array('post.php', 'post-new.php', 'site-editor.php', 'widgets.php'), true);
        }

        public static function is_plugin_own_page($slug_prefix) {
            $page = isset($_GET['page']) ? strtolower((string) $_GET['page']) : '';
            return $page !== '' && strpos($page, strtolower($slug_prefix)) !== false;
        }

        public static function flush_user_counts() {
            $site_id = get_current_blog_id();
            wp_cache_delete('count_users_time_' . $site_id, self::CACHE_GROUP);
            wp_cache_delete('count_users_memory_' . $site_id, self::CACHE_GROUP);
        }

        public static function flush_comment_counts($comment_id = 0) {
            wp_cache_delete('count_comments_0', self::CACHE_GROUP);
            if ($comment_id) {
                $c = get_comment($comment_id);
                if ($c && !empty($c->comment_post_ID)) {
                    wp_cache_delete('count_comments_' . (int) $c->comment_post_ID, self::CACHE_GROUP);
                }
            }
        }
    }
}

// 1. Lazy-skip heavy non-core plugins on strictly read-only GET Dashboard/Posts/Pages/Users/Media/Forum-Admin screens.
//    All sidebar links remain visible & clickable; clicking any of them boots the full real plugin immediately.
if (ApdaAdminPerf::is_safe_admin_fast_get()) {
    ApdaAdminPerf::$lazy_active = true;
    add_filter('option_active_plugins', function ($plugins) {
        if (!is_array($plugins)) {
            return $plugins;
        }
        static $skip_slugs = array(
            'mailpoet'                         => true,
            'post-smtp'                        => true,
            'google-analytics-dashboard-for-wp' => true,
            'really-simple-ssl'                => true,
            'wordpress-importer'               => true,
            'wp-bulk-delete'                   => true,
            'delete-all-comments-of-website'   => true,
            'akismet'                          => true,
            'wp-polls'                         => true,
            'advanced-nocaptcha-recaptcha'     => true,
        );
        $kept = array();
        foreach ($plugins as $plugin_file) {
            $slug = strpos($plugin_file, '/') !== false
                ? substr($plugin_file, 0, strpos($plugin_file, '/'))
                : preg_replace('/\.php$/', '', (string) $plugin_file);
            if (!isset($skip_slugs[$slug])) {
                $kept[] = $plugin_file;
            }
        }
        return $kept;
    }, 2);
}

// 2. Always keep synchronous cache invalidation active (frontend OR admin mutations).
foreach (array('user_register', 'deleted_user', 'set_user_role', 'add_user_role', 'remove_user_role', 'wpmu_new_user', 'add_user_to_blog', 'remove_user_from_blog') as $apda_u_hook) {
    add_action($apda_u_hook, array('ApdaAdminPerf', 'flush_user_counts'));
}
foreach (array('wp_insert_comment', 'edit_comment', 'delete_comment', 'trashed_comment', 'untrashed_comment', 'spammed_comment', 'unspammed_comment', 'wp_set_comment_status') as $apda_c_hook) {
    add_action($apda_c_hook, array('ApdaAdminPerf', 'flush_comment_counts'));
}

// Everything below runs strictly inside wp-admin.
if (!is_admin()) {
    return;
}

// 3. Preserve clickable sidebar menu links for lazy-skipped plugins so navigation is 100% seamless.
if (ApdaAdminPerf::$lazy_active) {
    add_action('admin_menu', function () {
        if (!current_user_can('manage_options')) {
            return;
        }
        add_menu_page('WP Bulk Delete', 'WP Bulk Delete', 'manage_options', 'delete_all_actions', '__return_empty_string', 'dashicons-trash', 30);
        add_menu_page('MailPoet', 'MailPoet', 'manage_options', 'mailpoet-homepage', '__return_empty_string', 'dashicons-email-alt', 31);
        add_menu_page('Polls', 'Polls', 'manage_options', 'wp-polls/polls-manager.php', '__return_empty_string', 'dashicons-chart-bar', 74);
        add_menu_page('CAPTCHA 4WP', 'CAPTCHA 4WP', 'manage_options', 'c4wp-admin-captcha', '__return_empty_string', 'dashicons-shield', 99);
        add_menu_page('Security', 'Security', 'manage_options', 'really-simple-security', '__return_empty_string', 'dashicons-lock', 100.5);
        add_menu_page('ExactMetrics', 'ExactMetrics', 'manage_options', 'exactmetrics_reports', '__return_empty_string', 'dashicons-chart-area', 100.6);
        add_menu_page('Post SMTP', 'Post SMTP', 'manage_options', 'postman', '__return_empty_string', 'dashicons-email', 101);
    }, 99);
}

// 4. Cache count_users() via WP 6.8+ pre_count_users filter (cuts 1,685 ms LIKE scan -> 0.2 ms!).
add_filter('pre_count_users', function ($pre, $strategy, $site_id) {
    static $computing = false;
    if ($computing || $pre !== null) {
        return $pre;
    }
    $sid = $site_id ? (int) $site_id : get_current_blog_id();
    $strat = ($strategy === 'memory') ? 'memory' : 'time';
    $key = 'count_users_' . $strat . '_' . $sid;
    $cached = wp_cache_get($key, ApdaAdminPerf::CACHE_GROUP);
    if (is_array($cached) && isset($cached['total_users'])) {
        return $cached;
    }
    $computing = true;
    try {
        $result = count_users($strat, $sid);
        if (is_array($result) && isset($result['total_users'])) {
            wp_cache_set($key, $result, ApdaAdminPerf::CACHE_GROUP, ApdaAdminPerf::COUNT_TTL);
        }
        return $result;
    } finally {
        $computing = false;
    }
}, 10, 3);

// 5. Cache wp_count_comments() in Redis (cuts 210 ms 64k-row scan -> 0.2 ms!).
add_filter('wp_count_comments', function ($stats, $post_id) {
    if (!empty($stats)) {
        return $stats;
    }
    $pid = (int) $post_id;
    $key = 'count_comments_' . $pid;
    $cached = wp_cache_get($key, ApdaAdminPerf::CACHE_GROUP);
    if (is_object($cached) && isset($cached->total_comments)) {
        return $cached;
    }
    global $wpdb;
    $where = $pid > 0 ? $wpdb->prepare('WHERE comment_post_ID = %d', $pid) : '';
    $totals = (array) $wpdb->get_results(
        "SELECT comment_approved, COUNT(*) AS total FROM {$wpdb->comments} {$where} GROUP BY comment_approved",
        ARRAY_A
    );
    $comment_count = array(
        'approved'            => 0,
        'awaiting_moderation' => 0,
        'spam'                => 0,
        'trash'               => 0,
        'post-trashed'        => 0,
        'total_comments'      => 0,
        'all'                 => 0,
    );
    foreach ($totals as $row) {
        $n = (int) $row['total'];
        switch ((string) $row['comment_approved']) {
            case 'trash':
                $comment_count['trash'] = $n;
                break;
            case 'post-trashed':
                $comment_count['post-trashed'] = $n;
                break;
            case 'spam':
                $comment_count['spam'] = $n;
                $comment_count['total_comments'] += $n;
                break;
            case '1':
                $comment_count['approved'] = $n;
                $comment_count['total_comments'] += $n;
                $comment_count['all'] += $n;
                break;
            case '0':
                $comment_count['awaiting_moderation'] = $n;
                $comment_count['total_comments'] += $n;
                $comment_count['all'] += $n;
                break;
            default:
                break;
        }
    }
    $obj = (object) array(
        'moderated'      => $comment_count['awaiting_moderation'],
        'approved'       => $comment_count['approved'],
        'post-trashed'   => $comment_count['post-trashed'],
        'trash'          => $comment_count['trash'],
        'spam'           => $comment_count['spam'],
        'total_comments' => $comment_count['total_comments'],
        'all'            => $comment_count['all'],
    );
    wp_cache_set($key, $obj, ApdaAdminPerf::CACHE_GROUP, ApdaAdminPerf::COUNT_TTL);
    return $obj;
}, 10, 2);

// 6. Remove WP Command Palette (70+ unbundled React/Gutenberg JS files + 124 ms PHP) on non-editor screens.
add_action('admin_enqueue_scripts', function ($hook_suffix) {
    remove_action('admin_print_scripts', 'print_emoji_detection_script');
    remove_action('admin_print_styles', 'print_emoji_styles');
    remove_action('admin_enqueue_scripts', 'wp_enqueue_emoji_styles');

    if (!ApdaAdminPerf::is_block_editor_page($hook_suffix)) {
        remove_action('admin_enqueue_scripts', 'wp_enqueue_command_palette_assets', 10);
    }
}, 1);

// 7. Dequeue heavy third-party dashboard/plugin scripts & styles outside their own screens.
$apda_dequeue_admin_bloat = function ($hook_suffix = '') {
    $page = $hook_suffix !== '' ? (string) $hook_suffix : (isset($GLOBALS['pagenow']) ? (string) $GLOBALS['pagenow'] : '');
    $is_editor = ApdaAdminPerf::is_block_editor_page($page);

    if (!$is_editor) {
        foreach (array('wp-commands', 'wp-core-commands') as $h) {
            wp_dequeue_script($h);
            wp_dequeue_style($h);
        }
    }

    if (!ApdaAdminPerf::is_plugin_own_page('asgarosforum')) {
        wp_dequeue_style('asgarosforum-fontawesome');
        wp_dequeue_style('asgarosforum-fontawesome-compat-v4');
    }

    // Page Links To Quick Add pulls in 10 jQuery UI scripts; keep on Posts/Pages list (edit.php) only.
    if ($page !== 'edit.php') {
        wp_dequeue_script('plt-quick-add');
        wp_dequeue_style('plt-quick-add');
    }

    // Redis Object Cache ApexCharts (500 KiB JS + 24 KiB JSON) only needed on Settings -> Redis.
    if (!ApdaAdminPerf::is_plugin_own_page('redis-cache')) {
        wp_dequeue_script('redis-cache');
        wp_dequeue_script('redis-cache-charts');
        wp_dequeue_style('redis-cache');
    }

    // Site Health JS only needed on Tools -> Site Health (avoids async loopback tests on Dashboard).
    if ($page === 'index.php') {
        wp_dequeue_script('site-health');
        wp_dequeue_style('site-health');
        wp_deregister_script('heartbeat');
    }

    // ExactMetrics late-enqueued React admin bar + Vue3 widget outside ExactMetrics pages.
    if (!ApdaAdminPerf::is_plugin_own_page('exactmetrics')) {
        foreach (array('exactmetrics-vue3-widget', 'exactmetrics-admin-bar', 'exactmetrics-admin-setup-wizard', 'exactmetrics-admin-common-script') as $h) {
            wp_dequeue_script($h);
        }
        foreach (array('exactmetrics-vue3-widget-style-0', 'exactmetrics-vue3-widget-style-1', 'exactmetrics-vue3-widget-style-2', 'exactmetrics-admin-bar', 'exactmetrics-admin-common-style') as $h) {
            wp_dequeue_style($h);
        }
        if (!$is_editor) {
            wp_dequeue_script('exactmetrics-admin-metabox-sitenotes-script');
            wp_dequeue_style('exactmetrics-admin-metabox-sitenotes-style');
        }
    }

    // Post-SMTP heavy scripts outside Post-SMTP pages.
    if (!ApdaAdminPerf::is_plugin_own_page('postman') && !ApdaAdminPerf::is_plugin_own_page('post-smtp')) {
        foreach (array('chart-js', 'moment-js', 'post-smtp-wp-dashboard-widget', 'post-smtp-wizard', 'post-smtp-mobile', 'postman-suggest-pro-sockets') as $h) {
            wp_dequeue_script($h);
        }
        foreach (array('post-smtp-wp-dashboard-widget-style', 'post-smtp-wizard', 'post-smtp-mobile') as $h) {
            wp_dequeue_style($h);
        }
    }
};
add_action('admin_enqueue_scripts', $apda_dequeue_admin_bloat, 999);
add_action('admin_print_scripts', $apda_dequeue_admin_bloat, 1);
add_action('admin_print_footer_scripts', $apda_dequeue_admin_bloat, 1);

// 8. Clean up slow Dashboard widgets (keeps At a Glance & Activity; full plugin pages remain in sidebar).
add_action('wp_dashboard_setup', function () {
    remove_meta_box('dashboard_primary', 'dashboard', 'side');
    remove_meta_box('dashboard_quick_press', 'dashboard', 'side');
    remove_meta_box('dashboard_site_health', 'dashboard', 'normal');
    remove_meta_box('dashboard_rediscache', 'dashboard', 'high');
    remove_meta_box('exactmetrics_reports_widget', 'dashboard', 'normal');
    remove_meta_box('post_smtp_reports_widget_lite', 'dashboard', 'normal');
    remove_meta_box('example_dashboard_widget', 'dashboard', 'normal');
}, 999);

// 9. Throttle Heartbeat to 120s on non-editor admin pages.
add_filter('heartbeat_settings', function ($settings) {
    if (!ApdaAdminPerf::is_block_editor_page()) {
        $settings['interval'] = 120;
    }
    return $settings;
}, 99);

// 10. Prevent blocking loopback HTTP checks during regular wp-admin navigation (allow on Site Health & RSSSL pages).
add_filter('pre_http_request', function ($pre, $args, $url) {
    if ($pre !== false) {
        return $pre;
    }
    $pagenow = isset($GLOBALS['pagenow']) ? (string) $GLOBALS['pagenow'] : '';
    if ($pagenow === 'site-health.php' || ApdaAdminPerf::is_plugin_own_page('really-simple-security') || ApdaAdminPerf::is_plugin_own_page('rsssl')) {
        return $pre;
    }
    $host = strtolower((string) parse_url((string) $url, PHP_URL_HOST));
    $site_host = strtolower((string) parse_url(home_url(), PHP_URL_HOST));
    if ($host !== '' && $host === $site_host && strpos((string) $url, 'wp-cron.php') === false && strpos((string) $url, 'admin-ajax.php') === false) {
        return array(
            'headers'  => array(),
            'body'     => '',
            'response' => array('code' => 200, 'message' => 'OK'),
            'cookies'  => array(),
            'filename' => null,
        );
    }
    return $pre;
}, 5, 3);

// 11. Skip slow 59k-row DISTINCT meta_key scan in Custom Fields dropdown on post edit screen.
add_filter('postmeta_form_keys', '__return_empty_array');
