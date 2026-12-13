<?php
namespace APDA\Homepage;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/schedule.php';

$today = (new \DateTimeImmutable('now', new \DateTimeZone('America/New_York')))->format('Ymd');
$events = upcoming_events();
$featured = next_tournament($events);
$resources = [
    ['MIT-TAB', 'https://nu-tab.com/'],
    ['Rulebook', home_url('/about/official-apda-rulebook/')],
    ['Speaker scale', 'https://docs.google.com/document/d/1yptW79G1oL9mNDhCPcuZf0zwibPtz05-Xg6qjGjC9FU/edit'],
    ['Bylaws', home_url('/about/by-laws/')],
    ['Judging guide', 'https://docs.google.com/document/d/1YKdiXciYZ8l0ecffcxS_u490TivqPwSPRVxSUhwuh5U/edit'],
    ['Past results', 'https://results.apda.online/core/tournaments/'],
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
                    <p class="description">At APDA’s college tournaments, you and a partner debate a new question every round.</p>
                    <div class="intro-links">
                        <a href="<?php echo esc_url(home_url('/for-novices/')); ?>">How debate works <span aria-hidden="true">→</span></a>
                        <a href="https://results.apda.online/core/videos/">Watch a round <span aria-hidden="true">→</span></a>
                    </div>
                </div>
                <?php require __DIR__ . '/flow.php'; ?>
            </div>
            <nav id="resources" aria-label="Debate resources" tabindex="-1">
                <div class="next-date">
                    <?php if ($featured) : ?>
                        <strong><?php echo $featured['start'] <= $today ? 'Happening now' : 'Next APDA tournament'; ?></strong>
                        <time datetime="<?php echo esc_attr((new \DateTimeImmutable($featured['start']))->format('Y-m-d')); ?>"><?php echo esc_html(event_dates($featured)); ?></time>
                        <span><?php echo esc_html($featured['name']); ?><?php if ($featured['format']) : ?>
                            <small><?php echo esc_html($featured['format']); ?></small>
                        <?php endif; ?></span>
                        <?php if ($featured['invite']) : ?>
                            <a href="<?php echo esc_url($featured['invite']); ?>">Invite ↗</a>
                        <?php endif; ?>
                    <?php else : ?>
                        <strong>Tournament calendar</strong>
                    <?php endif; ?>
                    <a class="schedule" href="<?php echo esc_url(SCHEDULE); ?>">Full schedule →</a>
                </div>
                <div class="index-links">
                    <span aria-hidden="true">Resources
                        <svg width="40" height="20" viewBox="0 0 40 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                            <path d="M1 13q17-8 35-2m-7-8 8 8-11 5"/>
                        </svg>
                    </span>
                    <?php foreach ($resources as [$name, $href]) : ?>
                        <a href="<?php echo esc_url($href); ?>"><?php echo esc_html($name); ?></a>
                    <?php endforeach; ?>
                </div>
            </nav>
        </div>
    </div>
    <div class="home-width bulletin">
        <section aria-labelledby="upcoming">
            <div class="section-title">
                <h2 id="upcoming">Other Events</h2>
                <div class="event-controls" hidden>
                    <button type="button" aria-label="Previous events" aria-controls="events">←</button>
                    <span class="event-page"></span>
                    <button type="button" aria-label="Next events" aria-controls="events">→</button>
                </div>
            </div>
            <div id="events" aria-live="polite" aria-atomic="true">
                <?php $groups = array_chunk(array_filter($events, static fn($event) => $event !== $featured), 4); ?>
                <?php if (!$groups) : ?>
                    <p>Check the <a href="<?php echo esc_url(SCHEDULE); ?>">schedule</a> for more dates.</p>
                <?php endif; ?>
                <?php foreach ($groups as $index => $group) : ?>
                    <ul <?php echo $index ? 'hidden' : ''; ?>>
                        <?php foreach ($group as $event) : ?>
                            <li>
                                <time datetime="<?php echo esc_attr((new \DateTimeImmutable($event['start']))->format('Y-m-d')); ?>"><?php echo esc_html(event_dates($event)); ?></time>
                                <div>
                                    <?php
                                    $name = preg_replace('/ \(Non-Sanctioned\)$/i', '', $event['name']);
                                    $details = array_filter([$event['format'], $name !== $event['name'] ? 'Non‑sanctioned' : '']);
                                    ?>
                                    <strong><?php echo esc_html($name); ?></strong>
                                    <?php if ($details) : ?><small><?php echo esc_html(implode(' · ', $details)); ?></small><?php endif; ?>
                                </div>
                                <?php if ($event['invite']) : ?>
                                    <a href="<?php echo esc_url($event['invite']); ?>" aria-label="<?php echo esc_attr($event['name'] . ' invite'); ?>">Invite ↗</a>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endforeach; ?>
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
                <p>Two students make a case for the Government. Two more challenge it for the Opposition. The first speaker on each side comes back for a rebuttal, so the person who opens the round gets the last word.</p>
                <div class="join-links">
                    <a href="<?php echo esc_url(home_url('/category/nm-guides/')); ?>">Novice guides</a>
                    <a href="<?php echo esc_url(home_url('/committees/expansion/')); ?>">Start a team at your college</a>
                </div>
            </div>
            <figure class="speeches">
                <figcaption>Speaking Order &amp; Time Limits</figcaption>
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
