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
    add_action('wp_enqueue_scripts', __NAMESPACE__ . '\\enqueue_home_assets', 20);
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

function enqueue_home_assets(): void {
    global $asgarosforum;
    $base = $asgarosforum->plugin_url;
    // This template renders the APDA drawer. The theme's second menu script
    // assumes its own header exists when crossing the mobile breakpoint.
    if (get_template() === 'bloghash') {
        wp_dequeue_script('bloghash');
    }
    wp_enqueue_style('apda-home', $base . 'skin/apda-home.css', [], $asgarosforum->version);
    wp_enqueue_script('apda-home', $base . 'js/apda-home.js', [], $asgarosforum->version, true);
}

add_filter('template_include', __NAMESPACE__ . '\\front_template');

// Keep the interactive timing reference with the existing novice introduction.
// WordPress still owns the page content, including previews and revisions.
function show_speaking_times(): bool {
    return class_exists('ApdaBrandChrome') && is_page('for-novices') && !is_front_page()
        && !is_admin() && !is_feed() && !is_preview() && !is_customize_preview()
        && !(defined('REST_REQUEST') && REST_REQUEST) && !post_password_required();
}

function enqueue_speaking_assets(): void {
    global $asgarosforum;
    if (!show_speaking_times()) {
        return;
    }
    $base = $asgarosforum->plugin_url;
    wp_enqueue_style('apda-speeches', $base . 'skin/apda-speeches.css', [], $asgarosforum->version);
    wp_enqueue_script('apda-speeches', $base . 'js/apda-speeches.js', [], $asgarosforum->version, true);
}
add_action('wp_enqueue_scripts', __NAMESPACE__ . '\\enqueue_speaking_assets');

function novice_speaking_times($content) {
    if (!in_the_loop() || !is_main_query() || get_the_ID() !== get_queried_object_id()
        || !show_speaking_times() || str_contains($content, 'id="speaking-times"')) {
        return $content;
    }
    ob_start();
    require __DIR__ . '/homepage/speeches.php';
    return ob_get_clean() . $content;
}
add_filter('the_content', __NAMESPACE__ . '\\novice_speaking_times', 20);
