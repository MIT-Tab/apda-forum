<?php
use function APDA\Homepage\{calendar_events, calendar_link, event_dates, front_template, is_tournament, upcoming_events};

require_once dirname(__DIR__) . '/integrations/homepage/schedule.php';
require_once dirname(__DIR__) . '/scripts/deploy/apda-brand.php';

$was_forum = $GLOBALS['asgarosforum']->executePlugin;
$GLOBALS['asgarosforum']->executePlugin = true;
forum_assert(apply_filters('bloghash_sidebar_position', 'right') === 'no-sidebar', 'Remove BlogHash widgets on the forum');
$GLOBALS['asgarosforum']->executePlugin = false;
forum_assert(apply_filters('bloghash_sidebar_position', 'right') === 'right', 'Keep other pages’ sidebar settings');
$GLOBALS['asgarosforum']->executePlugin = $was_forum;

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
URL:https://results.apda.online/core/tournaments/123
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
forum_assert(event_dates($entries[0]) === 'Dec 27 – Jan 4', 'Exclusive end date across years');
forum_assert(event_dates($entries[1]) === 'Jan 8', 'Single day');
forum_assert(event_dates(['start' => '20270108', 'end' => '20270110']) === 'Jan 8–9', 'Weekend dates');

forum_assert($entries[0]['tournament'] === 'https://results.apda.online/core/tournaments/123', 'Retain both links on a matched event');
foreach (['https://example.org/only-invite', 'https://results.apda.online/core/schedules/?season=2026', 'javascript:alert(1)'] as $url) {
    $only = calendar_events("BEGIN:VEVENT\nSUMMARY:Example\nDTSTART;VALUE=DATE:20270108\nDTEND;VALUE=DATE:20270109\nURL:$url\nEND:VEVENT")[0];
    forum_assert($only['tournament'] === '' && $only['invite'] === ($url === 'https://example.org/only-invite' ? $url : ''), 'Link invite-only events and ignore generic or invalid URLs');
}
parse_str(parse_url(calendar_link($entries[0]), PHP_URL_QUERY), $params);
forum_assert($params['dates'] === '20261227/20270105', 'Keep the all-day event end exclusive');
forum_assert($params['text'] === 'APDA – Winter Invitational', 'Include the tournament name in the calendar entry');

$shared_weekend = calendar_events("BEGIN:VEVENT\nSUMMARY:APDA Meeting\nDTSTART;VALUE=DATE:20270108\nDTEND;VALUE=DATE:20270110\nEND:VEVENT\n"
    . "BEGIN:VEVENT\nSUMMARY:Rutgers\nDTSTART;VALUE=DATE:20270108\nDTEND;VALUE=DATE:20270110\nEND:VEVENT");
forum_assert(array_column($shared_weekend, 'name') === ['Rutgers', 'APDA Meeting'], 'Put the tournament first on a shared weekend');

