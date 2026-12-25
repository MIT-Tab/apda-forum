<?php
/**
 * Pre-WordPress Redis full-page edge cache for non-forum apda.online pages.
 *
 * Serves:
 *  - Logged-in staff/users with per-session tokens (strictly bound to SHA-256 of active LOGGED_IN_COOKIE)
 *  - Logged-in regular members (prefers private per-session entry; falls back to shared member bucket ONLY when page contains zero per-user nonces/names)
 *  - Anonymous visitors (shared public HTML cache)
 *
 * On HIT: responds in ~1 ms with 0 WordPress boot and 0 SQL queries.
 * On MISS, logout, edit, query string, maintenance mode, or Redis error:
 * transparently falls through to WordPress's index.php.
 */

if (!function_exists('apda_fast_site_decode_payload')) {
    function apda_fast_site_decode_payload($raw) {
        if (!is_string($raw) || $raw === '') {
            return '';
        }
        if (strncmp($raw, 'ZD:', 3) === 0) {
            if (!function_exists('gzinflate')) {
                return '';
            }
            $out = @gzinflate(substr($raw, 3));
            return is_string($out) ? $out : '';
        }
        return $raw;
    }
}

// The maintenance marker path is MAINTENANCE_MARKER in scripts/deploy/server.py; tests/deploy keep them equal.
if (!function_exists('apda_fast_site_try_serve')) {
    function apda_fast_site_try_serve($server, $cookies, $redis = null, $maintenance_file = '/var/lib/apda-forum-deploy/maintenance') {
        $t0 = microtime(true);

        if (strtoupper((string) ($server['REQUEST_METHOD'] ?? '')) !== 'GET') {
            return array('hit' => false);
        }

        if (!empty($server['QUERY_STRING'])) {
            return array('hit' => false);
        }

        if ($maintenance_file !== '' && file_exists($maintenance_file)) {
            return array('hit' => false);
        }

        $uri = (string) ($server['REQUEST_URI'] ?? '');
        if ($uri === '' || strpos($uri, '?') !== false) {
            return array('hit' => false);
        }

        $lower_path = strtolower($uri);
        if ($lower_path === '/forum' || strpos($lower_path, '/forum/') === 0) {
            return array('hit' => false);
        }

        $blocked_prefixes = array(
            '/wp-admin', '/wp-login', '/wp-json', '/wp-cron', '/xmlrpc',
            '/oauth', '/login', '/register', '/registration',
            '/password', '/lost-password', '/account', '/profile', '/my-profile',
            '/submissions', '/subscriptions', '/captcha', '/mailpoet',
            '/submit-new-blog-post', '/search-users', '/user-blogs',
            '/all-groups', '/default-user-group', '/users', '/feed', '/schedule',
        );
        $env_slug = getenv('APDA_LOGIN_SLUG');
        if (is_string($env_slug) && trim($env_slug, '/') !== '') {
            $blocked_prefixes[] = '/' . strtolower(trim($env_slug, '/'));
        }
        foreach ($blocked_prefixes as $pfx) {
            if ($lower_path === $pfx || strpos($lower_path, $pfx.'/') === 0) {
                return array('hit' => false);
            }
        }
        // Bypass opaque single-segment hex login slugs (e.g. WPS Hide Login).
        if (preg_match('#^/[a-f0-9]{10,}(?:/|$)#', $lower_path)) {
            return array('hit' => false);
        }

        $cookie_val = '';
        foreach ($cookies as $k => $v) {
            $ks = (string) $k;
            if (strpos($ks, 'comment_author_') === 0 || strpos($ks, 'wp-postpass_') === 0) {
                return array('hit' => false);
            }
            if (strpos($ks, 'wordpress_logged_in_') === 0 && is_string($v) && $v !== '') {
                $cookie_val = $v;
            }
        }

        $is_logged_in = false;
        $sig          = '';
        if ($cookie_val !== '') {
            $parts = explode('|', $cookie_val);
            if (count($parts) < 4 || (int) $parts[1] <= time()) {
                return array('hit' => false);
            }
            // If user is logged into WordPress but lacks the unified apda_sso cookie yet,
            // fall through to WordPress once so apda-sso.php mints it transparently.
            if (empty($cookies['apda_sso'])) {
                return array('hit' => false);
            }
            $is_logged_in = true;
            $sig          = hash('sha256', $cookie_val);
        }

        $norm_path = ($uri !== '/' && substr($uri, -1) !== '/') ? ($uri.'/') : $uri;
        $uri_hash  = hash('sha256', $norm_path);
        $pfx       = 'apda_site_edge:';
        $fpfx      = 'apda_af_edge:';

        if ($redis === null) {
            if (!class_exists('Redis')) {
                return array('hit' => false);
            }
            try {
                $redis = new Redis();
                if (!@$redis->pconnect('127.0.0.1', 6379, 0.04)) {
                    return array('hit' => false);
                }
                $redis->setOption(Redis::OPT_READ_TIMEOUT, 0.05);
            } catch (Throwable $e) {
                return array('hit' => false);
            }
        }

        try {
            if ($is_logged_in) {
                $meta = $redis->mget(array(
                    $pfx.'sess:'.$sig,
                    $pfx.'gen:site',
                    $pfx.'gen:users',
                    $fpfx.'gen:content',
                ));
                $sess_raw = isset($meta[0]) && is_string($meta[0]) ? $meta[0] : '';
                if ($sess_raw === '') {
                    return array('hit' => false);
                }
                $sess_parts = explode('|', $sess_raw, 2);
                $sess_uid   = (isset($sess_parts[0]) && is_numeric($sess_parts[0])) ? (int) $sess_parts[0] : 0;
                $sess_tier  = isset($sess_parts[1]) ? (string) $sess_parts[1] : 'staff';
                if ($sess_uid <= 0) {
                    return array('hit' => false);
                }

                $sgen = (isset($meta[1]) && is_numeric($meta[1]) && (int) $meta[1] >= 1) ? (int) $meta[1] : 1;
                $ugen = (isset($meta[2]) && is_numeric($meta[2]) && (int) $meta[2] >= 1) ? (int) $meta[2] : 1;
                $fgen = (isset($meta[3]) && is_numeric($meta[3]) && (int) $meta[3] >= 1) ? (int) $meta[3] : 1;

                $priv_key = $pfx.'p:u:'.$sig.':'.$sgen.':'.$ugen.':'.$fgen.':'.$uri_hash;
                if ($sess_tier === 'member') {
                    $shared_key = $pfx.'p:member:'.$sgen.':'.$ugen.':'.$fgen.':'.$uri_hash;
                    $vals = $redis->mget(array($priv_key, $shared_key));
                    if (isset($vals[0]) && is_string($vals[0]) && $vals[0] !== '') {
                        $html = apda_fast_site_decode_payload($vals[0]);
                        if ($html !== '') {
                            return array(
                                'hit'    => true,
                                'mode'   => 'user',
                                'html'   => $html,
                                'dur_ms' => round((microtime(true) - $t0) * 1000, 2),
                            );
                        }
                    }
                    if (isset($vals[1]) && is_string($vals[1]) && $vals[1] !== '') {
                        $html = apda_fast_site_decode_payload($vals[1]);
                        if ($html !== '') {
                            return array(
                                'hit'    => true,
                                'mode'   => 'member',
                                'html'   => $html,
                                'dur_ms' => round((microtime(true) - $t0) * 1000, 2),
                            );
                        }
                    }
                } else {
                    $raw = $redis->get($priv_key);
                    $html = apda_fast_site_decode_payload($raw);
                    if ($html !== '') {
                        return array(
                            'hit'    => true,
                            'mode'   => 'user',
                            'html'   => $html,
                            'dur_ms' => round((microtime(true) - $t0) * 1000, 2),
                        );
                    }
                }
            } else {
                $meta = $redis->mget(array(
                    $pfx.'gen:site',
                    $fpfx.'gen:content',
                ));
                $sgen = (isset($meta[0]) && is_numeric($meta[0]) && (int) $meta[0] >= 1) ? (int) $meta[0] : 1;
                $fgen = (isset($meta[1]) && is_numeric($meta[1]) && (int) $meta[1] >= 1) ? (int) $meta[1] : 1;

                $raw = $redis->get($pfx.'p:anon:'.$sgen.':'.$fgen.':'.$uri_hash);
                $html = apda_fast_site_decode_payload($raw);
                if ($html !== '') {
                    return array(
                        'hit'    => true,
                        'mode'   => 'anon',
                        'html'   => $html,
                        'dur_ms' => round((microtime(true) - $t0) * 1000, 2),
                    );
                }
            }
        } catch (Throwable $e) {
            return array('hit' => false);
        }

        return array('hit' => false);
    }
}

if (!defined('APDA_FAST_SITE_TEST')) {
    $apda_site_res = apda_fast_site_try_serve($_SERVER, $_COOKIE);
    if (!empty($apda_site_res['hit'])) {
        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: text/html; charset=UTF-8');
            if ($apda_site_res['mode'] === 'anon') {
                header('Cache-Control: public, max-age=60, stale-while-revalidate=300');
                header(sprintf('Server-Timing: af_site_edge;dur=%.2f, af_db;desc="0q", af_cache;desc="anon-hit"', $apda_site_res['dur_ms']));
            } else {
                header('Cache-Control: private, no-store, max-age=0');
                $desc = $apda_site_res['mode'] === 'member' ? 'member-hit' : 'user-hit';
                header(sprintf('Server-Timing: af_site_edge;dur=%.2f, af_db;desc="0q", af_cache;desc="%s"', $apda_site_res['dur_ms'], $desc));
            }
            header('Vary: Accept-Encoding, Cookie');
        }
        echo $apda_site_res['html'];
        exit;
    }

    if (is_file(__DIR__.'/index.php')) {
        require __DIR__.'/index.php';
    }
}
