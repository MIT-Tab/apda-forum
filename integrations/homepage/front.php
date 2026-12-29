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
$guide = home_url('/for-novices/');
$clippings = home_url('/apda-history/newspaper-clippings/');
$photos = $GLOBALS['asgarosforum']->plugin_url . 'skin/apda-web/home/';
$stories = [
    ['mount-holyoke', 796, 573, 1985, 'Silver goblets at Mount Holyoke', 'The Spectrum',
        'Sacred Heart debaters with the gavel and two silver goblets.', $clippings . '?clip=shu8512'],
    ['umbc', 618, 480, 1997, 'Princeton at UMBC', 'The Retriever Weekly',
        'A Princeton debater speaking at the lectern.', $clippings . '?clip=umbc-19684'],
    ['nationals', 900, 702, 2026, 'Trophies at Johns Hopkins', 'National Championships',
        'Two debaters holding an armful of trophies.', 'https://results.apda.online/core/tournaments/1228'],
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
    <div class="home-width">
        <h1>Welcome to the American Parliamentary Debate Association’s website!</h1>
        <div class="three-posts">
            <?php foreach ($stories as [$image, $width, $height, $year, $title, $source, $alt, $url]) : ?>
                <a class="story-link" href="<?php echo esc_url($url); ?>">
                    <img class="photo <?php echo esc_attr($image); ?>" src="<?php echo esc_url($photos . $image . '.webp'); ?>"
                        srcset="<?php echo esc_url($photos . $image . '-360.webp'); ?> 360w, <?php echo esc_url($photos . $image . '.webp'); ?> <?php echo $width; ?>w"
                        sizes="(max-width: 1239px) 30vw, 365px" width="<?php echo $width; ?>" height="<?php echo $height; ?>" alt="<?php echo esc_attr($alt); ?>">
                    <span class="caption">
                        <strong><?php echo $year; ?></strong>
                        <span class="story-name"><?php echo esc_html($title); ?></span>
                        <span class="credit"><?php echo esc_html($source); ?></span>
                    </span>
                </a>
            <?php endforeach; ?>
        </div>
        <div class="legend">
            <p><span class="long">In </span><a href="<?php echo esc_url(home_url('/history/')); ?>"><span class="short">Founded in </span>1981</a><span class="long">, four students from Amherst and Princeton founded APDA.</span></p>
            <a class="clippings" href="<?php echo esc_url($clippings); ?>">Newspaper clippings</a>
        </div>
        <div class="magazine">
            <section class="recent" aria-label="Recent results">
                <?php render_results($past); ?>
            </section>
            <aside class="league-sidebar" aria-label="Tournament information">
                <?php require __DIR__ . '/agenda.php'; ?>
                <section id="resources" tabindex="-1" aria-labelledby="resources-title">
                    <h2 id="resources-title">Resources</h2>
                    <nav aria-labelledby="resources-title">
                        <?php foreach ($resources as [$name, $href]) : ?>
                            <a href="<?php echo esc_url($href); ?>"><?php echo esc_html($name); ?></a>
                        <?php endforeach; ?>
                    </nav>
                </section>
                <?php if ($nationals) : ?>
                    <section class="season">
                        <h2><?php echo esc_html(season_label($season)); ?> season</h2>
                        <p><a href="<?php echo esc_url(calendar_link($nationals)); ?>" title="Add Nationals to Google Calendar"><?php echo esc_html(preg_replace('/^APDA | College$/', '', $nationals['name'])); ?></a>, <?php echo esc_html(event_dates($nationals, true)); ?>.</p>
                    </section>
                <?php endif; ?>
            </aside>
            <section class="introduction" aria-label="Getting started">
                <article>
                    <div>
                        <h2><a href="<?php echo esc_url($guide); ?>">How debate works</a></h2>
                        <p>Two students make a case. Two others argue against it.
                            <a href="https://results.apda.online/core/videos/">Watch a round</a> or
                            <a href="<?php echo esc_url(home_url('/category/nm-guides/')); ?>">read the novice guides</a>.</p>
                        <p><a href="<?php echo esc_url($guide . '#speaking-times'); ?>">Speaking order and time limits</a></p>
                    </div>
                    <img class="photo" src="<?php echo esc_url($photos . 'team.webp'); ?>" loading="lazy" width="1040" height="640" alt="Debaters posing with their awards in a lecture hall.">
                </article>
                <article>
                    <div>
                        <h2><a href="<?php echo esc_url(home_url('/about/contacts/')); ?>">Find your team</a></h2>
                        <p>APDA is run by college students. Get in touch with
                            <a href="<?php echo esc_url(home_url('/about/contacts/')); ?>">your school’s team</a> or
                            <a href="<?php echo esc_url(home_url('/committees/expansion/')); ?>">start a team</a> of your own.</p>
                    </div>
                    <img class="photo" src="<?php echo esc_url($photos . 'friends.webp'); ?>" loading="lazy" width="1040" height="619" alt="Five friends together after a tournament.">
                </article>
            </section>
        </div>
    </div>
</main>
<footer class="home-footer">
    <div class="home-width">
        <span>© <?php echo esc_html(wp_date('Y')); ?> American Parliamentary Debate Association</span>
        <nav aria-label="League directory">
            <a href="<?php echo esc_url(home_url('/about/contacts/')); ?>">Contact APDA</a>
            <a href="<?php echo esc_url(home_url('/about/meet-the-board/')); ?>">Executive Board</a>
            <a href="<?php echo esc_url(home_url('/history/')); ?>">History</a>
        </nav>
    </div>
</footer>
<?php wp_footer(); ?>
</body>
</html>
