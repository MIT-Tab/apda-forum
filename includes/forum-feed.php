<?php

if (!defined('ABSPATH')) {
    exit;
}

class AsgarosForumFeed {
    private $asgarosforum = null;

    public function __construct($asgarosForumObject) {
        $this->asgarosforum = $asgarosForumObject;

        add_action('asgarosforum_wp_head', array($this, 'add_feed_link'));
        add_action('asgarosforum_bottom_navigation', array($this, 'show_feed_navigation'), 20, 1);
        add_action('asgarosforum_prepare_topic', array($this, 'render_feed'));
        add_action('asgarosforum_prepare_forum', array($this, 'render_feed'));
    }

	public function is_feed_enabled() {
		$is_feed_enabled = false;

		// Return false, if the functionality is disabled.
		if ($this->asgarosforum->options['enable_rss'] === true) {
			$is_feed_enabled = true;
		}

		$is_feed_enabled = apply_filters('asgarosforum_overwrite_is_feed_enabled', $is_feed_enabled);

		return $is_feed_enabled;
	}

    public function add_feed_link() {
        if ($this->is_feed_enabled()) {
            switch ($this->asgarosforum->current_view) {
                case 'topic':
                    $title = $this->asgarosforum->current_topic_name.' &#8211; '.$this->asgarosforum->options['forum_title'];
                    $link  = $this->asgarosforum->rewrite->get_link('topic', $this->asgarosforum->current_topic, array('showfeed' => 'rss2'));
                    echo '<link rel="alternate" type="application/rss+xml" title="'.esc_attr($title).'" href="'.esc_url($link).'" />'.PHP_EOL;
                    break;
                case 'forum':
                    $title = $this->asgarosforum->current_forum_name.' &#8211; '.$this->asgarosforum->options['forum_title'];
                    $link  = $this->asgarosforum->rewrite->get_link('forum', $this->asgarosforum->current_forum, array('showfeed' => 'rss2'));
                    echo '<link rel="alternate" type="application/rss+xml" title="'.esc_attr($title).'" href="'.esc_url($link).'" />'.PHP_EOL;
                    break;
            }
        }
    }

    public function show_feed_navigation($current_view) {
        if ($this->is_feed_enabled()) {
            switch ($current_view) {
                case 'topic':
                    $link = $this->asgarosforum->rewrite->get_link('topic', $this->asgarosforum->current_topic, array('showfeed' => 'rss2'));
                    echo '<span class="fas fa-rss"></span>';
                    echo '<a href="'.esc_url($link).'" target="_blank">'.esc_html__('RSS Feed', 'asgaros-forum').'</a>';
                    break;
                case 'forum':
                    $link = $this->asgarosforum->rewrite->get_link('forum', $this->asgarosforum->current_forum, array('showfeed' => 'rss2'));
                    echo '<span class="fas fa-rss"></span>';
                    echo '<a href="'.esc_url($link).'" target="_blank">'.esc_html__('RSS Feed', 'asgaros-forum').'</a>';
                    break;
            }
        }
    }

