<?php
use function APDA\Calculator\{band_for, field_size, is_calculator_request, menu_links, point_scale, url};

require_once dirname(__DIR__) . '/integrations/calculator/points.php';

$scale = point_scale();
$expected = [
    0  => [0, 0, 0, 0, 0],
    8  => [8, 4, 0, 0, 0],
    16 => [12, 8, 3, 0, 0],
    24 => [13, 9, 3.75, 0.5, 0],
    32 => [14, 10, 4.5, 1, 0],
    40 => [15, 11, 5.25, 1.5, 0],
    48 => [16, 12, 6, 2, 0],
    56 => [17, 13, 6.75, 2.5, 0],
    64 => [18, 14, 7.5, 3, 0],
    72 => [19, 15, 8.25, 3.5, 0.75],
    80 => [20, 16, 9, 4, 1.5],
];
foreach ($expected as $minimum => $values) {
    foreach ([$minimum, $minimum + 7] as $size) {
        $awards = band_for($scale, $size, false);
        forum_assert($awards['team'] == $values, "Team point band at $size");
        foreach ($awards['speaker'] as $i => $points) {
            forum_assert($points == max(0, $values[0] - 2.5 * $i), "Speaker points at $size, place index $i");
        }
        $four = band_for($scale, $size, true);
        forum_assert($four['team'] == $expected[min(8, $minimum)] && $four['speaker'][0] == min(8, $values[0]), 'Apply four-school cap');
    }
}
forum_assert(band_for($scale, 9999, false)['team'] == $expected[80], 'No points above the maximum');
foreach (['-1', '0', '2.5', '2e2', '23.0', '', '12345', '64x', ['8'], '<i>3</i>'] as $bad) {
    forum_assert(field_size($bad) === null, 'Reject malformed counts');
}
forum_assert(field_size('0064') === 64, 'Accept numeric counts including leading zeros');
$menu = array_map(static fn($uri) => (object) ['url' => $uri], [
    'https://apda.online/calc', '/calc/', home_url('/calc/'), 'https://example.org/calc/', '/calc/calc.php',
]);
$rewritten = menu_links($menu);
forum_assert($menu[0]->url === 'https://apda.online/calc', 'Do not change saved WordPress menu items');
foreach ($rewritten as $i => $item) {
    forum_assert($item->url === ($i < 3 ? url() : $menu[$i]->url), 'Only route the APDA calculator link');
}
$preset = menu_links([(object) ['url' => '/calc/?teamCount=24&schools=4&unrelated=9']]);
forum_assert($preset[0]->url === url() . '?teamCount=24&schools=4', 'Keep calculator presets in a menu link');
$original_server = $_SERVER;
$_SERVER['REQUEST_METHOD'] = 'GET';
foreach (['/point-calculator/', '/calc', '/calc/', '/calc/index.php?teams=20'] as $path) {
    $_SERVER['REQUEST_URI'] = $path;
    forum_assert(is_calculator_request(), "Support calculator $path");
}
foreach (['/', '/point-calculator/other', '/forum/', '/calc/calc.php', '/calculator/', '/other/calc/'] as $path) {
    $_SERVER['REQUEST_URI'] = $path;
    forum_assert(!is_calculator_request(), "Leave $path alone");
}
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/calc/';
forum_assert(!is_calculator_request(), 'Preserve the legacy POST endpoint');
$_SERVER = $original_server;
echo "Point scale, field size, menu and path checks passed\n";
