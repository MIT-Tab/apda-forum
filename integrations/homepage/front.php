<?php
namespace APDA\Homepage;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/schedule.php';

$events = array_slice(upcoming_events(), 0, 4);
$tournaments = array_filter($events, __NAMESPACE__ . '\\is_tournament');
$resources = [
    ['Schedule', SCHEDULE],
    ['MIT-TAB', 'https://nu-tab.com/'],
    ['Speaker scale', 'https://docs.google.com/document/d/1yptW79G1oL9mNDhCPcuZf0zwibPtz05-Xg6qjGjC9FU/edit'],
    ['Rulebook', home_url('/about/official-apda-rulebook/')],
    ['Bylaws', home_url('/about/by-laws/')],
    ['Motion wording guide', 'https://docs.google.com/document/d/1NDDpfFhQ90fU0hde_u3CmwyVTz8okVcLM9fJMU75hgQ/edit?usp=sharing'],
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
                    <h1><span>American Parliamentary</span> <span>Debate Association</span></h1>
                    <div class="intro-links">
                        <a href="<?php echo esc_url(home_url('/for-novices/')); ?>">How debate works</a>
                        <i aria-hidden="true" class="orn"></i>
                        <a href="https://results.apda.online/core/videos/">Watch a round</a>
                    </div>
                </div>
                <?php require __DIR__ . '/flow.php'; ?>
                <div id="resources" role="group" aria-labelledby="index-name" tabindex="-1">
                    <span id="index-name">Resources</span>
                    <?php foreach ($resources as [$name, $href]) : ?>
                        <a href="<?php echo esc_url($href); ?>"><?php echo esc_html($name); ?></a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="home-width digest">
        <section aria-labelledby="upcoming">
            <header>
                <h2 id="upcoming">Upcoming events</h2>
                <a class="viewseason" href="<?php echo esc_url(SCHEDULE); ?>">Full schedule</a>
                <details class="calendar">
                    <summary>Calendar</summary>
                    <div class="calendar-links">
                        <a href="<?php echo esc_url(SCHEDULE . 'apda.ics'); ?>">Download calendar (.ics)</a>
                        <?php if ($tournaments) : ?>
                            <span>Add to Google Calendar</span>
                            <?php foreach ($tournaments as $event) : ?>
                                <a href="<?php echo esc_url(calendar_link($event)); ?>"><?php echo esc_html($event['name'] . ' · ' . event_dates($event)); ?></a>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </details>
            </header>
            <?php if (!$events) : ?>
                <p>Check the <a href="<?php echo esc_url(SCHEDULE); ?>">schedule</a> for upcoming dates.</p>
            <?php else : ?>
                <table id="events" aria-labelledby="upcoming">
                    <colgroup><col class="when"><col><col class="format"></colgroup>
                    <thead><tr><th scope="col">Date</th><th scope="col">Event</th><th scope="col">Format</th></tr></thead>
                    <tbody>
                        <?php foreach ($events as $event) : ?>
                            <?php
                            $name = preg_replace('/ \(Non-Sanctioned\)$/i', '', $event['name']);
                            $format = str_replace('Semi-Open', 'Semi‑open', $event['format']);
                            if (!$format && $name === $event['name'] && !is_tournament($event)) {
                                $format = 'League business';
                            }
                            ?>
                            <tr>
                                <td><time datetime="<?php echo esc_attr((new \DateTimeImmutable($event['start']))->format('Y-m-d')); ?>"><?php echo esc_html(event_dates($event)); ?></time></td>
                                <th scope="row">
                                    <?php if ($event['tournament']) : ?>
                                        <a href="<?php echo esc_url($event['tournament']); ?>"><?php echo esc_html($name); ?></a>
                                    <?php elseif ($event['invite']) : ?>
                                        <a href="<?php echo esc_url($event['invite']); ?>" aria-label="<?php echo esc_attr($name . ' invite'); ?>"><?php echo esc_html($name); ?></a>
                                    <?php else : ?>
                                        <?php echo esc_html($name); ?>
                                    <?php endif; ?>
                                    <?php if ($name !== $event['name']) : ?><small>Non‑sanctioned</small><?php endif; ?>
                                    <?php if ($event['tournament'] && $event['invite']) : ?>
                                        <small><a href="<?php echo esc_url($event['invite']); ?>" aria-label="<?php echo esc_attr($name . ' invite'); ?>">Invite</a></small>
                                    <?php endif; ?>
                                </th>
                                <td><?php echo esc_html($format ?: '—'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>
        <section class="recent" aria-labelledby="recent-results">
            <header>
                <h2 id="recent-results">Recent results</h2>
                <a href="https://results.apda.online/core/tournaments/">Past results</a>
            </header>
            <?php
            // Retain APDA's cached server-rendered results and its iframe fallback.
            echo \ApdaBrandChrome::upgrade_recent_results_embed(
                '<iframe src="https://results.apda.online/core/widgets/recent-results/" title="Recent results"></iframe>'
            );
            ?>
        </section>
    </div>
    <section class="join">
        <div class="home-width">
            <div>
                <h2>Your first round</h2>
                <p>Government makes a case. Opposition challenges it. Each team has two speakers. The first speaker on each side returns for a rebuttal.</p>
                <div class="join-links">
                    <a href="<?php echo esc_url(home_url('/category/nm-guides/')); ?>">Novice guides</a>
                    <a href="<?php echo esc_url(home_url('/committees/expansion/')); ?>">Start a team at your college</a>
                </div>
            </div>
            <figure class="speeches">
                <figcaption>Speaking order &amp; maximum times</figcaption>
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
