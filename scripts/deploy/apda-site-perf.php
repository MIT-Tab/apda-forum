<?php
/**
 * Plugin Name: APDA Site-Wide Performance & Redis Edge
 * Description: Site-wide fast-boot, dead/404 asset removal, non-blocking CSS/JS diet, subscriber Admin Bar hide + smart shared Redis edge cache, and site-wide PJAX #main navigation for non-forum apda.online pages.
 *
 * Install to wp-content/mu-plugins/apda-site-perf.php.
 * Leaves /forum/* to forum-fast-boot.php and apda-fast-partial.php.
 * Never alters POSTs, wp-admin, login, OAuth, REST API, MailPoet routes, or CLI.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('ApdaSiteEdge')) {
    class ApdaSiteEdge {
        const PREFIX       = 'apda_site_edge:';
        const FORUM_PREFIX = 'apda_af_edge:';
        const SESSION_TTL  = 300;
        const USER_TTL     = 180;
        const ANON_TTL     = 300;

        private static $redis       = null;
        private static $redis_tried = false;

        public static function get_redis() {
            if (self::$redis_tried) {
                return self::$redis;
            }
            self::$redis_tried = true;

            if (!class_exists('Redis')) {
                return null;
            }

            $host = defined('WP_REDIS_HOST') ? (string) WP_REDIS_HOST : '127.0.0.1';
            $port = defined('WP_REDIS_PORT') ? (int) WP_REDIS_PORT : 6379;
            $db   = defined('WP_REDIS_DATABASE') ? (int) WP_REDIS_DATABASE : 0;

            try {
                $r = new Redis();
                if (@$r->pconnect($host, $port, 0.04)) {
                    if (defined('WP_REDIS_PASSWORD') && WP_REDIS_PASSWORD) {
                        @$r->auth(WP_REDIS_PASSWORD);
                    }
                    if ($db > 0) {
                        @$r->select($db);
                    }
                    $r->setOption(Redis::OPT_READ_TIMEOUT, 0.05);
                    self::$redis = $r;
                }
            } catch (Throwable $e) {
                self::$redis = null;
            }

            return self::$redis;
        }

        public static function is_safe_public_get_route($method, $request_uri) {
            if (strtoupper((string) $method) !== 'GET' && strtoupper((string) $method) !== 'HEAD') {
                return false;
            }
            $uri = (string) $request_uri;
            if ($uri === '') {
                return false;
            }
            $parsed = parse_url($uri);
            $path   = isset($parsed['path']) ? strtolower((string) $parsed['path']) : '/';
            $query  = isset($parsed['query']) ? strtolower((string) $parsed['query']) : '';

            // Forum routes have their own dedicated fast-boot and PJAX edge.
            if ($path === '/forum' || strpos($path, '/forum/') === 0) {
                return false;
            }

            $blocked_prefixes = array(
                '/wp-admin', '/wp-login', '/wp-json', '/wp-cron', '/xmlrpc',
                '/oauth', '/login', '/register', '/registration',
                '/password', '/lost-password', '/account', '/profile', '/my-profile',
                '/submissions', '/subscriptions', '/captcha', '/mailpoet',
                '/submit-new-blog-post', '/search-users', '/user-blogs',
                '/all-groups', '/default-user-group', '/users',
            );
            $custom_login_slug = '';
            if (function_exists('get_option')) {
                $custom_login_slug = trim((string) get_option('whl_page', ''), '/');
            }
            if ($custom_login_slug === '') {
                $env_slug = getenv('APDA_LOGIN_SLUG');
                if (is_string($env_slug)) {
                    $custom_login_slug = trim($env_slug, '/');
                }
            }
            if ($custom_login_slug !== '') {
                $blocked_prefixes[] = '/' . strtolower($custom_login_slug);
            }
            foreach ($blocked_prefixes as $pfx) {
                if ($path === $pfx || strpos($path, $pfx.'/') === 0) {
                    return false;
                }
            }
            // Also bypass opaque single-segment hex login slugs (e.g. WPS Hide Login).
            if (preg_match('#^/[a-f0-9]{10,}(?:/|$)#', $path)) {
                return false;
            }

            $haystack = $path.'?'.$query;
            $blocked_tokens = array(
                '_wpnonce=', 'preview=', 'customize_', 'mailpoet', 'action=',
                'logout', 'oauth', 'feed=', 's=', 'p=', 'page_id=',
                'redirect_to=', 'apda_sso=', 'login=', 'reauth=', 'checkemail=', 'loggedout=',
            );
            foreach ($blocked_tokens as $tok) {
                if (strpos($haystack, $tok) !== false) {
                    return false;
                }
            }

            return true;
        }

        public static function normalize_path($request_uri) {
            $parsed = parse_url((string) $request_uri);
            $path   = isset($parsed['path']) ? (string) $parsed['path'] : '/';
            if ($path === '') {
                return '/';
            }
            return ($path !== '/' && substr($path, -1) !== '/') ? ($path.'/') : $path;
        }

        public static function get_logged_in_cookie_sig() {
            $cookie_val = '';
            if (defined('LOGGED_IN_COOKIE') && !empty($_COOKIE[LOGGED_IN_COOKIE])) {
                $cookie_val = (string) $_COOKIE[LOGGED_IN_COOKIE];
            } else {
                foreach ($_COOKIE as $k => $v) {
                    if (strpos((string) $k, 'wordpress_logged_in_') === 0 && is_string($v) && $v !== '') {
                        $cookie_val = $v;
                        break;
                    }
                }
            }
            if ($cookie_val === '') {
                return '';
            }
            $parts = explode('|', $cookie_val);
            if (count($parts) < 4 || (int) $parts[1] <= time()) {
                return '';
            }
            return hash('sha256', $cookie_val);
        }

        public static function bump($bucket) {
            $r = self::get_redis();
            if (!$r) {
                return;
            }
            try {
                $k = self::PREFIX.'gen:'.$bucket;
                if ($r->incr($k) <= 1) {
                    $r->incr($k);
                }
            } catch (Throwable $e) {
                // Non-fatal.
            }
        }

        public static function revoke_session() {
            $r = self::get_redis();
            if (!$r) {
                return;
            }
            $sig = self::get_logged_in_cookie_sig();
            if ($sig !== '') {
                try {
                    $r->del(self::PREFIX.'sess:'.$sig);
                } catch (Throwable $e) {
                    // Non-fatal.
                }
            }
        }

        public static function has_user_specific_tokens($html, $user) {
            if (strpos($html, '_wpnonce') !== false || strpos($html, 'wpadminbar') !== false) {
                return true;
            }
            if ($user && !empty($user->user_login) && strlen((string) $user->user_login) >= 3 && stripos($html, (string) $user->user_login) !== false) {
                return true;
            }
            if ($user && !empty($user->display_name) && strlen((string) $user->display_name) >= 3 && stripos($html, (string) $user->display_name) !== false) {
                return true;
            }
            return false;
        }

        public static function store_page($request_uri, $html) {
            if (!is_string($html) || strlen($html) < 512) {
                return;
            }
            if (stripos($html, '</html>') === false) {
                return;
            }

            foreach ($_COOKIE as $ck => $cv) {
                if (strpos((string) $ck, 'comment_author_') === 0 || strpos((string) $ck, 'wp-postpass_') === 0) {
                    return;
                }
            }

            $r = self::get_redis();
            if (!$r) {
                return;
            }

            $norm_path = self::normalize_path($request_uri);
            $uri_hash  = hash('sha256', $norm_path);

            try {
                $gens = $r->mget(array(
                    self::PREFIX.'gen:site',
                    self::PREFIX.'gen:users',
                    self::FORUM_PREFIX.'gen:content',
                ));
                $sgen = (isset($gens[0]) && is_numeric($gens[0]) && (int) $gens[0] >= 1) ? (int) $gens[0] : 1;
                $ugen = (isset($gens[1]) && is_numeric($gens[1]) && (int) $gens[1] >= 1) ? (int) $gens[1] : 1;
                $fgen = (isset($gens[2]) && is_numeric($gens[2]) && (int) $gens[2] >= 1) ? (int) $gens[2] : 1;

                $payload = $html;
                if (function_exists('gzdeflate')) {
                    $deflated = @gzdeflate($html, 4);
                    if (is_string($deflated) && strlen($deflated) + 3 < strlen($html)) {
                        $payload = 'ZD:'.$deflated;
                    }
                }

                if (is_user_logged_in()) {
                    $uid = get_current_user_id();
                    $sig = self::get_logged_in_cookie_sig();
                    if ($uid <= 0 || $sig === '') {
                        return;
                    }
                    $tier = current_user_can('edit_posts') ? 'staff' : 'member';
                    $user = wp_get_current_user();
                    $r->setex(self::PREFIX.'sess:'.$sig, self::SESSION_TTL, $uid.'|'.$tier);

                    if ($tier === 'member' && !self::has_user_specific_tokens($html, $user)) {
                        // Safe to share across regular subscribers (zero nonces, zero usernames, no Admin Bar).
                        $key = self::PREFIX.'p:member:'.$sgen.':'.$ugen.':'.$fgen.':'.$uri_hash;
                        $r->setex($key, self::USER_TTL, $payload);
                    } else {
                        // Strictly bound to this exact active session cookie (e.g. contains logout _wpnonce or staff bar).
                        $key = self::PREFIX.'p:u:'.$sig.':'.$sgen.':'.$ugen.':'.$fgen.':'.$uri_hash;
                        $r->setex($key, self::USER_TTL, $payload);
                    }
                } else {
                    if (self::get_logged_in_cookie_sig() !== '') {
                        return;
                    }
                    $key = self::PREFIX.'p:anon:'.$sgen.':'.$fgen.':'.$uri_hash;
                    $r->setex($key, self::ANON_TTL, $payload);
                }
            } catch (Throwable $e) {
                // Non-fatal.
            }
        }
    }
}

// 1. Hide WP Admin Bar on the frontend for regular members (subscribers without edit_posts).
// Drops admin-bar.min.css, dashicons.min.css, and admin-bar.min.js (~85 KiB + 3 reqs) for regular members
// while preserving the Admin Bar for editors, moderators with edit_posts, and administrators.
add_filter('show_admin_bar', function ($show) {
    if (is_admin()) {
        return $show;
    }
    return current_user_can('edit_posts') ? $show : false;
}, 999);

// 2. Site-wide fast-boot: skip admin-only / mail-only / unused plugins on safe read-only non-forum GET/HEADs.
$apda_site_method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '';
$apda_site_uri    = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
$apda_site_cli    = (defined('WP_CLI') && WP_CLI)
    || ((PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') && $apda_site_method === '');

if (!$apda_site_cli && ApdaSiteEdge::is_safe_public_get_route($apda_site_method, $apda_site_uri)) {
    add_filter('option_active_plugins', function ($plugins) {
        if (!is_array($plugins)) {
            return $plugins;
        }
        static $skip_slugs = array(
            'mailpoet'                       => true,
            'post-smtp'                      => true,
            'wordpress-importer'             => true,
            'wp-bulk-delete'                 => true,
            'delete-all-comments-of-website' => true,
            'akismet'                        => true,
            'wp-polls'                       => true,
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

// 3. Site-wide dead/404 asset cleanup & site PJAX enqueue (keeps nav, fonts, BlogHash styles 100% uniform).
add_action('wp_enqueue_scripts', function () {
    if (is_admin() || is_customize_preview()) {
        return;
    }

    // Remove legacy WP emoji script/styles across all pages.
    remove_action('wp_head', 'print_emoji_detection_script', 7);
    remove_action('wp_print_styles', 'print_emoji_styles');
    remove_action('wp_enqueue_scripts', 'wp_enqueue_emoji_styles');

    // Dequeue confirmed unused/legacy assets uniformly across the site.
    // Note: bloghash-ie (compatibility/ie.min.css) does not exist on disk and caused a render-blocking 100ms WP 404!
    foreach (array('flexibility', 'bloghash-flexibility', 'swiper', 'bloghash-swiper', 'wp-polls', 'imagesloaded', 'wp-embed') as $h) {
        wp_dequeue_script($h);
    }
    foreach (array('bloghash-ie', 'swiper', 'bloghash-swiper', 'wp-polls', 'wp-polls-rtl') as $h) {
        wp_dequeue_style($h);
    }

    $scripts = wp_scripts();

    // Remove unused imagesloaded dependency from bloghash (bloghash.min.js never invokes imagesLoaded).
    foreach (array('bloghash', 'bloghash-js') as $bh) {
        if (isset($scripts->registered[$bh]) && !empty($scripts->registered[$bh]->deps)) {
            $scripts->registered[$bh]->deps = array_values(
                array_diff($scripts->registered[$bh]->deps, array('imagesloaded'))
            );
        }
    }

    // Drop jquery-migrate on read-only non-editor pages while keeping core jQuery intact.
    $uri = isset($_SERVER['REQUEST_URI']) ? strtolower((string) $_SERVER['REQUEST_URI']) : '';
    $is_editor = (strpos($uri, 'reply=1') !== false || strpos($uri, 'newtopic=1') !== false
        || strpos($uri, '/addpost') !== false || strpos($uri, '/addtopic') !== false || strpos($uri, '/editpost') !== false);
    if (!$is_editor && isset($scripts->registered['jquery']) && !empty($scripts->registered['jquery']->deps)) {
        $scripts->registered['jquery']->deps = array_values(
            array_diff($scripts->registered['jquery']->deps, array('jquery-migrate'))
        );
    }

    global $asgarosforum;
    $is_forum_page = (isset($asgarosforum) && !empty($asgarosforum->executePlugin));

    if (!$is_forum_page) {
        // Forum icon sprite sheet is unused outside /forum/.
        wp_dequeue_style('af-icons');

        // Enqueue zero-dependency site-wide PJAX + mobile/desktop preloader on non-forum pages.
        $pjax_file = WP_CONTENT_DIR.'/apda-site-pjax.js';
        if (is_file($pjax_file)) {
            $ver = (string) @filemtime($pjax_file);
            wp_enqueue_script(
                'apda-site-pjax',
                content_url('apda-site-pjax.js'),
                array(),
                $ver ?: '1',
                true
            );
        }
    }
}, 998);

// 4. Cold-landing render-blocking diet:
//    - Defer bloghash-js, page-links-to, and apda-site-pjax so site JS never blocks FCP.
//    - Inline tiny 48.css (213 B) and af-widgets.css (1.8 KB) to eliminate 2 render-blocking HTTP round trips.
//    - Load FontAwesome asynchronously on non-forum pages so 59 KB CSS never blocks FCP.
add_filter('script_loader_tag', function ($tag, $handle, $src) {
    if (is_admin() || is_customize_preview()) {
        return $tag;
    }
    static $defer_handles = array(
        'bloghash'       => true,
        'bloghash-js'    => true,
        'page-links-to'  => true,
        'apda-site-pjax' => true,
    );
    if (isset($defer_handles[$handle]) && strpos($tag, ' defer') === false && strpos($tag, ' async') === false) {
        return str_replace('<script ', '<script defer ', $tag);
    }
    return $tag;
}, 20, 3);

add_filter('style_loader_tag', function ($html, $handle, $href, $media) {
    if (is_admin() || is_customize_preview()) {
        return $html;
    }

    // Inline tiny CSS files directly to save HTTP round trips while keeping exact rules & cascade order.
    static $inline_map = null;
    if ($inline_map === null) {
        $inline_map = array(
            '48'         => WP_CONTENT_DIR.'/uploads/custom-css-js/48.css',
            'af-widgets' => WP_PLUGIN_DIR.'/asgaros-forum/skin/widgets.css',
        );
    }
    if (isset($inline_map[$handle]) && is_file($inline_map[$handle])) {
        $css = @file_get_contents($inline_map[$handle]);
        if (is_string($css) && $css !== '' && strlen($css) <= 4096) {
            return '<style id="'.esc_attr($handle).'-inline-css">'.$css.'</style>'."\n";
        }
    }

    // Load FontAwesome non-blocking on non-forum pages (still applies as soon as downloaded).
    if ($handle === 'FontAwesome') {
        global $asgarosforum;
        $is_forum_page = (isset($asgarosforum) && !empty($asgarosforum->executePlugin));
        if (!$is_forum_page) {
            $safe_href = esc_url($href);
            return '<link rel="stylesheet" id="FontAwesome-css" href="'.$safe_href.'" media="print" onload="this.media=\'all\'" />'
                .'<noscript><link rel="stylesheet" href="'.$safe_href.'" media="all" /></noscript>'."\n";
        }
    }

    return $html;
}, 20, 4);

// 5. Keep lightweight Speculation Rules hover prefetch for /forum/ on non-forum pages
//    (non-forum links are handled by our faster, 1-vCPU-friendly apda-site-pjax.js).
add_action('wp_footer', function () {
    if (is_admin() || is_customize_preview() || is_404()) {
        return;
    }
    global $asgarosforum;
    if (isset($asgarosforum) && !empty($asgarosforum->executePlugin)) {
        return;
    }
    $rules = array(
        'prefetch' => array(
            array(
                'source'    => 'list',
                'urls'      => array(home_url('/forum/')),
                'eagerness' => 'moderate',
            ),
        ),
    );
    echo '<script type="speculationrules">'.wp_json_encode($rules, JSON_UNESCAPED_SLASHES).'</script>'.PHP_EOL;
}, 98);

// 6. Synchronous Redis site-edge invalidation on content, menu, customizer, user/role, and logout changes.
foreach (array('save_post', 'deleted_post', 'trashed_post', 'untrashed_post', 'wp_update_nav_menu', 'customize_save_after', 'switch_theme', 'activated_plugin', 'deactivated_plugin') as $apda_hook) {
    add_action($apda_hook, function () {
        ApdaSiteEdge::bump('site');
    });
}
add_action('updated_option', function ($option) {
    if ($option === 'sidebars_widgets' || strpos((string) $option, 'widget_') === 0 || $option === 'blogname' || $option === 'show_on_front' || $option === 'page_on_front') {
        ApdaSiteEdge::bump('site');
    }
});
foreach (array('set_user_role', 'add_user_role', 'remove_user_role', 'profile_update', 'deleted_user') as $apda_uhook) {
    add_action($apda_uhook, function () {
        ApdaSiteEdge::bump('users');
    });
}
add_action('clear_auth_cookie', function () {
    ApdaSiteEdge::revoke_session();
});

// 7. Capture and store full-page HTML into Redis edge AFTER all WordPress auth/access checks pass.
add_action('template_redirect', function () {
    if (is_admin() || is_404() || is_search() || is_preview() || is_feed() || is_customize_preview()) {
        return;
    }
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'GET') {
        return;
    }
    if (!empty($_SERVER['QUERY_STRING'])) {
        return;
    }
    $req_uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
    if (!ApdaSiteEdge::is_safe_public_get_route('GET', $req_uri)) {
        return;
    }
    global $asgarosforum;
    if (isset($asgarosforum) && !empty($asgarosforum->executePlugin)) {
        return;
    }

    if (!headers_sent()) {
        if (is_user_logged_in()) {
            header('Cache-Control: private, no-store, max-age=0');
        } else {
            header('Cache-Control: public, max-age=60, stale-while-revalidate=300');
        }
        header('Vary: Accept-Encoding, Cookie', false);
    }

    ob_start(function ($html) use ($req_uri) {
        if (http_response_code() === 200) {
            ApdaSiteEdge::store_page($req_uri, $html);
        }
        return $html;
    });
}, 999);
