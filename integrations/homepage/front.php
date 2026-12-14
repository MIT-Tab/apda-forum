<?php
namespace APDA\Homepage;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/schedule.php';
require_once __DIR__ . '/results.php';

$season = season_events();
$today = league_today();
$upcoming = upcoming_events($season, $today);
$past = array_reverse(array_filter($season, fn($event) => $event['end'] <= $today && $event['tournament']));
$nationals = null;
foreach ($upcoming as $event) {
    if (strcasecmp($event['format'], 'Nationals') === 0) {
        $nationals = $event;
        break;
    }
}
$resources = [
    ['Schedule', SCHEDULE],
    ['MIT-TAB', 'https://nu-tab.com/'],
    ['Speaker scale', 'https://docs.google.com/document/d/1yptW79G1oL9mNDhCPcuZf0zwibPtz05-Xg6qjGjC9FU/edit'],
    ['Rulebook', home_url('/about/official-apda-rulebook/')],
    ['Bylaws', home_url('/about/by-laws/')],
    ['Motion wording guide', 'https://docs.google.com/document/d/1NDDpfFhQ90fU0hde_u3CmwyVTz8okVcLM9fJMU75hgQ/edit?usp=sharing'],
];
$speeches = [
    ['PMC', '7:30', 'Prime Minister Constructive', 'The Prime Minister introduces the case and makes the first arguments for it.'],
    ['LOC', '8:30', 'Leader of Opposition Constructive', 'The Leader of the Opposition answers the case and makes the case against it.'],
    ['MG', '8:30', 'Member of Government', 'The Member of Government defends the opening case and adds new arguments.'],
    ['MO', '8:30', 'Member of Opposition', 'The Member of Opposition responds and adds new arguments. This begins two consecutive Opposition speeches.'],
    ['LOR', '4:30', 'Leader of Opposition Rebuttal', 'The Leader of the Opposition returns to sum up the case against the motion.'],
    ['PMR', '5:30', 'Prime Minister Rebuttal', 'The Prime Minister closes the round and explains why Government should win.'],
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
    <div class="cover">
        <div class="home-width headrow">
            <div>
                <h1>American Parliamentary <span>Debate Association</span></h1>
                <?php if ($season) : ?>
                    <div class="dateline">
                        <strong class="year"><?php echo esc_html(season_label($season)); ?> <span>season</span></strong>
                        <?php if ($nationals) : ?>
                            <span class="champ"><?php echo esc_html(preg_replace('/^APDA | College$/', '', $nationals['name'])); ?></span>
                            <strong><?php echo esc_html(event_dates($nationals)); ?></strong>
                            <?php add_to_calendar($nationals); ?>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
            <div class="info">
                <nav aria-label="Getting started">
                    <a href="<?php echo esc_url(home_url('/for-novices/')); ?>">How debate works</a>
                    <a href="https://results.apda.online/core/videos/">Watch a round</a>
                    <a href="<?php echo esc_url(home_url('/committees/expansion/')); ?>">Start a team</a>
                </nav>
                <section id="resources" tabindex="-1">
                    <h2 id="index-name">Resources</h2>
                    <nav aria-labelledby="index-name">
                        <?php foreach ($resources as [$name, $href]) : ?>
                            <a href="<?php echo esc_url($href); ?>"><?php echo esc_html($name); ?></a>
                        <?php endforeach; ?>
                    </nav>
                </section>
            </div>
        </div>
    </div>
    <div class="home-width digest">
        <?php require __DIR__ . '/agenda.php'; ?>
        <section class="recent" aria-labelledby="recent-results">
            <header>
                <h2 id="recent-results">Recent results</h2>
                <a href="https://results.apda.online/core/tournaments/">Past results</a>
            </header>
            <?php render_results($past); ?>
        </section>
    </div>
    <section class="home-width lesson">
        <div>
            <h2>New to APDA?</h2>
            <p>APDA is a student-run league of college debate teams.
                <a href="<?php echo esc_url(home_url('/about/contacts/')); ?>">Contact your school’s team</a> or
                <a href="<?php echo esc_url(home_url('/category/nm-guides/')); ?>">read the novice guides</a> before your first tournament.</p>
        </div>
        <div class="speeches">
            <h2>Speaking order &amp; maximum times</h2>
            <ol>
                <?php foreach ($speeches as [$abbr, $limit, $name, $description]) : ?>
                    <li class="<?php echo in_array($abbr, ['LOC', 'MO', 'LOR'], true) ? 'opp' : 'gov'; ?>">
                        <button type="button" title="<?php echo esc_attr($name); ?>" aria-label="<?php echo esc_attr("$name, $limit"); ?>"
                            aria-expanded="false" aria-controls="explain" data-description="<?php echo esc_attr($description); ?>">
                            <b><?php echo esc_html($abbr); ?></b><i aria-hidden="true"></i><?php echo esc_html($limit); ?>
                        </button>
                    </li>
                <?php endforeach; ?>
            </ol>
            <div class="bracing">
                <svg viewBox="0 0 220 14" width="100%" height="13" preserveAspectRatio="none" aria-hidden="true">
                    <path d="M2 1 Q2 7 10 7 L101 7 Q109 7 110 13 Q111 7 119 7 L210 7 Q218 7 218 1" fill="none" stroke="currentColor" stroke-width="1.3" vector-effect="non-scaling-stroke"/>
                </svg>
                Opposition block
            </div>
            <div id="explain" aria-live="polite" hidden></div>
        </div>
    </section>
</main>
<footer class="home-footer">
    <div class="home-width">
        <span>© <?php echo esc_html(wp_date('Y')); ?> American Parliamentary Debate Association</span>
        <nav aria-label="League directory">
            <a href="<?php echo esc_url(home_url('/about/contacts/')); ?>">Contact APDA</a>
            <a href="<?php echo esc_url(home_url('/about/meet-the-board/')); ?>">Executive Board</a>
            <a href="<?php echo esc_url(home_url('/apda-history/')); ?>">History</a>
        </nav>
    </div>
</footer>
<?php wp_footer(); ?>
</body>
</html>
