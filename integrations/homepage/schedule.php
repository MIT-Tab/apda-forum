<?php
namespace APDA\Homepage;

use DateTimeImmutable;
use DateTimeZone;

if (!defined('ABSPATH')) {
    exit;
}

const SCHEDULE = 'https://results.apda.online/core/schedules/';

/** Parse the all-day VEVENTs published by APDA Results. DTEND is exclusive. */
function calendar_events(string $calendar): array {
    $events = [];
    $calendar = preg_replace("/\r?\n[ \t]/", '', $calendar);
    foreach (explode('BEGIN:VEVENT', $calendar) as $chunk) {
        if (!str_contains($chunk, 'END:VEVENT')) {
            continue;
        }
        $fields = [];
        foreach (explode("\n", strstr($chunk, 'END:VEVENT', true)) as $line) {
            $parts = explode(':', trim($line), 2);
            if (count($parts) === 2) {
                $fields[$parts[0]] = strtr($parts[1], ['\\n' => "\n", '\\,' => ',', '\\;' => ';', '\\\\' => '\\']);
            }
        }
        $start = $fields['DTSTART;VALUE=DATE'] ?? '';
        $end = $fields['DTEND;VALUE=DATE'] ?? '';
        $name = trim($fields['SUMMARY'] ?? '');
        if (!$name || !valid_date($start) || !valid_date($end) || $end <= $start) {
            continue;
        }

        $description = $fields['DESCRIPTION'] ?? '';
        preg_match('/^Format: (.+)$/m', $description, $format);
        preg_match('/^Invite: (\S+)$/m', $description, $invite);
        // Black Rod puts the tournament page in URL, or the invite if no
        // tournament is linked yet. Its generic calendar fallback isn't an invite.
        $url = event_url($fields['URL'] ?? '');
        $result = str_starts_with($url, 'https://results.apda.online/core/tournaments/') ? $url : '';
        $invitation = event_url($invite[1] ?? '');
        if (!$result && !str_starts_with($url, SCHEDULE)) {
            $invitation = $invitation ?: $url;
        }
        $events[] = [
            'name' => $name,
            'start' => $start,
            'end' => $end,
            'format' => $format[1] ?? '',
            'tournament' => $result,
            'invite' => $invitation,
        ];
    }
    // Keep a tournament and its format together above any league meeting.
    usort($events, static fn($a, $b) => ($a['start'] <=> $b['start']) ?: (is_tournament($b) <=> is_tournament($a)));
    return $events;
}

function event_url(string $value): string {
    if (!preg_match('~^https?://[^\s]+$~iD', $value) || !wp_parse_url($value, PHP_URL_HOST)) {
        return '';
    }
    return esc_url_raw($value, ['http', 'https']);
}

function valid_date(string $date): bool {
    return preg_match('/^\d{8}$/D', $date) && DateTimeImmutable::createFromFormat('!Ymd', $date)->format('Ymd') === $date;
}

function event_dates(array $event): string {
    $start = new DateTimeImmutable($event['start']);
    $last = (new DateTimeImmutable($event['end']))->modify('-1 day');
    $label = $start->format('M j');
    if ($start == $last) {
        return $label;
    }
    return $label . ($start->format('Ym') === $last->format('Ym') ? '–' . $last->format('j') : ' – ' . $last->format('M j'));
}

function season_events(): array {
    $key = 'apda_home_calendar_v2';
    $events = get_transient($key);
    if (false === $events) {
        $response = wp_remote_get(SCHEDULE . 'apda.ics', ['timeout' => 2, 'limit_response_size' => 512000]);
        $events = wp_remote_retrieve_response_code($response) === 200
            ? calendar_events(wp_remote_retrieve_body($response)) : [];
        if ($events) {
            set_transient($key . '_backup', $events, DAY_IN_SECONDS);
            set_transient($key, $events, 30 * MINUTE_IN_SECONDS);
        } else {
            $events = get_transient($key . '_backup') ?: [];
            set_transient($key, $events, 5 * MINUTE_IN_SECONDS);
        }
    }
    return $events;
}

/** Use the league's day boundary even if the WordPress host uses UTC. */
function league_today(): string {
    return (new DateTimeImmutable('now', new DateTimeZone('America/New_York')))->format('Ymd');
}

function upcoming_events(array $season, string $today): array {
    return array_values(array_filter($season, fn($event) => $event['end'] > $today));
}

/** The public schedule also includes league business and non-APDA events. */
function is_tournament(array $event): bool {
    return !preg_match('/^(?:APDA Meeting|Elections)$|\\(Non-Sanctioned\\)/i', $event['name']);
}

/** Google Calendar uses the same exclusive end date as the all-day feed. */
function calendar_link(array $event): string {
    return 'https://calendar.google.com/calendar/render?' . http_build_query([
        'action' => 'TEMPLATE',
        'text' => 'APDA – ' . $event['name'],
        'dates' => $event['start'] . '/' . $event['end'],
        'details' => implode(' · ', array_filter([$event['format'], $event['tournament'] ?: ($event['invite'] ?: SCHEDULE)])),
    ], '', '&', PHP_QUERY_RFC3986);
}

function season_label(array $season): string {
    $start = new DateTimeImmutable($season[0]['start']);
    $year = (int) $start->format('Y') - ($start->format('n') < 7 ? 1 : 0);
    return $year . '–' . substr((string) ($year + 1), -2);
}

function add_to_calendar(array $event): void {
    $label = 'Add ' . $event['name'] . ' to Google Calendar';
    ?>
    <a class="calendar" href="<?php echo esc_url(calendar_link($event)); ?>" target="_blank" rel="noopener noreferrer"
        title="<?php echo esc_attr($label); ?>" aria-label="<?php echo esc_attr($label); ?>">
        <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"
             fill="none" stroke-linejoin="round" stroke-linecap="round">
            <path d="M7 3v4m10-4v4M3 9h18M3 5h18v16H3zM12 12v6m-3-3h6"/>
        </svg>
    </a>
    <?php
}
