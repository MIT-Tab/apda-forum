<?php
namespace APDA\Homepage;

if (!defined('ABSPATH')) {
    exit;
}

// Each case has a question, two lines for Government and two for Opposition.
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
    <svg class="sheet" viewBox="0 0 540 222" role="img" aria-labelledby="flow-title">
        <title id="flow-title"><?php echo esc_html("$case[0] Government: $case[1] $case[2]. Opposition: $case[3] $case[4]."); ?></title>
        <path class="ruling" d="M0 53H540M0 102H540M0 151H540M0 200H540"/>
        <defs>
            <mask id="flow-ink" mask-type="alpha" maskUnits="userSpaceOnUse" x="0" y="0" width="540" height="222"/>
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
                <text class="motion" x="270" y="43"><?php echo esc_html($case[0]); ?></text>
                <path class="stroke" d="M267 62Q268 115 271 158L271 211"/>
                <g class="gov">
                    <text x="133" y="95">Gov</text>
                    <path class="stroke" d="M96 101q33-6 77-3l-42 3"/>
                    <text class="argument" x="133" y="145"><?php echo esc_html($case[1]); ?></text>
                    <text class="argument" x="133" y="194"><?php echo esc_html($case[2]); ?></text>
                </g>
                <g class="opp">
                    <text x="406" y="95">Opp</text>
                    <path class="stroke" d="M372 101q28-6 72-1"/>
                    <text class="argument" x="406" y="145"><?php echo esc_html($case[3]); ?></text>
                    <text class="argument" x="406" y="194"><?php echo esc_html($case[4]); ?></text>
                    <path class="stroke reply" d="M234 136Q264 111 301 134l-8-12m8 12-15 1"/>
                    <path class="stroke underline" d="M335 206q62-8 147-3-64 0-119 6"/>
                </g>
            </g>
        </g>
    </svg>
</div>
