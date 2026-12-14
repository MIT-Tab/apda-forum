<?php
namespace APDA\Homepage;

if (!defined('ABSPATH')) {
    exit;
}

// Keep a shared weekend together, even at the six-row cutoff. The date
// belongs to the whole row group and stays put when the list is filtered.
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
$previous_month = '';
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
    <table id="events" aria-labelledby="upcoming" <?php if (!$upcoming) echo 'hidden'; ?>>
        <colgroup><col class="dates"><col><col class="format"><col class="action"></colgroup>
        <?php foreach ($groups as $group) : ?>
            <?php
            $first = $group[0];
            $start = new \DateTimeImmutable($first['start']);
            $month = $start->format('Ym');
            $finished = $first['end'] <= $today;
            $visible = !$finished && $shown < 6;
            ?>
            <tbody data-month="<?php echo esc_attr($month); ?>" <?php if (!$visible) echo 'hidden'; ?>>
                <tr class="month" <?php if ($previous_month === $month) echo 'hidden'; ?>>
                    <th scope="col">
                        <span class="full"><?php echo esc_html($start->format('F Y')); ?></span>
                        <span class="short"><?php echo esc_html($start->format('M Y')); ?></span>
                    </th>
                    <th scope="col"><span>Event</span></th>
                    <th scope="col" class="format"><span>Format</span></th>
                    <th scope="col"><span class="screen-reader-text"><?php echo $finished ? 'Tab' : 'Add to Google Calendar'; ?></span></th>
                </tr>
                <?php foreach ($group as $i => $event) : ?>
                    <?php
                    $name = preg_replace('/ \(Non-Sanctioned\)$/i', '', $event['name']);
                    $non_sanctioned = $name !== $event['name'];
                    $format = str_replace('Semi-Open', 'Semi‑open', $event['format']);
                    if (!$format && !$non_sanctioned && !is_tournament($event)) {
                        $format = 'League business';
                    }
                    $online = str_contains($format, 'Online');
                    $format_html = str_replace('Online', '<strong>Online</strong>', esc_html($format));
                    $classes = $finished ? 'event past' : 'event future';
                    if (!$finished && is_tournament($event)) {
                        $classes .= ' league';
                    }
                    ?>
                    <tr class="<?php echo esc_attr($classes . ($online ? ' online' : '')); ?>">
                        <?php if (!$i) : ?>
                            <td class="date" rowspan="<?php echo count($group); ?>">
                                <time datetime="<?php echo esc_attr($start->format('Y-m-d')); ?>"><?php echo esc_html(str_replace(' ', ' ', event_dates($first))); ?></time>
                            </td>
                        <?php endif; ?>
                        <th scope="row">
                            <?php if ($event['tournament']) : ?>
                                <a href="<?php echo esc_url($event['tournament']); ?>"><?php echo esc_html($name); ?></a>
                            <?php elseif ($event['invite']) : ?>
                                <a href="<?php echo esc_url($event['invite']); ?>" aria-label="<?php echo esc_attr($name . ' invite'); ?>"><?php echo esc_html($name); ?></a>
                            <?php else : ?>
                                <?php echo esc_html($name); ?>
                            <?php endif; ?>
                            <?php if ($event['tournament'] && $event['invite']) : ?>
                                <small><a href="<?php echo esc_url($event['invite']); ?>" aria-label="<?php echo esc_attr($name . ' invite'); ?>">Invite</a></small>
                            <?php endif; ?>
                            <?php if ($format || $non_sanctioned) : ?>
                                <small class="short"><?php echo $format_html; ?><?php if ($non_sanctioned) echo $format ? ' · Non‑sanctioned' : 'Non‑sanctioned'; ?></small>
                            <?php endif; ?>
                            <?php if ($non_sanctioned) : ?><small class="full">Non‑sanctioned</small><?php endif; ?>
                        </th>
                        <td class="format"><?php echo $format_html ?: '—'; ?></td>
                        <td class="action">
                            <?php if ($finished) : ?>
                                <a href="<?php echo esc_url($event['tournament']); ?>" aria-label="<?php echo esc_attr($name . ' results'); ?>">Tab</a>
                            <?php else : ?>
                                <?php add_to_calendar($event); ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
            <?php
            $previous_month = $month;
            if ($visible) {
                $shown += count($group);
            }
            ?>
        <?php endforeach; ?>
    </table>
    <p class="no-events" <?php if ($upcoming) echo 'hidden'; ?>>No matching events. Check the <a href="<?php echo esc_url(SCHEDULE); ?>">full schedule</a>.</p>
    <div class="tail">
        <button class="more" type="button" aria-controls="events" aria-expanded="false" hidden>More dates</button>
        <noscript><a href="<?php echo esc_url(SCHEDULE); ?>">Full schedule</a></noscript>
        <a href="<?php echo esc_url(SCHEDULE . 'apda.ics'); ?>">Download calendar</a>
    </div>
</section>
