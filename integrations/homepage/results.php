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

function render_results(array $past): void {
    $embed = \ApdaBrandChrome::upgrade_recent_results_embed(
        '<iframe src="https://results.apda.online/core/widgets/recent-results/" title="Recent results"></iframe>'
    );
    $cards = result_cards($embed);
    if (!$cards) {
        echo $embed;
        return;
    }

    $earlier = [];
    foreach ($past as $event) {
        $url = $event['tournament'];
        if (isset($cards[$url])) {
            $cards[$url]['date'] = event_dates($event);
        } elseif (count($earlier) < 3 && is_tournament($event)) {
            $earlier[$url] = $event['name'];
        }
    }
    foreach ($cards as $url => $card) :
        $winner = $card['winner'];
        $finalist = $card['finalist'];
        ?>
        <article class="recap">
            <div class="meta">
                <strong><?php echo esc_html($card['date']); ?></strong>
                <span><?php echo esc_html($card['teams']); ?></span>
                <a href="<?php echo esc_url($url); ?>">Full tab</a>
            </div>
            <h3><?php echo esc_html(($winner['school'] ?: $winner['name']) . ' wins at ' . $card['name']); ?></h3>
            <p><a href="<?php echo esc_url($winner['url']); ?>"><?php echo esc_html($winner['name']); ?></a>
                defeated <a href="<?php echo esc_url($finalist['url']); ?>"><?php echo esc_html($finalist['name']); ?></a>
                <?php if ($finalist['school']) echo 'of ' . esc_html($finalist['school']); ?> in the final.</p>
            <?php if ($card['speakers']) : ?>
                <h4>Top speakers</h4>
                <ol>
                    <?php foreach ($card['speakers'] as $speaker) : ?>
                        <li>
                            <strong><?php echo esc_html($speaker['place']); ?>.</strong>
                            <a href="<?php echo esc_url($speaker['url']); ?>"><?php echo esc_html($speaker['name']); ?></a>
                            <small><?php echo esc_html($speaker['school']); ?></small>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
        </article>
    <?php endforeach;
    if ($earlier) : ?>
        <nav class="earlier" aria-label="Earlier tabs">
            <span>Earlier tabs</span>
            <?php foreach ($earlier as $url => $name) : ?>
                <a href="<?php echo esc_url($url); ?>"><?php echo esc_html($name); ?></a>
            <?php endforeach; ?>
        </nav>
    <?php endif;
}
