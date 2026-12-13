<?php
namespace APDA\Homepage;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/schedule.php';

$resources = [
    ['Schedule', SCHEDULE, 'M4 5h16v16H4z M8 3v4m8-4v4M4 10h16M8 14h1m3 0h1m3 0h1M8 17h1m3 0h1'],
    ['MIT-TAB', 'https://nu-tab.com/', 'M3 4h18v16H3zM3 9h18M3 14h18M10 9v11'],
    ['Rulebook', home_url('/about/official-apda-rulebook/'), 'M12 6Q8 3 2 5v14q6-2 10 1 4-3 10-1V5q-6-2-10 1v14'],
    ['Bylaws', home_url('/about/by-laws/'), 'M5 3h10l4 4v14H5zM14 3v5h5M9 12h6m-6 4h5'],
    ['Speaker scale', 'https://docs.google.com/document/d/1yptW79G1oL9mNDhCPcuZf0zwibPtz05-Xg6qjGjC9FU/edit', 'M3 20h18M6 16v-4m6 4V8m6 8V4'],
    ['Recorded rounds', 'https://results.apda.online/core/videos/', 'M2 5h20v14H2zM10 9l5 3-5 3z'],
    ['Standings', 'https://results.apda.online/', 'M7 3h10v6a5 5 0 0 1-10 0zM7 5H3q0 7 5 7m9-7h4q0 7-5 7M12 14v6m-4 1h8'],
];

?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php wp_head(); ?>
</head>
<body <?php body_class('apda-front'); ?>>
<?php wp_body_open(); ?>
<a class="home-skip" href="#resources">Skip to resources</a>
<header id="masthead"><?php \ApdaBrandChrome::render_unified_header(); ?></header>
<main id="apda-home">
    <div class="exchange">
        <canvas aria-hidden="true"></canvas>
        <button type="button" class="motion-toggle" hidden aria-label="Pause animation">
            <svg width="15" height="15" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">
                <path d="M3 2h3v12H3zM10 2h3v12h-3z"/>
                <path d="M4 2l10 6-10 6z"/>
            </svg>
        </button>
        <div class="home-width">
            <h1><span>American Parliamentary</span> Debate Association</h1>
            <div class="intro-links">
                <a href="<?php echo esc_url(home_url('/for-novices/')); ?>">How debate works <span aria-hidden="true">→</span></a>
                <a href="<?php echo esc_url(home_url('/about/contacts/')); ?>">Find a team <span aria-hidden="true">→</span></a>
            </div>
        </div>
    </div>
    <nav id="resources" aria-label="Debate resources" tabindex="-1">
        <div class="home-width">
            <?php foreach ($resources as [$name, $href, $icon]) : ?>
                <a href="<?php echo esc_url($href); ?>">
                    <svg width="24" height="24" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="<?php echo esc_attr($icon); ?>"/></svg>
                    <?php echo esc_html($name); ?>
                </a>
            <?php endforeach; ?>
        </div>
    </nav>
    <div class="home-width bulletin">
        <section aria-labelledby="upcoming">
            <div class="section-title">
                <h2 id="upcoming">Upcoming events</h2>
                <div class="event-controls" hidden>
                    <button type="button" aria-label="Previous events" aria-controls="events">←</button>
                    <button type="button" aria-label="Next events" aria-controls="events">→</button>
                </div>
            </div>
            <div id="events" aria-live="polite" aria-atomic="true">
                <?php $groups = array_chunk(upcoming_events(), 4); ?>
                <?php if (!$groups) : ?>
                    <p>Check the full schedule for upcoming dates.</p>
                <?php endif; ?>
                <?php foreach ($groups as $index => $group) : ?>
                    <ul <?php echo $index ? 'hidden' : ''; ?>>
                        <?php foreach ($group as $event) : ?>
                            <li>
                                <time datetime="<?php echo esc_attr((new \DateTimeImmutable($event['start']))->format('Y-m-d')); ?>"><?php echo esc_html(event_dates($event)); ?></time>
                                <div>
                                    <strong><?php echo esc_html($event['name']); ?></strong>
                                    <?php if ($event['format']) : ?><small><?php echo esc_html($event['format']); ?></small><?php endif; ?>
                                </div>
                                <?php if ($event['invite']) : ?>
                                    <a href="<?php echo esc_url($event['invite']); ?>" aria-label="<?php echo esc_attr($event['name'] . ' invite'); ?>">Invite ↗</a>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endforeach; ?>
            </div>
            <a class="more" href="<?php echo esc_url(SCHEDULE); ?>">Full schedule →</a>
        </section>
        <div class="recent">
            <?php
            // Retain APDA's cached server-rendered results and its iframe fallback.
            echo \ApdaBrandChrome::upgrade_recent_results_embed(
                '<iframe src="https://results.apda.online/core/widgets/recent-results/" title="Recent results"></iframe>'
            );
            ?>
        </div>
        <section class="topics" aria-labelledby="forum-title">
            <div class="section-title"><h2 id="forum-title">From the forum</h2></div>
            <?php
            $length = static fn() => 100;
            add_filter('asgarosforum_filter_widget_title_length', $length);
            the_widget('AsgarosForumRecentTopics_Widget', [
                'number' => 4, 'show_avatar' => false, 'show_excerpt' => false,
            ], [
                'before_widget' => '', 'after_widget' => '',
                'before_title' => '<span hidden>', 'after_title' => '</span>',
            ]);
            remove_filter('asgarosforum_filter_widget_title_length', $length);
            ?>
            <a class="more" href="<?php echo esc_url(home_url('/forum/')); ?>">Open forum →</a>
        </section>
    </div>
    <section class="join">
        <div class="home-width">
            <div>
                <h2>Debate with a partner</h2>
                <p>In an APDA round, two students make the case for a proposal and two argue against it. Each side gets three speeches. The first speaker also gets the last word.</p>
                <a href="<?php echo esc_url(home_url('/category/nm-guides/')); ?>">Novice resources →</a>
            </div>
            <div>
                <h2>Bring APDA to your school</h2>
                <p>If your college doesn’t have a team, the Expansion Committee can help you start one and get to your first tournament.</p>
                <a href="<?php echo esc_url(home_url('/committees/expansion/')); ?>">Contact the Expansion Committee →</a>
            </div>
        </div>
    </section>
</main>
<footer class="home-width home-footer">
    <span>© <?php echo esc_html(wp_date('Y')); ?> American Parliamentary Debate Association</span>
    <a href="<?php echo esc_url(home_url('/about/meet-the-board/')); ?>">Executive Board</a>
    <a href="<?php echo esc_url(home_url('/committees/')); ?>">Committees</a>
    <?php if (!is_user_logged_in() && get_option('users_can_register')) : ?>
        <a href="<?php echo esc_url(wp_registration_url()); ?>">Register</a>
    <?php endif; ?>
</footer>
<?php wp_footer(); ?>
</body>
</html>
