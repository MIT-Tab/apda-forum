<?php
use function APDA\Homepage\{calendar_events, calendar_link, event_dates, front_template, next_tournament, upcoming_events};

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
forum_assert(event_dates($entries[0]) === 'Dec 27 to Jan 4', 'Exclusive end date across years');
forum_assert(event_dates($entries[1]) === 'Jan 8', 'Single day');
forum_assert(event_dates(['start' => '20270108', 'end' => '20270110']) === 'Jan 8–9', 'Weekend dates');

parse_str(parse_url(calendar_link($entries[0]), PHP_URL_QUERY), $params);
forum_assert($params['dates'] === '20261227/20270105', 'Keep the all-day event end exclusive');
forum_assert($params['text'] === 'APDA – Winter Invitational', 'Include the tournament name in the calendar entry');

$shared_weekend = calendar_events("BEGIN:VEVENT\nSUMMARY:APDA Meeting\nDTSTART;VALUE=DATE:20270108\nDTEND;VALUE=DATE:20270110\nEND:VEVENT\n"
    . "BEGIN:VEVENT\nSUMMARY:Rutgers\nDTSTART;VALUE=DATE:20270108\nDTEND;VALUE=DATE:20270110\nEND:VEVENT");
forum_assert(array_column($shared_weekend, 'name') === ['Rutgers', 'APDA Meeting'], 'Put the tournament first on a shared weekend');

$other_events = [['name' => 'APDA Meeting'], ['name' => 'Elections'], ['name' => 'Example (Non-Sanctioned)']];
forum_assert(next_tournament($other_events) === null, 'Do not feature league business as a tournament');
forum_assert(next_tournament(array_merge($other_events, $entries)) === $entries[0], 'Feature the next sanctioned tournament');

$deck = json_decode(file_get_contents(dirname(__DIR__) . '/integrations/homepage/flows.json'), true, 512, JSON_THROW_ON_ERROR);
forum_assert(count($deck['cases']) === 100, 'Keep 100 standard cases separate from holiday editions');
forum_assert($deck['specials']['12-25'][0] === 'christmas', 'Include the Christmas edition');
$all_cases = array_merge($deck['cases'], array_column($deck['specials'], 1));
$questions = [];
$arguments = [];
foreach ($all_cases as $case) {
    forum_assert(count($case) === 3 && trim($case[0]) !== '', 'Each flow needs a motion and two sides');
    $key = strtolower(preg_replace('/[^a-z0-9]/i', '', $case[0]));
    forum_assert(!isset($questions[$key]), 'Repeated question: ' . $case[0]);
    $questions[$key] = true;
    foreach ([$case[1], $case[2]] as $side) {
        forum_assert(count($side) === 2, 'Each side needs two arguments: ' . $case[0]);
        foreach ($side as $point) {
            forum_assert(count($point) === 2 && count(array_filter($point, 'trim')) === 2, 'Split each argument over two lines');
            $key = strtolower(preg_replace('/[^a-z0-9]/i', '', implode(' ', $point)));
            forum_assert(!isset($arguments[$key]), 'Repeated argument: ' . implode(' ', $point));
            $arguments[$key] = true;
        }
    }
}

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
// Simulate the deployment guard's early version stamp before WordPress prints either URL.
$original_version = $GLOBALS['asgarosforum']->version;
$stamp = static function () {
    $GLOBALS['asgarosforum']->version .= '-testrelease';
};
add_action('wp_enqueue_scripts', $stamp, 1);
// A meeting and a tournament often share a weekend. Both belong under
// one date, with no second listing above the resources.
$weekend = ['start' => $today, 'end' => $tomorrow, 'format' => '', 'invite' => ''];
set_transient('apda_home_calendar_v1', [
    ['name' => 'Sample Invitational'] + $weekend,
    ['name' => 'APDA Meeting'] + $weekend,
], 60);
add_filter('pre_http_request', $offline);
$homepage = (static function () {
    ob_start();
    require dirname(__DIR__) . '/integrations/homepage/front.php';
    return ob_get_clean();
})();
remove_filter('pre_http_request', $offline);
remove_action('wp_enqueue_scripts', $stamp, 1);
$GLOBALS['asgarosforum']->version = $original_version;
delete_transient('apda_home_calendar_v1');
foreach (['css', 'js'] as $ext) {
    forum_assert(str_contains($homepage, 'apda-home.' . $ext . '?ver=' . $original_version . '-testrelease'), 'Homepage assets use the deployed version');
}
forum_assert(!str_contains($homepage, 'From the Forum') && !str_contains($homepage, 'asgarosforum-widget') && !str_contains($homepage, 'All topics'), 'Keep forum activity off the homepage');
forum_assert(str_contains($homepage, 'Upcoming Events') && str_contains($homepage, 'Past results'), 'Keep events and results on the homepage');
forum_assert(substr_count($homepage, 'class="point"') === 4 && substr_count($homepage, 'class="argument"') === 8, 'Render all four arguments without JavaScript');
forum_assert(substr_count($homepage, 'class="event"') === 2 && substr_count($homepage, '<time datetime=') === 1, 'Group events on the same dates');
forum_assert(substr_count($homepage, '<strong>Sample Invitational</strong>') === 1 && str_contains($homepage, '>Save date</a>'), 'Show a tournament once with a calendar action');
forum_assert(!str_contains($homepage, 'class="next-date"') && !str_contains($homepage, 'You and a partner debate'), 'Keep the introduction compact');

$GLOBALS['wp_query']->is_preview = true;
forum_assert(front_template('default.php') === 'default.php', 'Leave editor previews untouched');
$GLOBALS['wp_query'] = new WP_Query(['page_id' => get_option('asgarosforum_options')['location']]);
forum_assert(front_template('default.php') === 'default.php', 'Do not replace the forum');
$GLOBALS['wp_query'] = $previous_query;
echo "APDA homepage routing, calendar, and fallback verified\n";
