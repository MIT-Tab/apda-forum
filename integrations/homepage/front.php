<?php
namespace APDA\Homepage;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/schedule.php';

$events = array_slice(upcoming_events(), 0, 4);
$tournament = next_tournament($events);
$by_date = [];
foreach ($events as $event) {
    $by_date[$event['start'] . '/' . $event['end']][] = $event;
}
$resources = [
    ['Schedule', SCHEDULE],
    ['MIT-TAB', 'https://nu-tab.com/'],
    ['Rulebook', home_url('/about/official-apda-rulebook/')],
    ['Speaker scale', 'https://docs.google.com/document/d/1yptW79G1oL9mNDhCPcuZf0zwibPtz05-Xg6qjGjC9FU/edit'],
    ['Bylaws', home_url('/about/by-laws/')],
    ['Judging guide', 'https://docs.google.com/document/d/1YKdiXciYZ8l0ecffcxS_u490TivqPwSPRVxSUhwuh5U/edit'],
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
    <div class="paper">
        <div class="home-width">
            <div class="opening">
                <div>
                    <h1><span>American Parliamentary</span> Debate Association</h1>
                    <div class="intro-links">
                        <a href="<?php echo esc_url(home_url('/for-novices/')); ?>">How debate works <span aria-hidden="true">→</span></a>
                        <a href="https://results.apda.online/core/videos/">Watch a round <span aria-hidden="true">→</span></a>
                    </div>
                </div>
                <?php require __DIR__ . '/flow.php'; ?>
            </div>
            <nav id="resources" aria-label="Debate resources" tabindex="-1">
                <span aria-hidden="true">Resources
                    <svg width="50" height="18" viewBox="0 0 50 18">
                        <path d="M2 11Q23 2 47 9L37 2M47 9L36 15" stroke="currentColor" fill="none" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </span>
                <?php foreach ($resources as [$name, $href]) : ?>
                    <a href="<?php echo esc_url($href); ?>"><?php echo esc_html($name); ?></a>
                <?php endforeach; ?>
            </nav>
        </div>
    </div>
    <div class="home-width bulletin">
        <section aria-labelledby="upcoming">
            <div class="section-title"><h2 id="upcoming">Upcoming Events</h2></div>
            <div id="events">
                <?php if (!$events) : ?>
                    <p>Check the <a href="<?php echo esc_url(SCHEDULE); ?>">schedule</a> for upcoming dates.</p>
                <?php else : ?>
                    <ul>
                        <?php foreach ($by_date as $group) : ?>
                            <li>
                                <time datetime="<?php echo esc_attr((new \DateTimeImmutable($group[0]['start']))->format('Y-m-d')); ?>">
                                    <?php echo esc_html(event_dates($group[0])); ?>
                                    <?php if ($group[0] === $tournament) : ?>
                                        <svg viewBox="0 0 100 44" preserveAspectRatio="none" role="img" aria-label="Next APDA tournament">
                                            <path d="M73 5C48 -2 4 5 3 23S57 46 84 35S94 -1 37 6" fill="none" stroke="currentColor" stroke-linecap="round" stroke-width="1.7" vector-effect="non-scaling-stroke"/>
                                        </svg>
                                    <?php endif; ?>
                                </time>
                                <div class="date-events">
                                    <?php if (count($group) > 1) : ?>
                                        <svg class="date-bracket" viewBox="0 0 10 70" preserveAspectRatio="none" aria-hidden="true">
                                            <path d="M9 1Q2 0 2 3L1 65Q1 69 9 68" stroke="currentColor" fill="none" stroke-width="1.4" stroke-linecap="round" vector-effect="non-scaling-stroke"/>
                                        </svg>
                                    <?php endif; ?>
                                    <?php foreach ($group as $event) : ?>
                                        <?php
                                        $name = preg_replace('/ \(Non-Sanctioned\)$/i', '', $event['name']);
                                        $details = array_filter([$event['format'], $name !== $event['name'] ? 'Non‑sanctioned' : '']);
                                        ?>
                                        <div class="event">
                                            <strong><?php echo esc_html($name); ?></strong>
                                            <?php if ($details) : ?><small><?php echo esc_html(implode(' · ', $details)); ?></small><?php endif; ?>
                                            <?php if ($event['invite']) : ?>
                                                <a href="<?php echo esc_url($event['invite']); ?>" aria-label="<?php echo esc_attr($name . ' invite'); ?>">Invite</a>
                                            <?php elseif (is_tournament($event)) : ?>
                                                <a href="<?php echo esc_url(calendar_link($event)); ?>" aria-label="Add <?php echo esc_attr($name); ?> to Google Calendar">Save date</a>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
            <a class="more" href="<?php echo esc_url(SCHEDULE . 'apda.ics'); ?>">Download calendar</a>
        </section>
        <div class="recent">
            <?php
            // Retain APDA's cached server-rendered results and its iframe fallback.
            echo \ApdaBrandChrome::upgrade_recent_results_embed(
                '<iframe src="https://results.apda.online/core/widgets/recent-results/" title="Recent results"></iframe>'
            );
            ?>
            <a class="more" href="https://results.apda.online/core/tournaments/">Past results</a>
        </div>
        <section class="topics" aria-labelledby="forum-title">
            <div class="section-title"><h2 id="forum-title">From the Forum</h2></div>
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
            <a class="more" href="<?php echo esc_url(home_url('/forum/')); ?>">All topics</a>
        </section>
    </div>
    <section class="join paper">
        <div class="home-width">
            <div>
                <h2>Your First Round</h2>
                <p>At APDA tournaments, college students debate in teams of two. Government makes a case and Opposition challenges it. Both first speakers return for rebuttals, so whoever opens the round gets the last word.</p>
                <div class="join-links">
                    <a href="<?php echo esc_url(home_url('/category/nm-guides/')); ?>">Novice guides</a>
                    <a href="<?php echo esc_url(home_url('/committees/expansion/')); ?>">Start a team at your college</a>
                </div>
            </div>
            <figure class="speeches">
                <figcaption>Speaking Order &amp; Maximum Times</figcaption>
                <ol>
                    <li><abbr title="Prime Minister Constructive">PMC</abbr> 7:30</li>
                    <li><abbr title="Leader of Opposition Constructive">LOC</abbr> 8:30</li>
                    <li><abbr title="Member of Government">MG</abbr> 8:30</li>
                    <li><abbr title="Member of Opposition">MO</abbr> 8:30</li>
                    <li><abbr title="Leader of Opposition Rebuttal">LOR</abbr> 4:30</li>
                    <li><abbr title="Prime Minister Rebuttal">PMR</abbr> 5:30</li>
                </ol>
                <svg viewBox="0 0 600 65" aria-hidden="true">
                    <path d="M308 4q0 16 22 12l46-1q23-1 24 14 0-14 24-13l54 2q18 0 17-15" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/>
                    <text x="400" y="54" fill="currentColor" text-anchor="middle">Opp block</text>
                </svg>
            </figure>
        </div>
    </section>
</main>
<footer class="home-width home-footer">
    <span>© <?php echo esc_html(wp_date('Y')); ?> American Parliamentary Debate Association</span>
    <a href="<?php echo esc_url(home_url('/about/contacts/')); ?>">Contact APDA</a>
    <a href="<?php echo esc_url(home_url('/about/meet-the-board/')); ?>">Executive Board</a>
    <a href="<?php echo esc_url(home_url('/committees/')); ?>">Committees</a>
    <?php if (!is_user_logged_in() && get_option('users_can_register')) : ?>
        <a href="<?php echo esc_url(wp_registration_url()); ?>">Register</a>
    <?php endif; ?>
</footer>
<?php wp_footer(); ?>
</body>
</html>
