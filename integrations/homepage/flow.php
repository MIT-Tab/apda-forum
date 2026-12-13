<?php
namespace APDA\Homepage;

if (!defined('ABSPATH')) {
    exit;
}

// Each case has a question, three lines for Government and three for Opposition.
// Render the first case in full even without a script or a connection to a feed.
$flows = json_decode(file_get_contents(__DIR__ . '/flows.json'), true);
$case = $flows['cases'][0];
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
    <svg class="sheet" viewBox="0 0 540 239" role="img" aria-labelledby="flow-title">
        <title id="flow-title"><?php echo esc_html($case[0] . ' Government: ' . implode(' ', $case[1]) . '. Opposition: ' . implode(' ', $case[2]) . '.'); ?></title>
        <path class="ruling" d="M0 49H540M0 91H540M0 133H540M0 175H540M0 217H540"/>
        <defs>
            <mask id="flow-ink" mask-type="alpha" maskUnits="userSpaceOnUse" x="0" y="0" width="540" height="239"/>
        </defs>
        <g class="pen" display="none" fill="currentColor">
            <path d="M0 1l-4-13 2-3h4l2 3Z" fill="#c38c3f"/>
            <path d="M0 0v-8" fill="none" stroke="currentColor" stroke-width="1.4"/>
            <circle cy="-9" r="1.5"/>
            <path d="M-4-15l.8-42q3.2-4 6.4 0l.8 42Z"/>
            <path d="M-4-19h8M-3-52h6" fill="none" stroke="#d99f46" stroke-width="2"/>
        </g>
        <use class="draft" href="#flow-words" aria-hidden="true"/>
        <g class="notes">
            <g id="flow-words">
                <text class="motion" x="270" y="41"><?php echo esc_html($case[0]); ?></text>
                <path class="stroke" d="M267 56Q268 115 271 158L271 229"/>
                <g class="gov">
                    <text x="122" y="84">Gov</text>
                    <path class="stroke" d="M85 90q33-6 77-3l-42 3"/>
                    <?php foreach ($case[1] as $row => $line) : ?>
                        <text class="argument" x="122" y="<?php echo 127 + $row * 42; ?>"><?php echo esc_html($line); ?></text>
                    <?php endforeach; ?>
                </g>
                <g class="opp">
                    <text x="418" y="84">Opp</text>
                    <path class="stroke" d="M384 90q28-6 72-1"/>
                    <?php foreach ($case[2] as $row => $line) : ?>
                        <text class="argument" x="418" y="<?php echo 127 + $row * 42; ?>"><?php echo esc_html($line); ?></text>
                    <?php endforeach; ?>
                    <path class="stroke reply" d="M234 166Q264 141 301 164l-8-12m8 12-15 1"/>
                    <path class="stroke underline" d="M346 223q62-8 147-3-64 0-119 6"/>
                </g>
            </g>
        </g>
    </svg>
</div>
