<?php
use function APDA\Homepage\{calendar_events, event_dates, front_template, upcoming_events};

require_once dirname(__DIR__) . '/integrations/homepage/schedule.php';
require_once dirname(__DIR__) . '/scripts/deploy/apda-brand.php';

$feed = <<<'ICS'
BEGIN:VCALENDAR
BEGIN:VEVENT
SUMMARY:Meeting
DTSTART;VALUE=DATE:20270108
DTEND;VALUE=DATE:20270109
END:VEVENT
BEGIN:VEVENT
SUMMARY:Winter Invit
 ational
DTSTART;VALUE=DATE:20261227
DTEND;VALUE=DATE:20270105
DESCRIPTION:Format: BP\, Online\nInvite: https://example.org/invite
END:VEVENT
BEGIN:VEVENT
SUMMARY:Invalid
DTSTART;VALUE=DATE:20260230
DTEND;VALUE=DATE:20260302
END:VEVENT
END:VCALENDAR
ICS;
$entries = calendar_events(str_replace("\n", "\r\n", $feed));
forum_assert(count($entries) === 2, 'Skip malformed events');
forum_assert($entries[0]['name'] === 'Winter Invitational', 'Unfold and sort by start date');
forum_assert($entries[0]['format'] === 'BP, Online' && $entries[0]['invite'] === 'https://example.org/invite', 'Extract format and invitation');
forum_assert(event_dates($entries[0]) === 'Dec 27 – Jan 4', 'Exclusive end date across years');
forum_assert(event_dates($entries[1]) === 'Jan 8', 'Single day');
forum_assert(event_dates(['start' => '20270108', 'end' => '20270110']) === 'Jan 8–9', 'Weekend dates');

$now = new DateTimeImmutable('now', new DateTimeZone('America/New_York'));
$yesterday = $now->modify('-1 day')->format('Ymd');
$today = $now->format('Ymd');
$tomorrow = $now->modify('+1 day')->format('Ymd');
$remote = static function ($response, $request, $url) use ($yesterday, $today, $tomorrow) {
    forum_assert($url === APDA\Homepage\SCHEDULE . 'apda.ics', 'Fetch the current season');
    $body = "BEGIN:VCALENDAR\n";
    foreach ([$today, $tomorrow] as $end) {
        $body .= "BEGIN:VEVENT\nSUMMARY:Test\nDTSTART;VALUE=DATE:$yesterday\nDTEND;VALUE=DATE:$end\nEND:VEVENT\n";
    }
    return ['response' => ['code' => 200], 'body' => $body . 'END:VCALENDAR'];
};
add_filter('pre_http_request', $remote, 10, 3);
$upcoming = upcoming_events();
forum_assert(count($upcoming) === 1 && $upcoming[0]['end'] === $tomorrow, 'Keep ongoing events, remove finished ones');
remove_filter('pre_http_request', $remote);
$offline = static fn() => new WP_Error('offline');
add_filter('pre_http_request', $offline);
delete_transient('apda_home_calendar_v1');
forum_assert(upcoming_events() === $upcoming, 'A feed outage retains the last successful schedule');
delete_transient('apda_home_calendar_v1_backup');
delete_transient('apda_home_calendar_v1');
forum_assert(upcoming_events() === [], 'Cold outage falls back to a schedule link');
remove_filter('pre_http_request', $offline);

$previous_query = $GLOBALS['wp_query'];
$front_id = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Test homepage']);
update_option('show_on_front', 'page');
update_option('page_on_front', $front_id);
$GLOBALS['wp_query'] = new WP_Query(['page_id' => $front_id]);
forum_assert(front_template('default.php') === dirname(__DIR__) . '/integrations/homepage/front.php', 'APDA front page uses new template');
forum_assert(wp_style_is('apda-home', 'enqueued') && wp_script_is('apda-home', 'enqueued'), 'Homepage assets registered');
$GLOBALS['wp_query']->is_preview = true;
forum_assert(front_template('default.php') === 'default.php', 'Leave editor previews untouched');
$GLOBALS['wp_query'] = new WP_Query(['page_id' => get_option('asgarosforum_options')['location']]);
forum_assert(front_template('default.php') === 'default.php', 'Do not replace the forum');
$GLOBALS['wp_query'] = $previous_query;
echo "APDA homepage routing, calendar, and fallback verified\n";
