<?php
namespace APDA\Homepage;

if (!defined('ABSPATH')) {
    exit;
}

$speeches = [
    ['PMC', '7:30', 'Prime Minister Constructive', 'The Prime Minister introduces the case and makes the first arguments for it.'],
    ['LOC', '8:30', 'Leader of Opposition Constructive', 'The Leader of the Opposition answers the case and makes the case against it.'],
    ['MG', '8:30', 'Member of Government', 'The Member of Government defends the opening case and adds new arguments.'],
    ['MO', '8:30', 'Member of Opposition', 'The Member of Opposition responds and adds new arguments. This begins two consecutive Opposition speeches.'],
    ['LOR', '4:30', 'Leader of Opposition Rebuttal', 'The Leader of the Opposition returns to sum up the case against the motion.'],
    ['PMR', '5:30', 'Prime Minister Rebuttal', 'The Prime Minister closes the round and explains why Government should win.'],
];
?>
<section id="speaking-times" aria-labelledby="speaking-title">
    <h2 id="speaking-title">Speaking order &amp; maximum times</h2>
    <ol>
        <?php foreach ($speeches as [$abbr, $limit, $name, $description]) : ?>
            <li class="<?php echo in_array($abbr, ['LOC', 'MO', 'LOR'], true) ? 'opp' : 'gov'; ?>">
                <button type="button" title="<?php echo esc_attr($name); ?>" aria-label="<?php echo esc_attr("$name, $limit"); ?>"
                    aria-expanded="false" aria-controls="speech-description" data-description="<?php echo esc_attr($description); ?>">
                    <b><?php echo esc_html($abbr); ?></b><i aria-hidden="true"></i><?php echo esc_html($limit); ?>
                </button>
            </li>
        <?php endforeach; ?>
    </ol>
    <div class="bracing">
        <svg viewBox="0 0 220 14" width="100%" height="13" preserveAspectRatio="none" aria-hidden="true">
            <path d="M2 1 Q2 7 10 7 L101 7 Q109 7 110 13 Q111 7 119 7 L210 7 Q218 7 218 1" fill="none" stroke="currentColor" stroke-width="1.3" vector-effect="non-scaling-stroke"/>
        </svg>
        Opposition block
    </div>
    <div id="speech-description" aria-live="polite" hidden></div>
</section>