    public function render_feed() {
        if ($this->is_feed_enabled() && !empty($_GET['showfeed'])) {
            // Abort feed creation when an error occured.
            if ($this->asgarosforum->error !== false) {
                return;
            }

            header('Content-Type: '.feed_content_type('rss2').'; charset='.get_option('blog_charset'), true);

            echo '<?xml version="1.0" encoding="'.esc_attr(get_option('blog_charset')).'"?>'.PHP_EOL;
            echo '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:dc="http://purl.org/dc/elements/1.1/">'.PHP_EOL;
            echo '<channel>'.PHP_EOL;

            if ($this->asgarosforum->current_view === 'forum') {
                echo '<title>'.esc_html(stripslashes($this->asgarosforum->current_forum_name)).'</title>'.PHP_EOL;
                echo '<link>'.esc_url($this->asgarosforum->rewrite->get_link('forum', absint($this->asgarosforum->current_forum))).'</link>'.PHP_EOL;
            } else if ($this->asgarosforum->current_view === 'topic') {
                echo '<title>'.esc_html(stripslashes($this->asgarosforum->current_topic_name)).'</title>'.PHP_EOL;
                echo '<link>'.esc_url($this->asgarosforum->rewrite->get_link('topic', absint($this->asgarosforum->current_topic))).'</link>'.PHP_EOL;
            }

            echo '<description>'.esc_html($this->asgarosforum->current_description).'</description>'.PHP_EOL;
            echo '<language>'.esc_html(get_bloginfo('language')).'</language>'.PHP_EOL;
            echo '<lastBuildDate>'.esc_html(mysql2date('D, d M Y H:i:s +0000', gmdate('Y-m-d H:i:s'), false)).'</lastBuildDate>'.PHP_EOL;
            echo '<generator>Asgaros Forum</generator>'.PHP_EOL;
            echo '<ttl>60</ttl>'.PHP_EOL;
            echo '<atom:link href="'.esc_url($this->asgarosforum->rewrite->get_link('current')).'" rel="self" type="application/rss+xml" />'.PHP_EOL;

            $feed_data = false;

            if ($this->asgarosforum->current_view === 'forum') {
                $topics = $this->asgarosforum->db->get_results(
                    $this->asgarosforum->db->prepare(
                        "SELECT id, name, slug, author_id FROM {$this->asgarosforum->tables->topics} WHERE parent_id = %d AND approved = 1 ORDER BY id DESC LIMIT 0, 50;",
                        $this->asgarosforum->current_forum
                    )
                );
                if (!empty($topics)) {
                    $tids        = array();
                    $topic_slugs = array();
                    foreach ($topics as $t) {
                        $tids[] = (int) $t->id;
                        if (!empty($t->slug)) {
                            $topic_slugs[(int) $t->id] = $t->slug;
                        }
                    }
                    $this->asgarosforum->rewrite->prime_slug_cache('topic', $topic_slugs);
                    $first_posts = $this->asgarosforum->db->get_results(
                        "SELECT p.parent_id, p.text, p.date FROM {$this->asgarosforum->tables->posts} AS p INNER JOIN (SELECT parent_id, MIN(id) AS first_id FROM {$this->asgarosforum->tables->posts} WHERE parent_id IN (".implode(',', $tids).") GROUP BY parent_id) AS fp ON p.id = fp.first_id;"
                    );
                    $fp_map = array();
                    if (!empty($first_posts)) {
                        foreach ($first_posts as $fp) {
                            $fp_map[(int) $fp->parent_id] = $fp;
                        }
                    }
                    $feed_data = array();
                    foreach ($topics as $t) {
                        $tid     = (int) $t->id;
                        $t->text = isset($fp_map[$tid]) ? $fp_map[$tid]->text : '';
                        $t->date = isset($fp_map[$tid]) ? $fp_map[$tid]->date : '';
                        $feed_data[] = $t;
                    }
                }
            } else if ($this->asgarosforum->current_view === 'topic') {
                $feed_data = $this->asgarosforum->db->get_results(
                    $this->asgarosforum->db->prepare(
                        "SELECT p.id, p.parent_id, t.name, t.slug AS topic_slug, p.date, p.text, p.author_id FROM {$this->asgarosforum->tables->posts} AS p INNER JOIN {$this->asgarosforum->tables->topics} AS t ON t.id = p.parent_id WHERE p.parent_id = %d ORDER BY p.id DESC LIMIT 0, 50;",
                        $this->asgarosforum->current_topic
                    )
                );
                if (!empty($feed_data)) {
                    $pos_pairs = array();
                    foreach ($feed_data as $el) {
                        $pos_pairs[(int) $el->id] = (int) $el->parent_id;
                        if (!empty($el->topic_slug)) {
                            $this->asgarosforum->rewrite->prime_slug_cache('topic', array((int) $el->parent_id => $el->topic_slug));
                        }
                    }
                    $this->asgarosforum->rewrite->prime_post_positions($pos_pairs);
                }
            }

            if (!empty($feed_data)) {
                $author_ids = array();
                foreach ($feed_data as $el) {
                    if (!empty($el->author_id)) {
                        $author_ids[(int) $el->author_id] = (int) $el->author_id;
                    }
                }
                if (!empty($author_ids)) {
                    cache_users(array_values($author_ids));
                }

                foreach ($feed_data as $element) {
                    if ($this->asgarosforum->current_view === 'forum') {
                        $item_link = esc_url($this->asgarosforum->rewrite->get_link('topic', absint($element->id)));
                    } else {
                        $item_link = esc_url($this->asgarosforum->rewrite->get_post_link($element->id, absint($element->parent_id)));
                    }

                    echo '<item>'.PHP_EOL;
                        echo '<title>'.esc_html(stripslashes($element->name)).'</title>'.PHP_EOL;
                        echo '<link>'.$item_link.'</link>'.PHP_EOL;
                        echo '<pubDate>'.esc_html(mysql2date('D, d M Y H:i:s +0000', $element->date, false)).'</pubDate>'.PHP_EOL;
                        echo '<description><![CDATA['.esc_html(wp_strip_all_tags($element->text)).']]></description>'.PHP_EOL;
                        echo '<dc:creator>'.esc_html($this->asgarosforum->get_plain_username($element->author_id)).'</dc:creator>'.PHP_EOL;
                        echo '<guid isPermaLink="true">'.$item_link.'</guid>'.PHP_EOL;
                    echo '</item>'.PHP_EOL;
                }
            }

            echo '</channel>'.PHP_EOL;
            echo '</rss>'.PHP_EOL;

            exit;
        }
    }
}
