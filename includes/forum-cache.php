<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Hot-path-safe generation-versioned object cache helper.
 *
 * Cross-request caching only activates when an external persistent object cache
 * (e.g. Redis) is configured, or when explicitly enabled via the
 * `asgarosforum_enable_object_cache` filter. Every write path synchronously bumps
 * its bucket generation so hot read+write threads never serve stale aggregates.
 */
class AsgarosForumCache {
    const GROUP = 'asgarosforum';

    private static $local_generations = array();

    public static function enabled() {
        $persistent = function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache();
        return (bool) apply_filters('asgarosforum_enable_object_cache', $persistent);
    }

    public static function reset_local_state() {
        self::$local_generations = array();
    }

    public static function get_generation($bucket) {
        if (isset(self::$local_generations[$bucket])) {
            return self::$local_generations[$bucket];
        }

        if (!self::enabled()) {
            return 1;
        }

        $gen = wp_cache_get('gen_'.$bucket, self::GROUP);
        if (!is_numeric($gen) || (int) $gen < 1) {
            $gen = 1;
            wp_cache_set('gen_'.$bucket, $gen, self::GROUP, 0);
        }

        self::$local_generations[$bucket] = (int) $gen;
        return self::$local_generations[$bucket];
    }

    public static function bump($bucket) {
        if (class_exists('AsgarosForumEdgeCache')) {
            AsgarosForumEdgeCache::bump_global($bucket);
        }

        if (!self::enabled()) {
            self::$local_generations[$bucket] = isset(self::$local_generations[$bucket]) ? (self::$local_generations[$bucket] + 1) : 2;
            return self::$local_generations[$bucket];
        }

        $key = 'gen_'.$bucket;
        $new = wp_cache_incr($key, 1, self::GROUP);
        if ($new === false) {
            $cur = wp_cache_get($key, self::GROUP);
            $new = (is_numeric($cur) && (int) $cur >= 1) ? ((int) $cur + 1) : 2;
            wp_cache_set($key, $new, self::GROUP, 0);
        }

        self::$local_generations[$bucket] = (int) $new;
        return self::$local_generations[$bucket];
    }

    private static function build_key($buckets, $key) {
        if (is_array($buckets)) {
            $parts = array();
            foreach ($buckets as $bucket) {
                $parts[] = $bucket.':v'.self::get_generation($bucket);
            }
            return implode('|', $parts).':'.$key;
        }

        return $buckets.':v'.self::get_generation($buckets).':'.$key;
    }

    public static function get($buckets, $key, &$found = null) {
        if (!self::enabled()) {
            $found = false;
            return false;
        }

        return wp_cache_get(self::build_key($buckets, $key), self::GROUP, false, $found);
    }

    public static function set($buckets, $key, $value, $ttl = 300) {
        if (!self::enabled()) {
            return false;
        }

        return wp_cache_set(self::build_key($buckets, $key), $value, self::GROUP, $ttl);
    }

    public static function get_raw($key, &$found = null) {
        if (!self::enabled()) {
            $found = false;
            return false;
        }

        return wp_cache_get('raw:'.$key, self::GROUP, false, $found);
    }

    public static function set_raw($key, $value, $ttl = 300) {
        if (!self::enabled()) {
            return false;
        }

        return wp_cache_set('raw:'.$key, $value, self::GROUP, $ttl);
    }

    public static function delete_raw($key) {
        if (!self::enabled()) {
            return false;
        }

        return wp_cache_delete('raw:'.$key, self::GROUP);
    }
}
