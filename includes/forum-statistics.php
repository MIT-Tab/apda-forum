<?php

if (!defined('ABSPATH')) {
    exit;
}

class AsgarosForumStatistics {
    private static $asgarosforum = null;

    public function __construct($asgarosForumObject) {
		self::$asgarosforum = $asgarosForumObject;
    }

    public static function showStatistics() {
        // Check if this functionality is enabled.
        if (self::$asgarosforum->options['show_statistics']) {
            $data = self::getData();
            echo '<div id="statistics">';
                echo '<div class="title-element title-element-dark">';
                    echo '<span class="title-element-icon fas fa-chart-pie"></span>';
                    echo esc_html__('Statistics', 'asgaros-forum');
                echo '</div>';
                echo '<div id="statistics-body">';
                    echo '<div id="statistics-elements">';
                        self::renderStatisticsElement(__('Topics', 'asgaros-forum'), $data->topics, 'far fa-comments');
                        self::renderStatisticsElement(__('Posts', 'asgaros-forum'), $data->posts, 'far fa-comment');

                        if (self::$asgarosforum->options['count_topic_views']) {
                            self::renderStatisticsElement(__('Views', 'asgaros-forum'), $data->views, 'far fa-eye');
                        }

                        self::renderStatisticsElement(__('Users', 'asgaros-forum'), $data->users, 'far fa-user');
                        self::$asgarosforum->online->render_statistics_element();
                        do_action('asgarosforum_statistics_custom_element');
                    echo '</div>';
                    self::$asgarosforum->online->render_online_information();
                echo '</div>';
                do_action('asgarosforum_statistics_custom_content_bottom');
                echo '<div class="clear"></div>';
            echo '</div>';
        }
    }

    public static function getData() {
        global $wpdb, $asgarosforum;

        if (self::$asgarosforum === null && $asgarosforum instanceof AsgarosForum) {
            self::$asgarosforum = $asgarosforum;
        }

        // Initialize counters class.
        $counters         = new stdClass();
        $counters->topics = 0;
        $counters->posts  = 0;
        $counters->views  = 0;
        $counters->users  = 0;

        $count_views = !empty(self::$asgarosforum->options['count_topic_views']);
        $cached      = AsgarosForumCache::get('content', $count_views ? 'stats_all' : 'stats_noviews', $found);

        if ($found && is_object($cached)) {
            $results = clone $cached;
        } else {
            // Create single combined statistics query (scans topics once instead of twice).
            $views_expr  = $count_views ? 'COALESCE(SUM(views), 0)' : '0';
            $topic_stats = $wpdb->get_row(
                "SELECT COUNT(*) AS topics, {$views_expr} AS views FROM ".self::$asgarosforum->tables->topics
            );
            $posts_count = $wpdb->get_var('SELECT COUNT(*) FROM '.self::$asgarosforum->tables->posts);

            $results         = new stdClass();
            $results->topics = $topic_stats ? $topic_stats->topics : 0;
            $results->views  = $topic_stats ? $topic_stats->views : 0;
            $results->posts  = $posts_count ? $posts_count : 0;

            // Keep short TTL when views are shown (views increment without bumping content_gen), longer otherwise.
            AsgarosForumCache::set('content', $count_views ? 'stats_all' : 'stats_noviews', clone $results, $count_views ? 60 : 300);
        }

        // Count users.
        $results->users = self::$asgarosforum->count_users();

        // Fill values.
        if (!empty($results->topics)) {
            $counters->topics = $results->topics;
        }

        if (!empty($results->posts)) {
            $counters->posts = $results->posts;
        }

        if (!empty($results->views)) {
            $counters->views = $results->views;
        }

        if (!empty($results->users)) {
            $counters->users = $results->users;
        }

        return $counters;
    }

    public static function renderStatisticsElement($title, $data, $iconClass) {
        echo '<div class="statistics-element">';
            echo '<div class="element-number">';
                echo '<span class="statistics-element-icon '.esc_attr($iconClass).'"></span>';
                echo esc_html(number_format_i18n($data));
            echo '</div>';
            echo '<div class="element-name">'.esc_html($title).'</div>';
        echo '</div>';
    }
}
