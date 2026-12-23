<?php
namespace APDA\Homepage;

if (!defined('ABSPATH')) {
    exit;
}

// Only replace the public, static APDA front page. Leave previews, other
// WordPress sites and the forum's own routes under normal template control.
function front_template($template) {
    if (!is_front_page() || !is_page() || is_preview() || is_customize_preview()
        || is_paged() || post_password_required() || !class_exists('ApdaBrandChrome')
        || !apply_filters('apda_use_homepage', true)) {
        return $template;
    }

    // The production guard adds the release ID to the plugin version at
    // wp_enqueue_scripts priority 1. Read it after that to bust the browser cache.
    add_action('wp_enqueue_scripts', __NAMESPACE__ . '\\enqueue_home_assets');
    return __DIR__ . '/homepage/front.php';
}

// Let BlogHash omit the widget area and allocate the full column to the forum.
function forum_sidebar_position($position) {
    global $asgarosforum;
    return class_exists('ApdaBrandChrome') && $asgarosforum->executePlugin ? 'no-sidebar' : $position;
}
add_filter('bloghash_sidebar_position', __NAMESPACE__ . '\\forum_sidebar_position');

// The league header is also used on the forum and regular WordPress pages.
// The shared MU plugin emits its baseline header CSS at wp_head priority 999.
function print_league_styles(): void {
    global $asgarosforum;
    if (class_exists('ApdaBrandChrome')) {
        wp_register_style('apda-web', $asgarosforum->plugin_url . 'skin/apda-web/apda-web.css', [], $asgarosforum->version);
        wp_register_style('apda-board', $asgarosforum->plugin_url . 'skin/apda-web/forum.css', ['apda-web'], $asgarosforum->version);
        wp_register_style('apda-wordpress', $asgarosforum->plugin_url . 'skin/apda-web/wordpress.css', ['apda-web'], $asgarosforum->version);
        if (in_array('asgaros-forum', get_body_class(), true)) {
            wp_print_styles('apda-board');
        } elseif (get_template() === 'bloghash' || wp_style_is('apda-home')) {
            wp_print_styles('apda-wordpress');
        } else {
            wp_print_styles('apda-web');
        }
    }
}
add_action('wp_head', __NAMESPACE__ . '\\print_league_styles', 1000);

// The header follows league time. Leave the standard templates untouched.
function enqueue_christmas_header(): void {
    global $asgarosforum;
    if (!class_exists('ApdaBrandChrome') || is_preview() || is_customize_preview()
        || time() >= strtotime('2027-01-02T00:00:00-05:00')
        || (!wp_style_is('apda-home') && !$asgarosforum->executePlugin)) {
        return;
    }
    wp_enqueue_script('apda-christmas-2026', $asgarosforum->plugin_url . 'js/apda-christmas-2026.js', [], $asgarosforum->version, true);
}
add_action('wp_enqueue_scripts', __NAMESPACE__ . '\\enqueue_christmas_header', 20);

function enqueue_home_assets(): void {
    global $asgarosforum;
    $base = $asgarosforum->plugin_url;
    wp_enqueue_style('apda-home', $base . 'skin/apda-home.css', [], $asgarosforum->version);
    wp_enqueue_script('apda-home', $base . 'js/apda-home.js', [], $asgarosforum->version, true);
}

add_filter('template_include', __NAMESPACE__ . '\\front_template');
