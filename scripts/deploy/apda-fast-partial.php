<?php
/**
 * Pre-WordPress fast partial edge for APDA Forum (X-AF-Partial: 1).
 *
 * Install to the WordPress web root (next to index.php) and route GET /forum/*
 * requests with header X-AF-Partial: 1 here via .htaccess before WordPress's catch-all.
 *
 * On a Redis edge hit (validated by active LOGGED_IN_COOKIE SHA-256 + live generation keys),
 * serves the JSON partial in ~2 ms with 0 WordPress boot and 0 SQL queries.
 * On any miss, logout, mutation, maintenance mode, or Redis error, transparently falls through
 * to WordPress's index.php.
 */

if (!function_exists('apda_fast_partial_normalize_uri')) {
    function apda_fast_partial_normalize_uri($request_uri, $forum_prefix = '/forum') {
        $parsed = parse_url((string) $request_uri);
        $path   = isset($parsed['path']) ? (string) $parsed['path'] : '/';
        $query  = isset($parsed['query']) ? (string) $parsed['query'] : '';

        $clean_prefix = rtrim((string) $forum_prefix, '/');
        if ($clean_prefix !== '' && $path === $clean_prefix) {
            $path = $clean_prefix.'/';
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
}

// The maintenance marker path is MAINTENANCE_MARKER in scripts/deploy/server.py; tests/deploy keep them equal.
if (!function_exists('apda_fast_partial_try_serve')) {
    /**
     * Attempt to serve a cached JSON partial directly from Redis.
     * Returns ['hit' => true, 'json' => string, 'dur_ms' => float] on hit, or ['hit' => false] on miss.
     */
    function apda_fast_partial_try_serve($server, $cookies, $redis = null, $forum_prefix = '/forum', $maintenance_file = '/var/lib/apda-forum-deploy/maintenance') {
        $t0 = microtime(true);

        if (strtoupper((string) ($server['REQUEST_METHOD'] ?? '')) !== 'GET') {
            return array('hit' => false);
        }

        if (trim((string) ($server['HTTP_X_AF_PARTIAL'] ?? '')) !== '1') {
            return array('hit' => false);
        }

        if ($maintenance_file !== '' && file_exists($maintenance_file)) {
            return array('hit' => false);
        }

        $uri = (string) ($server['REQUEST_URI'] ?? '');
        if ($uri === '') {
            return array('hit' => false);
        }

        $lower_uri = strtolower($uri);
        $blocked   = array(
            '_wpnonce=', 'delete_topic=', 'remove_post=', 'move_topic=',
            'sticky_topic=', 'unsticky_topic=', 'open_topic=', 'close_topic=',
            'approve_topic=', 'subscribe_', 'unsubscribe_', 'report_',
            'markallread', 'addtopic', 'addpost', 'editpost', 'movetopic',
            'reply=1', 'newtopic=1', 'feed=', 'wp-admin', 'wp-login', 'logout',
        );
        foreach ($blocked as $tok) {
            if (strpos($lower_uri, $tok) !== false) {
                return array('hit' => false);
            }
        }

        $cookie_val = '';
        foreach ($cookies as $k => $v) {
            if (strpos((string) $k, 'wordpress_logged_in_') === 0 && is_string($v) && $v !== '') {
                $cookie_val = $v;
                break;
            }
        }
        if ($cookie_val === '') {
            return array('hit' => false);
        }

        $parts = explode('|', $cookie_val);
        if (count($parts) < 4 || (int) $parts[1] <= time()) {
            return array('hit' => false);
        }

        $sig         = hash('sha256', $cookie_val);
        $is_prefetch = trim((string) ($server['HTTP_X_AF_PREFETCH'] ?? '')) === '1';
        $norm_uri    = apda_fast_partial_normalize_uri($uri, $forum_prefix);
        $uri_hash    = hash('sha256', $norm_uri);
        $prefix      = 'apda_af_edge:';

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
            $meta = $redis->mget(array(
                $prefix.'sess:'.$sig,
                $prefix.'gen:content',
                $prefix.'gen:users',
                $prefix.'gen:reactions',
            ));
            if (empty($meta[0]) || !is_numeric($meta[0]) || (int) $meta[0] <= 0) {
                return array('hit' => false);
            }
            $uid  = (int) $meta[0];
            $cgen = (isset($meta[1]) && is_numeric($meta[1]) && (int) $meta[1] >= 1) ? (int) $meta[1] : 1;
            $ugen = (isset($meta[2]) && is_numeric($meta[2]) && (int) $meta[2] >= 1) ? (int) $meta[2] : 1;
            $rgen = (isset($meta[3]) && is_numeric($meta[3]) && (int) $meta[3] >= 1) ? (int) $meta[3] : 1;

            $ugens    = $redis->mget(array($prefix.'ugen:'.$uid, $prefix.'tsgen:'.$uid));
            $user_gen = (isset($ugens[0]) && is_numeric($ugens[0]) && (int) $ugens[0] >= 1) ? (int) $ugens[0] : 1;
            $ts_gen   = (isset($ugens[1]) && is_numeric($ugens[1]) && (int) $ugens[1] >= 1) ? (int) $ugens[1] : 1;

            $keys = array(
                $prefix.'p:'.$sig.':'.$cgen.':'.$ugen.':0:'.$user_gen.':any:'.$uri_hash,
            );
            if ($is_prefetch) {
                $keys[] = $prefix.'p:'.$sig.':'.$cgen.':'.$ugen.':'.$rgen.':'.$ts_gen.':spec:'.$uri_hash;
            }

            $payloads = $redis->mget($keys);
            foreach ($payloads as $json) {
                if (is_string($json) && $json !== '' && $json[0] === '{') {
                    return array(
                        'hit'    => true,
                        'json'   => $json,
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

if (!defined('APDA_FAST_PARTIAL_TEST')) {
    $apda_edge_res = apda_fast_partial_try_serve($_SERVER, $_COOKIE);
    if (!empty($apda_edge_res['hit'])) {
        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: private, no-store, max-age=0');
            header('Vary: X-AF-Partial, X-AF-Prefetch, Cookie');
            header('X-Robots-Tag: noindex, nofollow');
            header(sprintf('Server-Timing: af_edge;dur=%.2f, af_db;desc="0q", af_cache;desc="edge-hit"', $apda_edge_res['dur_ms']));
        }
        echo $apda_edge_res['json'];
        exit;
    }

    // Seamless fallback to full WordPress on any cache miss, write, or auth check.
    if (is_file(__DIR__.'/index.php')) {
        require __DIR__.'/index.php';
    }
}
