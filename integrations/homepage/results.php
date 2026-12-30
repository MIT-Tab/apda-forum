<?php
namespace APDA\Homepage;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Black Rod publishes the recent finalists and speakers as an HTML widget.
 * Read its cached cards once, without a second standings request. If the
 * widget changes shape, leave the original embed (or its iframe) intact.
 */
function result_cards(string $embed): array {
    if (!class_exists('\DOMDocument') || !str_contains($embed, 'apda-rr-card')) {
        return [];
    }

    $document = new \DOMDocument();
    $document->loadHTML('<meta charset="utf-8">' . $embed, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new \DOMXPath($document);
    $find = static function ($node, $class) use ($xpath) {
        return $xpath->query(".//*[contains(concat(' ', normalize-space(@class), ' '), ' apda-rr-$class ')]", $node);
    };
    $text = static fn($node, $class) => trim($find($node, $class)->item(0)->textContent ?? '');
    $entry = static fn($node) => [
        'name' => $text($node, 'person'),
        'school' => $text($node, 'school'),
        'url' => event_url($node->getAttribute('href')),
        'place' => ltrim($text($node, 'place'), '#'),
    ];
    $cards = [];
    foreach ($find($document, 'card') as $card) {
        $url = event_url($find($card, 'pill')->item(0)?->getAttribute('href') ?? '');
        $name = $text($card, 'name');
        $awards = $find($card, 'award');
        if (!$url || !$name || $awards->length !== 2) {
            return [];
        }
        $winning_links = $xpath->query(".//a[contains(concat(' ', normalize-space(@class), ' '), ' is-winner ')]", $card);
        if ($winning_links->length !== 1) {
            return [];
        }
        $winning_link = $winning_links->item(0);
        $winner = $entry($winning_link);
        $finalist = $entry($awards->item($winning_link->isSameNode($awards->item(0)) ? 1 : 0));
        if (!$winner['url'] || !$winner['name'] || !$finalist['url'] || !$finalist['name']) {
            return [];
        }
        $speakers = [];
        foreach ($find($card, 'speaker') as $speaker) {
            // Before posting speaker awards the widget includes a placeholder div.
            if ($speaker->tagName === 'a') {
                $person = $entry($speaker);
                if (!$person['url'] || !$person['name'] || !$person['place']) {
                    return [];
                }
                $speakers[] = $person;
            }
        }
        $cards[$url] = [
            'name' => $name,
            'date' => $text($card, 'date'),
            'teams' => $text($card, 'teams'),
            'winner' => $winner,
            'finalist' => $finalist,
            'speakers' => $speakers,
        ];
    }
    return $cards;
}

function result_link(array $person, bool $with_school = false): string {
    // A single team link covers both partners. Let the line break between them.
    $names = array_map('esc_html', explode(' and ', $person['name']));
    $label = '<span class="player">' . implode('</span> and <span class="player">', $names) . '</span>';
    $link = '<a href="' . esc_url($person['url']) . '">' . $label . '</a>';
    if ($with_school && $person['school']) {
        $link .= ' <span class="school">(' . esc_html($person['school']) . ')</span>';
    }
    return $link;
}

function render_speakers(array $speakers): void {
    if (array_column($speakers, 'place') === ['1', '2', '3']) {
        ?>
        <p class="result-copy"><?php echo result_link($speakers[0], true); ?> was top speaker.</p>
        <details class="speaker-order">
            <summary>More speaker results</summary>
            <table class="home-places" aria-label="Speaker results">
                <tbody>
                <?php foreach (array_slice($speakers, 1) as $speaker) : ?>
                    <tr>
                        <th scope="row"><?php echo $speaker['place'] === '2' ? '2nd speaker' : '3rd speaker'; ?></th>
                        <td><?php echo result_link($speaker); ?></td>
                        <td><?php echo esc_html($speaker['school']); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </details>
        <?php
    } elseif ($speakers) {
        // Partial results and ties must keep the exact ranks Black Rod published.
        ?>
        <ul class="podium" aria-label="Top speakers">
            <?php foreach ($speakers as $speaker) : ?>
                <li><strong><?php echo esc_html($speaker['place']); ?>.</strong> <?php echo result_link($speaker, true); ?></li>
            <?php endforeach; ?>
        </ul>
        <?php
    }
}

function render_results(array $past): void {
    $embed = \ApdaBrandChrome::upgrade_recent_results_embed(
        '<iframe src="https://results.apda.online/core/widgets/recent-results/" title="Recent results"></iframe>'
    );
    $cards = result_cards($embed);
    if (!$cards) {
        echo '<h2><a href="https://results.apda.online/core/tournaments/">Recent results</a></h2>';
        echo $embed;
        return;
    }

    $earlier = [];
    foreach ($past as $event) {
        $url = $event['tournament'];
        if (isset($cards[$url])) {
            $cards[$url]['date'] = event_dates($event, true) . ', ' . substr($event['start'], 0, 4);
        } elseif (count($earlier) < 3 && is_tournament($event)) {
            $earlier[$url] = $event['name'];
        }
    }
    foreach ($cards as $url => $card) :
        $winner = $card['winner'];
        $finalist = $card['finalist'];
        $headline = $winner['name'] . (str_contains($winner['name'], ' and ') ? ' win ' : ' wins ') . $card['name'];
        ?>
        <article class="recap">
            <h2><a href="<?php echo esc_url($url); ?>"><?php echo esc_html($headline); ?></a></h2>
            <p class="byline">
                <a href="https://results.apda.online/core/tournaments/">Recent results</a>
                <?php foreach (array_filter([$card['date'], $card['teams']]) as $detail) : ?>
                    <span><?php echo esc_html($detail); ?></span>
                <?php endforeach; ?>
            </p>
            <p class="result-copy">
                <?php if ($winner['school']) : ?>
                    The <a href="<?php echo esc_url($winner['url']); ?>"><?php echo esc_html($winner['school']); ?></a> team
                <?php else : ?>
                    <a href="<?php echo esc_url($winner['url']); ?>">The winning team</a>
                <?php endif; ?>
                beat <?php echo result_link($finalist); ?>
                <?php if ($finalist['school']) echo 'of ' . esc_html($finalist['school']); ?> in the final.</p>
            <?php render_speakers($card['speakers']); ?>
            <nav class="tabs" aria-label="<?php echo esc_attr($card['name'] . ' results'); ?>">
                <a href="<?php echo esc_url($url); ?>">Full <?php echo esc_html($card['name']); ?> tab</a>
                <?php if ($earlier && $url === array_key_last($cards)) : ?>
                    <div class="earlier">
                        <span>Earlier results</span>
                        <?php foreach ($earlier as $link => $name) : ?>
                            <a href="<?php echo esc_url($link); ?>"><?php echo esc_html($name); ?></a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </nav>
        </article>
    <?php endforeach;
}
