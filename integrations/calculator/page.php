<?php
namespace APDA\Calculator;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/points.php';

$size = field_size($_GET['teams'] ?? $_GET['teamCount'] ?? '64');
$four = ($_GET['schools'] ?? '') === '4';
$scale = point_scale();
$awards = band_for($scale, $size ?? 0, $four);
$places = [
    'team' => ['Winner', 'Finalist', 'Semis', 'Quarters', 'Octos'],
    'speaker' => ['1st', '2nd', '3rd', '4th', '5th', '6th', '7th', '8th'],
];
$titles = ['team' => 'Team of the Year', 'speaker' => 'Speaker of the Year'];
?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php wp_head(); ?>
</head>
<body <?php body_class('apda-front apda-calculator'); ?>>
<?php wp_body_open(); ?>
<a class="home-skip" href="#team-count">Skip to team count</a>
<header id="masthead"><?php \ApdaBrandChrome::render_unified_header(); ?></header>
<main id="apda-calc" data-scale="<?php echo esc_attr(wp_json_encode($scale)); ?>">
    <div class="calc-heading">
        <h1>Point calculator</h1>
        <a href="https://results.apda.online/">Standings »</a>
    </div>
    <form method="get" action="<?php echo esc_url(url()); ?>">
        <div class="calc-fields">
            <div>
                <label for="team-count">Teams</label>
                <div class="calc-step">
                    <button type="button" data-step="-1" aria-label="One fewer team" hidden>−</button>
                    <input id="team-count" name="teams" type="text" inputmode="numeric" pattern="[0-9]{1,4}"
                        required autocomplete="off" value="<?php echo esc_attr((string) $size); ?>"
                        aria-describedby="count-error count-help">
                    <button type="button" data-step="1" aria-label="One more team" hidden>+</button>
                </div>
            </div>
            <div>
                <label for="school-count">Schools</label>
                <select id="school-count" name="schools">
                    <option value="5"<?php selected(!$four); ?>>5 or more</option>
                    <option value="4"<?php selected($four); ?>>4 schools</option>
                </select>
            </div>
            <button class="calc-submit" type="submit">Calculate</button>
        </div>
        <p id="count-error" role="alert"<?php if ($size) echo ' hidden'; ?>>Enter a whole number from 1 to 9,999.</p>
        <p id="count-help">Count teams that debated in more than half the preliminary rounds.</p>
    </form>
    <div class="calc-value" aria-live="polite" aria-atomic="true">
        <strong<?php if (!$size) echo ' hidden'; ?>>Tournament value <span id="point-value"><?php echo esc_html($awards['team'][0]); ?></span> points</strong>
        <span id="calc-next"<?php if (!$size) echo ' hidden'; ?>>
            <?php if ($size && $size < 8) : ?>Fewer than 8 teams earn no points.<?php elseif ($four) : ?>The four-school limit applies.<?php endif; ?>
        </span>
    </div>
    <div class="calc-tables"<?php if (!$awards['team'][0]) echo ' hidden'; ?>>
        <?php foreach ($places as $kind => $labels) : ?>
            <table data-points="<?php echo esc_attr($kind); ?>">
                <caption><?php echo esc_html($titles[$kind]); ?></caption>
                <thead><tr><th scope="col"><?php echo $kind === 'team' ? 'Finish' : 'Place'; ?></th><th scope="col">Points</th></tr></thead>
                <tbody>
                    <?php foreach ($labels as $i => $label) : ?>
                        <tr<?php if (!$awards[$kind][$i]) echo ' hidden'; ?>>
                            <th scope="row"><?php echo esc_html($label); ?></th>
                            <td><?php echo esc_html($awards[$kind][$i]); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endforeach; ?>
    </div>
    <section id="calc-brackets" aria-labelledby="bracket-heading" hidden>
        <h2 id="bracket-heading">Projected brackets</h2>
        <p>Estimated teams at each win–loss record after each round. Pairings and byes can change the counts.</p>
        <table aria-labelledby="bracket-heading">
            <thead><tr>
                <?php for ($round = 5; $round > 0; --$round) : ?>
                    <th scope="col">Round <?php echo $round; ?></th>
                <?php endfor; ?>
            </tr></thead>
            <tbody></tbody>
        </table>
    </section>
    <p class="calc-note">For eligible varsity tournaments only. For ties, non-breaking teams and other exceptions, see
        <a href="<?php echo esc_url(home_url('/about/by-laws/')); ?>">APDA bylaws §5.12</a>.</p>
</main>
<?php require dirname(__DIR__) . '/league-footer.php'; ?>
