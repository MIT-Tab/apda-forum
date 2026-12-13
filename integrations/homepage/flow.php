<?php
namespace APDA\Homepage;

if (!defined('ABSPATH')) {
    exit;
}

// Each side has two arguments, each split over two ruled lines.
// Render the first case in full even without a script or a connection to a feed.
$flows = json_decode(file_get_contents(__DIR__ . '/flows.json'), true);
$case = $flows['cases'][0];
$describe = static function (array $side): string {
    return implode('. ', array_map(static fn($point) => implode(' ', $point), $side));
};
?>
<div class="flow" role="group" aria-label="Sample debate flow">
    <script type="application/json" id="flow-data"><?php echo wp_json_encode($flows, JSON_HEX_TAG); ?></script>
    <div class="margin-marks" aria-hidden="true"></div>
    <svg class="lights" viewBox="0 0 540 36" aria-hidden="true">
        <path fill="none" stroke="currentColor" stroke-width="2" d="M1 2Q133 41 270 2Q406 41 539 2"/>
        <g fill="var(--opp)">
            <ellipse cx="46" cy="20" rx="4" ry="7"/><ellipse cx="223" cy="20" rx="4" ry="7"/>
            <ellipse cx="358" cy="27" rx="4" ry="7"/><ellipse cx="450" cy="27" rx="4" ry="7"/>
        </g>
        <g fill="#dc9626">
            <ellipse cx="91" cy="27" rx="4" ry="7"/><ellipse cx="179" cy="27" rx="4" ry="7"/>
            <ellipse cx="314" cy="20" rx="4" ry="7"/><ellipse cx="494" cy="20" rx="4" ry="7"/>
        </g>
        <g fill="currentColor">
            <ellipse cx="135" cy="28" rx="4" ry="7"/><ellipse cx="405" cy="28" rx="4" ry="7"/>
        </g>
    </svg>
    <svg class="sheet" viewBox="0 0 540 259" role="img" aria-labelledby="flow-title">
        <title id="flow-title"><?php echo esc_html($case[0] . ' Government: ' . $describe($case[1]) . '. Opposition: ' . $describe($case[2]) . '.'); ?></title>
        <path class="ruling" d="M0 45H540M0 85H540M0 125H540M0 161H540M0 207H540M0 243H540"/>
        <defs>
            <mask id="flow-ink" mask-type="alpha" maskUnits="userSpaceOnUse" x="0" y="0" width="540" height="259"/>
        </defs>
        <g class="notes">
            <text class="motion" x="270" y="37"><?php echo esc_html($case[0]); ?></text>
            <path class="stroke" d="M268 90Q268 125 271 158L271 252"/>
            <g class="gov">
                <text x="122" y="78">Gov</text>
                <path class="stroke" d="M85 84q33-6 77-3l-42 3"/>
            </g>
            <g class="opp">
                <text x="418" y="78">Opp</text>
                <path class="stroke" d="M384 84q28-6 72-1M222 74Q266 48 319 71l-9-13m9 13-16 1"/>
            </g>
            <?php foreach (['gov' => $case[1], 'opp' => $case[2]] as $side => $arguments) : ?>
                <g class="<?php echo $side; ?>">
                    <?php foreach ($arguments as $index => $lines) :
                        $x = $side === 'gov' ? 36 : 320;
                        $y = 119 + $index * 82;
                        ?>
                        <g class="point">
                            <text x="<?php echo $x - 29; ?>" y="<?php echo $y; ?>"><?php echo $index + 1; ?>.</text>
                            <?php foreach ($lines as $row => $line) : ?>
                                <text class="argument" x="<?php echo $x; ?>" y="<?php echo $y + $row * 36; ?>"><?php echo esc_html($line); ?></text>
                            <?php endforeach; ?>
                        </g>
                    <?php endforeach; ?>
                </g>
            <?php endforeach; ?>
        </g>
    </svg>
</div>