$other_events = [['name' => 'APDA Meeting'], ['name' => 'Elections'], ['name' => 'Example (Non-Sanctioned)']];
forum_assert(!array_filter($other_events, 'APDA\\Homepage\\is_tournament'), 'Omit league business and non-sanctioned events from tournament actions');
forum_assert(is_tournament($entries[0]), 'Include sanctioned tournaments in calendar actions');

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
$upcoming = upcoming_events(APDA\Homepage\season_events(), $today);
forum_assert(count($upcoming) === 1 && $upcoming[0]['end'] === $tomorrow, 'Keep ongoing events, remove finished ones');
remove_filter('pre_http_request', $remote);
$offline = static fn() => new WP_Error('offline');
add_filter('pre_http_request', $offline);
delete_transient('apda_home_calendar_v2');
forum_assert(upcoming_events(APDA\Homepage\season_events(), $today) === $upcoming, 'A feed outage retains the last successful schedule');
delete_transient('apda_home_calendar_v2_backup');
delete_transient('apda_home_calendar_v2');
forum_assert(upcoming_events(APDA\Homepage\season_events(), $today) === [], 'Cold outage falls back to a schedule link');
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
// A meeting and a tournament can share dates. Both rows must stand on their own.
$weekend = ['start' => $today, 'end' => $tomorrow, 'format' => '', 'invite' => '', 'tournament' => ''];
set_transient('apda_home_calendar_v2', [
    ['name' => 'Sample Invitational', 'invite' => 'https://example.org/invite'] + $weekend,
    ['name' => 'APDA Meeting'] + $weekend,
    ['name' => 'Example Open', 'tournament' => $entries[0]['tournament'], 'invite' => 'https://example.org/open'] + $weekend,
    ['name' => 'Results only', 'tournament' => 'https://results.apda.online/core/tournaments/124'] + $weekend,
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
delete_transient('apda_home_calendar_v2');
foreach (['css', 'js'] as $ext) {
    forum_assert(str_contains($homepage, 'apda-home.' . $ext . '?ver=' . $original_version . '-testrelease'), 'Homepage assets use the deployed version');
}
forum_assert(str_contains($homepage, 'wordpress.css?ver=' . $original_version . '-testrelease'), 'Load the shared theme with the homepage release');
forum_assert(str_contains($homepage, 'Welcome to the American Parliamentary Debate Association’s website!'), 'Use the APDAWeb welcome');
forum_assert(str_contains($homepage, '?clip=shu8512') && str_contains($homepage, '?clip=umbc-19684') && str_contains($homepage, '/tournaments/1228'), 'Link all three photos to the original records');
forum_assert(substr_count($homepage, 'class="story-link"') === 3 && substr_count($homepage, 'srcset=') >= 3, 'Serve smaller versions of the three photos on phones');
forum_assert(str_contains($homepage, 'read the novice guides') && str_contains($homepage, '/for-novices/#speaking-times'), 'Keep the guide and the timing reference one click away');
forum_assert(!str_contains($homepage, 'id="speaking-times"') && !str_contains($homepage, 'apda-speeches.'), 'Leave the chart and its assets off the homepage');
forum_assert(!str_contains($homepage, 'From the Forum') && !str_contains($homepage, 'asgarosforum-widget') && !str_contains($homepage, 'All topics'), 'Keep forum activity off the homepage');
forum_assert(str_contains($homepage, 'Upcoming events') && str_contains($homepage, 'Recent results'), 'Keep events and results on the homepage');
forum_assert(!str_contains($homepage, 'flow-data') && str_contains($homepage, 'Find your team'), 'Keep the introduction without loading a case deck');
forum_assert(substr_count($homepage, 'ul data-date=') === 1 && substr_count($homepage, '<time datetime=') === 4 && str_contains($homepage, 'APDA Meeting'), 'Keep one shared weekend with a date on each event');
forum_assert(str_contains($homepage, 'href="https://example.org/invite" aria-label="Invitation for Sample Invitational"'), 'Link invitations to their events');
forum_assert(str_contains($homepage, 'href="https://results.apda.online/core/tournaments/123" aria-label="Full results for Example Open"') && str_contains($homepage, 'href="https://example.org/open" aria-label="Invitation for Example Open"'), 'Render tournament and invite as distinct links');
forum_assert(str_contains($homepage, 'href="https://results.apda.online/core/tournaments/124" aria-label="Full results for Results only"'), 'Keep results without an invite');
forum_assert(str_contains($homepage, 'href="' . esc_url(APDA\Calculator\url()) . '">Point calculator</a>') && !str_contains($homepage, 'apda-calc.js'), 'Link from Resources without loading the calculator on the homepage');
forum_assert(str_contains($homepage, 'Motion wording guide') && !str_contains($homepage, '>Judging guide</a>'), 'Offer the current motion guide');
forum_assert(str_contains($homepage, 'Download calendar') && str_contains($homepage, APDA\Homepage\SCHEDULE . 'apda.ics'), 'Make the full calendar available without JavaScript');
forum_assert(substr_count($homepage, 'https://calendar.google.com/calendar/render?') === 4 && str_contains($homepage, "dates=$today%2F$tomorrow"), 'Allow saving individual events including league meetings');
forum_assert(str_contains($homepage, 'apda-rr-iframe'), 'Preserve the results fallback when its feed is unavailable');
forum_assert(!str_contains($homepage, 'class="next-date"') && !str_contains($homepage, 'You and a partner debate'), 'Keep the introduction compact');

$widget = require __DIR__ . '/homepage-fixture.php';
$pending = preg_replace('~<ul.*?</ul>~s', '<div class="apda-rr-speaker">No speaker results yet.</div>', $widget);
$pending_cards = APDA\Homepage\result_cards($pending);
forum_assert(count($pending_cards) === 1 && reset($pending_cards)['speakers'] === [], 'Show finals without listing a placeholder as a speaker');
$second = str_replace(['1267','Columbia'], ['1268','Second host'], $widget);
$cards = APDA\Homepage\result_cards($widget . $second);
forum_assert(count($cards) === 2 && end($cards)['name'] === 'Second host', 'Keep all tournaments reported on the same weekend');
$first_card = reset($cards);
forum_assert($first_card['speakers'][1]['name'] === 'André Rivera' && $first_card['speakers'][1]['place'] === '2T', 'Preserve accents and tied speaker ranks');
forum_assert(!APDA\Homepage\result_cards(str_replace('apda-rr-award', 'other', $widget)), 'Fall back to the embed if the standings markup changes');
forum_assert(!APDA\Homepage\result_cards(str_replace('https://results.apda.online/core/teams/101', 'javascript:void(0)', $widget)), 'Reject unsafe team links');
set_transient('apda_recent_results_embed_v2', $widget, 60);
ob_start();
APDA\Homepage\render_results([
    ['name' => 'Columbia', 'start' => '20261204', 'end' => '20261206', 'tournament' => 'https://results.apda.online/core/tournaments/1267'],
    ['name' => 'Earlier host', 'tournament' => 'https://results.apda.online/core/tournaments/1266'],
]);
$recap = ob_get_clean();
forum_assert(str_contains($recap, 'Sam Lee and Emily Park win Columbia') && str_contains($recap, 'December 4–5, 2026'), 'Match results to the full weekend by URL');
forum_assert(str_contains($recap, 'Earlier host') && !str_contains(explode('<div class="earlier">', $recap)[1], 'tournaments/1267'), 'Do not repeat the featured tab in the archive');
forum_assert(str_contains($recap, '/core/debaters/104') && str_contains($recap, '/core/teams/101'), 'Keep team and speaker links');
forum_assert(substr_count($recap, '>2T.</strong>') === 2 && !str_contains($recap, 'followed by'), 'Never invent an order for a tie');
$podium = $first_card['speakers'];
$podium[1]['place'] = '2';
$podium[2]['place'] = '3';
ob_start();
APDA\Homepage\render_speakers($podium);
$sentence = ob_get_clean();
forum_assert(str_contains($sentence, 'was top speaker.') && str_contains($sentence, 'More speaker results') && str_contains($sentence, 'André Rivera'), 'Report a complete untied result in order');
forum_assert(!str_contains(APDA\Homepage\result_link(['url' => 'https://example.org', 'name' => '<b>Name</b>']), '<b>'), 'Escape names in result links');
delete_transient('apda_recent_results_embed_v2');
wp_cache_delete('apda_recent_results_embed_v2', 'apda');

$GLOBALS['wp_query']->is_preview = true;
forum_assert(front_template('default.php') === 'default.php', 'Leave editor previews untouched');
$GLOBALS['wp_query'] = new WP_Query(['page_id' => get_option('asgarosforum_options')['location']]);
forum_assert(front_template('default.php') === 'default.php', 'Do not replace the forum');
$main_query = $GLOBALS['wp_the_query'];
$novice = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'For Novices', 'post_name' => 'for-novices']);
$GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = new WP_Query(['page_id' => $novice]);
$copy = '<p>Existing introduction</p>';
forum_assert(APDA\Homepage\novice_speaking_times($copy) === $copy, 'Do not inject into excerpts outside the loop');
$GLOBALS['wp_query']->the_post();
$guide = apply_filters('the_content', $copy);
forum_assert(str_contains($guide, $copy) && substr_count($guide, 'data-description=') === 6, 'Add all six explanations without replacing the novice article');
forum_assert(substr_count(APDA\Homepage\novice_speaking_times($guide), 'id="speaking-times"') === 1, 'Do not duplicate the chart');
APDA\Homepage\enqueue_speaking_assets();
forum_assert(wp_style_is('apda-speeches') && wp_script_is('apda-speeches'), 'Load the timing reference on the novice page');
$GLOBALS['wp_query']->is_preview = true;
forum_assert(APDA\Homepage\novice_speaking_times($copy) === $copy, 'Respect novice page previews');
$GLOBALS['wp_the_query'] = $main_query;
$GLOBALS['wp_query'] = $previous_query;
wp_reset_postdata();
echo "APDA homepage routing, calendar, and fallback verified\n";
