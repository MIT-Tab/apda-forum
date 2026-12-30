<?php
namespace APDA\Calculator;

if (!defined('ABSPATH')) {
    exit;
}

// The old /calc/ directory is served by Apache before WordPress is reached.
// Give the league menu a working route even while that directory still exists.
function url(): string {
    return home_url('/point-calculator/');
}

function menu_links($items) {
    if (!is_array($items) || !class_exists('ApdaBrandChrome') || is_admin()) {
        return $items;
    }

    $hosts = ['apda.online', 'www.apda.online', wp_parse_url(home_url('/'), PHP_URL_HOST)];
    foreach ($items as $index => $item) {
        $parts = wp_parse_url($item->url ?? '');
        if (!in_array($parts['path'] ?? '', ['/calc', '/calc/', '/calc/index.php'], true)
            || (isset($parts['host']) && !in_array(strtolower($parts['host']), $hosts, true))) {
            continue;
        }
        // Never change the stored item or the object in the WordPress cache.
        $items[$index] = clone $item;
        $items[$index]->url = url();
        if (isset($parts['query'])) {
            parse_str($parts['query'], $args);
            $counts = array_intersect_key($args, array_flip(['teams', 'teamCount', 'schools']));
            $items[$index]->url = add_query_arg(array_filter($counts, 'is_numeric'), url());
        }
    }
    return $items;
}
add_filter('wp_get_nav_menu_items', __NAMESPACE__ . '\\menu_links');

// This is a read-only tool, with no post, permalink flush or activation step.
// Match only these paths, including legacy bookmarks if routed through WordPress.
function is_calculator_request(): bool {
    $path = wp_parse_url(wp_unslash($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    $base = wp_parse_url(home_url('/'), PHP_URL_PATH);
    if (!in_array($path, [$base . 'point-calculator/', $base . 'point-calculator',
        $base . 'calc/', $base . 'calc', $base . 'calc/index.php'], true)) {
        return false;
    }
    return class_exists('ApdaBrandChrome') && !is_admin() && !wp_doing_ajax() && !is_preview()
        && !is_customize_preview() && !is_feed() && !is_search() && !(defined('REST_REQUEST') && REST_REQUEST)
        && in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true);
}

function route(): void {
    if (!is_calculator_request()) {
        return;
    }

    global $wp_query;
    $wp_query->is_404 = false;
    status_header(200);
    remove_action('template_redirect', 'redirect_canonical');
    add_filter('pre_get_document_title', static fn() => 'APDA Point Calculator');
    add_filter('template_include', static fn() => __DIR__ . '/calculator/page.php', 99);
    add_action('wp_enqueue_scripts', __NAMESPACE__ . '\\enqueue_assets', 20);
}
add_action('template_redirect', __NAMESPACE__ . '\\route', 0);

function enqueue_assets(): void {
    global $asgarosforum;
    if (get_template() === 'bloghash') {
        wp_dequeue_script('bloghash');
    }
    $base = $asgarosforum->plugin_url;
    $version = $asgarosforum->version;
    wp_enqueue_style('apda-home', $base . 'skin/apda-home.css', [], $version);
    wp_enqueue_style('apda-calc', $base . 'skin/apda-calc.css', ['apda-home'], $version);
    wp_enqueue_script('apda-calc', $base . 'js/apda-calc.js', [], $version, true);
}
