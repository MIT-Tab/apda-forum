<?php
namespace APDA\Homepage;

if (!defined('ABSPATH')) {
    exit;
}

$resource = static function (int $id, string $label): string {
    return '<a href="https://results.apda.online/core/resources/' . $id . '">' . esc_html($label) . '</a>';
};
?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php wp_head(); ?>
</head>
<body <?php body_class('apda-front apda-novice'); ?>>
<?php wp_body_open(); ?>
<a class="home-skip" href="#novice-resources">Skip to resources</a>
<header id="masthead"><?php \ApdaBrandChrome::render_unified_header(); ?></header>
<main id="novice-resources">
    <h1>Novice Resources</h1>
    <section>
        <h2>How does a round work?</h2>
        <p><?php echo $resource(1, 'Novice Guide to Debate'); ?> · <?php echo $resource(302, 'APDA Dictionary'); ?></p>
        <p><?php echo $resource(282, 'Watch a demo debate'); ?> and <?php echo $resource(283, 'hear the judge explain the decision'); ?>.</p>
    </section>
    <section>
        <h2>Which speech am I giving?</h2>
        <p><a href="<?php echo esc_url(home_url('/for-novices/#speaking-times')); ?>">See the speaking order and time limits</a></p>
        <dl>
            <div>
                <dt>Government</dt>
                <dd><?php echo $resource(233, 'Prime Minister'); ?></dd>
                <dd><?php echo $resource(247, 'Member of Government'); ?></dd>
            </div>
            <div>
                <dt>Opposition</dt>
                <dd><?php echo $resource(271, 'Leader of Opposition'); ?></dd>
                <dd><?php echo $resource(246, 'Member of Opposition'); ?></dd>
            </div>
        </dl>
    </section>
    <section>
        <h2>What should I prepare?</h2>
        <p><a href="<?php echo esc_url(home_url('/2018/05/05/case-writing-basics/')); ?>">Case Writing Basics</a> · <?php echo $resource(297, 'Motion cheat sheet'); ?></p>
        <p><?php echo $resource(370, 'How to Attend Your First Tournament'); ?></p>
        <p><a href="<?php echo esc_url(home_url('/2024/09/03/transitioning-from-public-forum-to-apda/')); ?>">Switching from Public Forum?</a></p>
    </section>
    <nav aria-label="More novice resources">
        <a href="https://results.apda.online/core/resources/?tags=Novice"><strong>Browse all novice resources ›</strong></a>
        <a href="<?php echo esc_url(home_url('/about/official-apda-rulebook/')); ?>">APDA Rulebook</a>
        <a href="<?php echo esc_url(add_query_arg('archive', '1', get_category_link(get_queried_object_id()))); ?>">All posts</a>
    </nav>
</main>
<?php require dirname(__DIR__) . '/league-footer.php'; ?>
