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

// Only the first page of the public category is the getting-started guide.
// Keep the chronological archive, feeds, individual posts and pagination reachable.
function novice_template($template) {
    if (!class_exists('ApdaBrandChrome') || !is_category('nm-guides') || is_paged()
        || is_admin() || is_feed() || is_preview() || is_customize_preview()
        || isset($_GET['archive']) || (defined('REST_REQUEST') && REST_REQUEST)) {
        return $template;
    }
    add_action('wp_enqueue_scripts', static function () {
        global $asgarosforum;
        if (get_template() === 'bloghash') {
            wp_dequeue_script('bloghash');
        }
        wp_enqueue_style('apda-home', $asgarosforum->plugin_url . 'skin/apda-home.css', [], $asgarosforum->version);
    }, 20);
    return __DIR__ . '/homepage/novices.php';
}
add_filter('template_include', __NAMESPACE__ . '\\novice_template');

function reading_page(): string {
    if (!class_exists('ApdaBrandChrome') || get_template() !== 'bloghash' || is_admin() || is_feed()
        || is_preview() || is_customize_preview() || !is_singular() || post_password_required()) {
        return '';
    }
    if (is_singular('post') && in_category('nm-guides', get_queried_object_id())) {
        return 'post';
    }
    foreach ([
        'official-apda-rulebook', 'for-novices', 'history', 'committees', 'contacts', 'meet-the-board',
        'about', 'by-laws', 'guide-to-apda', 'plain-language-bylaws-guide', 'articles-of-incorporation',
        'memorandum-of-understanding-with-cusid',
    ] as $slug) {
        if (is_page($slug)) {
            return $slug;
        }
    }
    return '';
}
add_filter('body_class', static function ($classes) {
    $reading = reading_page();
    if ($reading) {
        $classes[] = 'apda-reading';
        $classes[] = 'apda-reading-' . $reading;
    }
    return $classes;
});
add_filter('bloghash_sidebar_position', static function ($position) {
    $reading = reading_page();
    return $reading && $reading !== 'meet-the-board' ? 'no-sidebar' : $position;
});

// These pages were written for a theme that supplied their title above the
// content. Keep the title in the same column as the article on BlogHash.
function reading_title(): string {
    return [
        'meet-the-board' => 'Executive Board',
        'committees' => 'Committees',
        'history' => 'History of APDA',
        'for-novices' => 'For Novices',
        'contacts' => 'Member schools',
        'official-apda-rulebook' => 'APDA Rulebook',
    ][reading_page()] ?? '';
}
add_filter('bloghash_is_page_header_displayed', static function ($enabled) {
    return reading_title() ? false : $enabled;
});
add_filter('the_content', static function ($content) {
    if (!in_the_loop() || !is_main_query() || get_the_ID() !== get_queried_object_id()
        || (defined('REST_REQUEST') && REST_REQUEST)) {
        return $content;
    }
    $title = reading_title();
    if (!$title || preg_match('~<h1\b~i', $content)) {
        return $content;
    }
    $heading = '<h1 class="apda-reading-title">' . esc_html($title) . '</h1>';
    if (is_page('official-apda-rulebook')) {
        // Replace just the legacy title paragraph. The season and the actual
        // chapters continue to come from the published document.
        $content = preg_replace('~<p\b[^>]*>\s*American Parliamentary Debate Association Rulebook\s*</p>~i', $heading, $content, 1, $replaced);
        if ($replaced) {
            return $content;
        }
    }
    if (is_page('contacts')) {
        $heading = '<div class="apda-contacts-title">' . $heading
            . '<a href="' . esc_url(home_url('/committees/expansion/')) . '">Start a team at your school &raquo;</a></div>';
    }
    return $heading . $content;
}, 25);

add_action('wp_enqueue_scripts', static function () {
    global $asgarosforum;
    if (reading_page() === 'official-apda-rulebook') {
        wp_enqueue_script('apda-contents', $asgarosforum->plugin_url . 'js/apda-contents.js', [], $asgarosforum->version, true);
    } elseif (reading_page() === 'contacts') {
        wp_enqueue_script('apda-contacts', $asgarosforum->plugin_url . 'js/apda-contacts.js', [], $asgarosforum->version, true);
    }
});

// The original bylines are part of these guides. WordPress's post author is
// the person who uploaded them. Keep both the saved copy and account intact.
function guide_credit($content) {
    if (!in_the_loop() || !is_main_query() || get_the_ID() !== get_queried_object_id()
        || reading_page() !== 'post' || (defined('REST_REQUEST') && REST_REQUEST)) {
        return $content;
    }
    $credits = [
        'case-writing-basics' => 'Anika Matin, The George Washington University ’18',
        'transitioning-from-public-forum-to-apda' => 'Mac Hays and Brooke Blanton',
        'transitioning-from-apda-to-bp' => 'Dennis Su',
        'nmc-speaker-series-member-of-the-opposition' => 'Katrina Hotaling',
        'nmc-speaker-series-member-of-government' => 'Nick Devito',
        'nmc-speaker-series-prime-minister' => 'Ahmad Howard',
    ];
    $credit = $credits[get_post_field('post_name', get_the_ID())] ?? '';
    if (!$credit) {
        return $content;
    }
    $content = preg_replace('~<p\b[^>]*>\s*(?:<[^>]+>\s*)*By (?:Anika Matin|Dennis Su)[^<]*(?:</\w+>\s*)*</p>~i', '', $content, 1);
    return '<p class="apda-credits"><span>By <strong>' . esc_html($credit) . '</strong></span> '
        . '<a href="' . esc_url(home_url('/category/nm-guides/')) . '">Novice Resources</a> '
        . '<time datetime="' . esc_attr(get_the_date('c')) . '">' . esc_html(get_the_date('F j, Y')) . '</time></p>' . $content;
}
add_filter('the_content', __NAMESPACE__ . '\\guide_credit', 20);

add_filter('login_headertext', static function ($title) {
    global $interim_login;
    return !$interim_login && class_exists('ApdaBrandChrome') && did_action('login_form_login')
        ? 'Sign in to APDA' : $title;
}, 20);

// The unified header replaces the theme's menu. BlogHash's hamburger handler
// expects that removed menu when a viewport crosses its mobile breakpoint.
add_action('wp_enqueue_scripts', static function () {
    if (get_template() === 'bloghash' && !is_customize_preview()
        && has_action('bloghash_header', ['ApdaBrandChrome', 'render_unified_header']) !== false) {
        wp_dequeue_script('bloghash');
    }
}, 1001);
