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
        preg_match('/^Invite: (https:\/\/\S+)$/m', $description, $invite);
        $events[] = [
            'name' => $name,
            'start' => $start,
            'end' => $end,
            'format' => $format[1] ?? '',
            'invite' => $invite[1] ?? '',
        ];
    }
    // Keep a tournament and its format together above any league meeting.
    usort($events, static fn($a, $b) => ($a['start'] <=> $b['start']) ?: (is_tournament($b) <=> is_tournament($a)));
    return $events;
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
    return $label . ($start->format('Ym') === $last->format('Ym') ? '–' . $last->format('j') : ' to ' . $last->format('M j'));
}

function upcoming_events(): array {
    $key = 'apda_home_calendar_v1';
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
    $today = (new DateTimeImmutable('now', new DateTimeZone('America/New_York')))->format('Ymd');
    return array_values(array_filter($events, fn($event) => $event['end'] > $today));
}

/** The public schedule also includes league business and non-APDA events. */
function is_tournament(array $event): bool {
    return !preg_match('/^(?:APDA Meeting|Elections)$|\\(Non-Sanctioned\\)/i', $event['name']);
}

function next_tournament(array $events): ?array {
    foreach ($events as $event) {
        if (is_tournament($event)) {
            return $event;
        }
    }
    return null;
}

/** Google Calendar uses the same exclusive end date as the all-day feed. */
function calendar_link(array $event): string {
    return 'https://calendar.google.com/calendar/render?' . http_build_query([
        'action' => 'TEMPLATE',
        'text' => 'APDA – ' . $event['name'],
        'dates' => $event['start'] . '/' . $event['end'],
        'details' => implode(' · ', array_filter([$event['format'], SCHEDULE])),
    ], '', '&', PHP_QUERY_RFC3986);
}
