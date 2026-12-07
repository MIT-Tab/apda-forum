<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Redis edge cache coordinator for the pre-WordPress fast partial endpoint (apda-fast-partial.php).
 *
 * Security & freshness model:
 * - Every cached partial is strictly bound to the SHA-256 hash of the user's active
 *   WordPress LOGGED_IN_COOKIE, and only stored AFTER full WordPress authentication,
 *   capability checks, and plugin access checks (restrict-content-by-role, members,
 *   AsgarosForumPermissions) have succeeded.
 * - Every cache key incorporates synchronous Redis generation counters:
 *     - gen:content   (bumped on every topic/post/edit/delete/sticky/close/approve/move)
 *     - gen:users     (bumped on every user/role/profile mutation)
 *     - gen:reactions (bumped on every reaction toggle; included on topic views only)
 *     - ugen:<uid>    (bumped on mark-read, reaction, subscribe, poll vote, logout)
 * - Topic partials are ONLY cached for speculative prefetch requests (X-AF-Prefetch: 1)
 *   so view counts and read markers are always recorded when a topic is activated.
 * - Logout (clear_auth_cookie) immediately deletes the session pointer and bumps ugen:<uid>.
 */
class AsgarosForumEdgeCache {
    const PREFIX      = 'apda_af_edge:';
    const SESSION_TTL = 180;
    const PARTIAL_TTL = 120;

    private static $redis        = null;
    private static $redis_tried  = false;
    private static $test_client  = null;

    public static function set_client_for_test($client) {
        self::$test_client = $client;
        self::$redis       = null;
        self::$redis_tried = false;
    }

    public static function get_redis() {
        if (self::$test_client !== null) {
            return self::$test_client;
        }
        if (self::$redis_tried) {
            return self::$redis;
        }
        self::$redis_tried = true;

        if (!class_exists('Redis')) {
            return null;
        }

        // Only enable cross-request edge caching when an external object cache is active (or explicitly opted in).
        if (!AsgarosForumCache::enabled()) {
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

    public static function normalize_uri($request_uri, $home_path = '') {
        $uri    = (string) $request_uri;
        $parsed = parse_url($uri);
        $path   = isset($parsed['path']) ? (string) $parsed['path'] : '/';
        $query  = isset($parsed['query']) ? (string) $parsed['query'] : '';

        if ($home_path !== '') {
            $clean_home = rtrim($home_path, '/');
            if ($clean_home !== '' && $path === $clean_home) {
                $path = $clean_home.'/';
            }
        }

        if ($query !== '') {
            parse_str($query, $params);
            unset($params['af_partial']);
            if (!empty($params)) {
                ksort($params);
                $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
            } else {
                $query = '';
            }
        }

        return ($query !== '') ? ($path.'?'.$query) : $path;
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

    public static function bump_global($bucket) {
        $bucket = preg_replace('/[^a-z0-9_]/i', '', (string) $bucket);
        if ($bucket === '') {
            return;
        }
        $r = self::get_redis();
        if (!$r) {
            return;
        }
        try {
            $r->incr(self::PREFIX.'gen:'.$bucket);
        } catch (Throwable $e) {
            // Non-fatal: edge cache will expire naturally.
        }
    }

    public static function bump_user($user_id, $include_topics = true) {
        $uid = (int) $user_id;
        if ($uid <= 0) {
            return;
        }
        $r = self::get_redis();
        if (!$r) {
            return;
        }
        try {
            $r->incr(self::PREFIX.'ugen:'.$uid);
            if ($include_topics) {
                $r->incr(self::PREFIX.'tsgen:'.$uid);
            }
        } catch (Throwable $e) {
            // Non-fatal.
        }
    }

    public static function revoke_session($user_id = 0) {
        $r = self::get_redis();
        if (!$r) {
            return;
        }
        $sig = self::get_logged_in_cookie_sig();
        try {
            if ($sig !== '') {
                $r->del(self::PREFIX.'sess:'.$sig);
            }
            if ((int) $user_id > 0) {
                $r->incr(self::PREFIX.'ugen:'.((int) $user_id));
                $r->incr(self::PREFIX.'tsgen:'.((int) $user_id));
            }
        } catch (Throwable $e) {
            // Non-fatal.
        }
    }

    public static function prime_session($user_id) {
        $uid = (int) $user_id;
        if ($uid <= 0) {
            return;
        }
        $sig = self::get_logged_in_cookie_sig();
        if ($sig === '') {
            return;
        }
        $r = self::get_redis();
        if (!$r) {
            return;
        }
        try {
            $r->setex(self::PREFIX.'sess:'.$sig, self::SESSION_TTL, (string) $uid);
        } catch (Throwable $e) {
            // Non-fatal.
        }
    }

    public static function store_partial($user_id, $view, $request_uri, $is_speculative, $json_payload, $home_path = '') {
        $uid = (int) $user_id;
        if ($uid <= 0 || !is_string($json_payload) || $json_payload === '') {
            return false;
        }

        // Never cache non-speculative topic partials at the edge, or topic visits/read markers would be skipped.
        if ($view === 'topic' && !$is_speculative) {
            return false;
        }

        $sig = self::get_logged_in_cookie_sig();
        if ($sig === '') {
            return false;
        }

        $r = self::get_redis();
        if (!$r) {
            return false;
        }

        $norm_uri = self::normalize_uri($request_uri, $home_path);
        $uri_hash = hash('sha256', $norm_uri);

        try {
            $vals = $r->mget(array(
                self::PREFIX.'gen:content',
                self::PREFIX.'gen:users',
                self::PREFIX.'gen:reactions',
                self::PREFIX.'ugen:'.$uid,
                self::PREFIX.'tsgen:'.$uid,
            ));
            $cgen  = (isset($vals[0]) && is_numeric($vals[0]) && (int) $vals[0] >= 1) ? (int) $vals[0] : 1;
            $ugen  = (isset($vals[1]) && is_numeric($vals[1]) && (int) $vals[1] >= 1) ? (int) $vals[1] : 1;
            $rgen  = (isset($vals[2]) && is_numeric($vals[2]) && (int) $vals[2] >= 1) ? (int) $vals[2] : 1;
            $user  = (isset($vals[3]) && is_numeric($vals[3]) && (int) $vals[3] >= 1) ? (int) $vals[3] : 1;
            $tsgen = (isset($vals[4]) && is_numeric($vals[4]) && (int) $vals[4] >= 1) ? (int) $vals[4] : 1;

            $spec_bucket = ($view === 'topic') ? 'spec' : 'any';
            $rgen_key    = ($view === 'topic') ? $rgen : 0;
            $user_key    = ($view === 'topic') ? $tsgen : $user;

            $payload_key = self::PREFIX.'p:'.$sig.':'.$cgen.':'.$ugen.':'.$rgen_key.':'.$user_key.':'.$spec_bucket.':'.$uri_hash;

            $r->setex(self::PREFIX.'sess:'.$sig, self::SESSION_TTL, (string) $uid);
            $r->setex($payload_key, self::PARTIAL_TTL, $json_payload);
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}
