<?php
namespace APDA\Homepage;

if (!defined('ABSPATH')) {
    exit;
}

// Keep a shared weekend together, even at the six-row cutoff.
$groups = [];
foreach (array_merge($upcoming, $past) as $event) {
    $groups[$event['start'] . $event['end']][] = $event;
}
$filters = [
    'all' => 'All events',
    'league' => 'APDA tournaments',
    'online' => 'Online only',
    'past' => 'Past tournaments',
];
$shown = 0;
?>
<section id="agenda" aria-labelledby="upcoming">
    <header>
        <h2 id="upcoming" aria-live="polite">Upcoming events</h2>
        <details class="filters" hidden>
            <summary>Filter</summary>
            <div>
                <?php foreach ($filters as $filter => $label) : ?>
                    <button type="button" data-filter="<?php echo esc_attr($filter); ?>" aria-pressed="<?php echo $filter === 'all' ? 'true' : 'false'; ?>"><?php echo esc_html($label); ?></button>
                <?php endforeach; ?>
            </div>
        </details>
    </header>
    <div id="events">
        <?php foreach ($groups as $group) : ?>
            <?php
            $first = $group[0];
            $start = new \DateTimeImmutable($first['start']);
            $finished = $first['end'] <= $today;
            $visible = !$finished && $shown < 6;
            if ($visible) {
                $shown += count($group);
            }
            ?>
            <ul data-date="<?php echo esc_attr($start->format('Y-m-d')); ?>" <?php if (!$visible) echo 'hidden'; ?>>
                <?php foreach ($group as $event) : ?>
                    <?php
                    $name = preg_replace('/ \(Non-Sanctioned\)$/i', '', $event['name']);
                    $format = str_replace(['Semi-Open', ', Open'], ['semi‑open', ', open'], $event['format']);
                    if ($name !== $event['name']) {
                        $format .= ($format ? ' · ' : '') . 'Non‑sanctioned';
                    } elseif (!$format && !is_tournament($event)) {
                        $format = 'League business';
                    }
                    $classes = $finished ? 'event past' : 'event future';
                    if (!$finished && is_tournament($event)) {
                        $classes .= ' league';
                    }
                    if (stripos($format, 'online') !== false) {
                        $classes .= ' online';
                    }
                    ?>
                    <li class="<?php echo esc_attr($classes); ?>">
                        <details>
                            <summary>
                                <span class="event-title"><?php echo esc_html($name); ?></span>
                                <span class="when">
                                    <time datetime="<?php echo esc_attr($start->format('Y-m-d')); ?>"><?php echo esc_html(event_dates($event, true)); ?></time><?php
                                    if ($format) : ?><span class="event-info"><?php echo esc_html($format); ?></span><?php endif; ?>
                                </span>
                            </summary>
                            <div class="choices">
                                <?php if ($event['tournament']) : ?>
                                    <a href="<?php echo esc_url($event['tournament']); ?>" aria-label="<?php echo esc_attr('Full results for ' . $name); ?>">Full results</a>
                                <?php endif; ?>
                                <?php if ($event['invite']) : ?>
                                    <a href="<?php echo esc_url($event['invite']); ?>" aria-label="<?php echo esc_attr('Invitation for ' . $name); ?>">Invitation</a>
                                <?php endif; ?>
                                <?php if (!$finished) : ?>
                                    <a href="<?php echo esc_url(calendar_link($event)); ?>" target="_blank" rel="noopener noreferrer"
                                        aria-label="<?php echo esc_attr('Add to calendar for ' . $name); ?>">Add to calendar</a>
                                <?php endif; ?>
                            </div>
                        </details>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endforeach; ?>
    </div>
    <p class="no-events" <?php if ($upcoming) echo 'hidden'; ?>>No matching events. Check the <a href="<?php echo esc_url(SCHEDULE); ?>">full schedule</a>.</p>
    <div class="tail">
        <button class="more" type="button" aria-controls="events" aria-expanded="false" hidden>More dates</button>
        <noscript><a href="<?php echo esc_url(SCHEDULE); ?>">Full schedule</a></noscript>
        <a href="<?php echo esc_url(SCHEDULE . 'apda.ics'); ?>">Download calendar</a>
    </div>
</section>
