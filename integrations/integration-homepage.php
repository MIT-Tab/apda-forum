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

function enqueue_home_assets(): void {
    global $asgarosforum;
    $base = $asgarosforum->plugin_url;
    wp_enqueue_style('apda-home', $base . 'skin/apda-home.css', [], $asgarosforum->version);
    wp_enqueue_script('apda-home', $base . 'js/apda-home.js', [], $asgarosforum->version, true);
}

add_filter('template_include', __NAMESPACE__ . '\\front_template');
