<?php

if (!defined('ABSPATH')) {
    exit;
}

class AsgarosForumMentioning {
    private $asgarosforum = null;
    private $regex_users  = '#@([^\r\n\t\s\0<>\[\]!,\.\(\)\'\"\|\?\@]+)($|[\r\n\t\s\0<>\[\]!,\.\(\)\'\"\|\?\@])#isu';

    public function __construct($asgarosForumObject) {
        $this->asgarosforum = $asgarosForumObject;

        add_action('asgarosforum_enqueue_css_js', array($this, 'enqueue_css_js'));
        add_filter('tiny_mce_before_init', array($this, 'add_mentioning_to_editor'));
        add_action('rest_api_init', array($this, 'initialize_routes'));
    }

    public function enqueue_css_js() {
        // Cancel if mentioning functionality is disabled.
        if (!$this->asgarosforum->options['enable_mentioning']) {
            return;
        }

        // Cancel if mentioning-suggestions functionality is disabled.
        if (!$this->asgarosforum->options['enable_mentioning_suggestions']) {
            return;
        }

        // Only enqueue editor autocomplete scripts/styles on views that render an editor.
        if (method_exists($this->asgarosforum, 'is_editor_view') && !$this->asgarosforum->is_editor_view()) {
            return;
        }

        wp_enqueue_script('jquery-caret', $this->asgarosforum->plugin_url.'libs/jquery.caret.js', array('jquery'), $this->asgarosforum->version, true);
        wp_enqueue_script('jquery-atwho', $this->asgarosforum->plugin_url.'libs/jquery.atwho.js', array('jquery', 'jquery-caret'), $this->asgarosforum->version, true);
        wp_enqueue_script('asgarosforum-js-mentioning', $this->asgarosforum->plugin_url.'js/script-mentioning.js', array('jquery', 'jquery-atwho', 'wp-api'), $this->asgarosforum->version, true);

        wp_enqueue_style('asgarosforum-css-mentioning', $this->asgarosforum->plugin_url.'skin/style-mentioning.css', array(), $this->asgarosforum->version);
    }

    // TinyMCE callback for mentionings.
    public function add_mentioning_to_editor($settings) {
        // Cancel if the current page-request is inside of the administration-area.
        if (is_admin()) {
            return $settings;
        }

        // Cancel if mentioning functionality is disabled.
        if (!$this->asgarosforum->options['enable_mentioning']) {
            return $settings;
        }

        // Cancel if mentioning-suggestions functionality is disabled.
        if (!$this->asgarosforum->options['enable_mentioning_suggestions']) {
            return $settings;
        }

        $settings['init_instance_callback'] = 'window.asgaros.suggestions_initialize';

        return $settings;
    }

    private $routes_registered = false;

    public function initialize_routes() {
        if ($this->routes_registered) {
            return;
        }
        $this->routes_registered = true;
        // Cancel if mentioning functionality is disabled.
        if (!$this->asgarosforum->options['enable_mentioning']) {
            return;
        }

        // Cancel if mentioning-suggestions functionality is disabled.
        if (!$this->asgarosforum->options['enable_mentioning_suggestions']) {
            return;
        }

        // Only enqueue editor autocomplete scripts/styles on views that render an editor.
        if (method_exists($this->asgarosforum, 'is_editor_view') && !$this->asgarosforum->is_editor_view()) {
            return;
        }

        register_rest_route(
            'asgaros-forum/v1',
            '/suggestions/mentioning/(?P<term>[a-zA-Z0-9-]+)',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'mentioning_callback'),
                'permission_callback' => '__return_true',
            )
        );
    }

    public function mentioning_callback($data) {
        // Build response-array.
        $response           = array();
        $response['status'] = false;
		$response['data']   = array();
		$user_ids           = array();

		// Get moderators.
		$moderators = $this->asgarosforum->permissions->get_users_by_role('moderator');

		if (!empty($moderators)) {
			foreach ($moderators as $user) {
				$user_ids[$user->ID] = $user->ID;
			}
		}

		// Get administrators.
		$administrators = $this->asgarosforum->permissions->get_users_by_role('administrator');

		if (!empty($administrators)) {
			foreach ($administrators as $user) {
				$user_ids[$user->ID] = $user->ID;
			}
		}

		// Get participants of topic.
		$topic_id = absint($data['topicid']);

		if ($topic_id > 0) {
			$participants = $this->asgarosforum->db->get_col($this->asgarosforum->db->prepare("SELECT author_id FROM {$this->asgarosforum->tables->posts} WHERE parent_id = %d GROUP BY author_id;", $topic_id));

			if (!empty($participants)) {
				foreach ($participants as $user) {
					$user_ids[$user] = $user;
				}
			}
		}

		// Query users.
        $user_query = array(
            'fields'          => array('ID', 'user_nicename', 'display_name'),
			'populate_extras' => false,
			'type'            => 'alphabetical',
			'page'            => 1,
			'per_page'        => 10,
			'search_terms'    => $data['term'],
			'include'         => $user_ids,
		);

        $user_query = new AsgarosForumUserQuery($user_query);

		foreach ($user_query->results as $user) {
			$result        = new stdClass();
			$result->ID    = $user->user_nicename;
            $result->image = get_avatar_url($user->ID, array('size' => 30));
			$result->name  = $user->display_name;

			$response['data'][] = $result;
		}

        if (!empty($response['data'])) {
            $response['status'] = true;
        }

        return new WP_REST_Response($response, 200);
    }

    public function render_nice_name($user_id) {
        if ($this->asgarosforum->options['enable_mentioning']) {
            $user_data = get_userdata($user_id);

            echo '<span class="mention-nice-name">@'.esc_html($user_data->user_nicename).'</span>';
        }
    }

    private $mention_slug_cache = array();

    public function preload_mentions_for_posts($posts) {
        if (!$this->asgarosforum->options['enable_mentioning'] || empty($posts)) {
            return;
        }

        $slugs = array();
        foreach ($posts as $post) {
            if (!empty($post->text) && strpos($post->text, '@') !== false) {
                if (preg_match_all($this->regex_users, $post->text, $matches)) {
                    foreach ($matches[1] as $raw_slug) {
                        $key = strtolower($raw_slug);
                        if (!array_key_exists($key, $this->mention_slug_cache)) {
                            $slugs[$key] = $raw_slug;
                        }
                    }
                }
            }
        }

        if (empty($slugs)) {
            return;
        }

        foreach ($slugs as $key => $raw_slug) {
            $this->mention_slug_cache[$key] = false;
        }

        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($slugs), '%s'));
        $use_light    = !has_filter('asgarosforum_filter_username') && !has_filter('asgarosforum_filter_profile_link');

        if ($use_light) {
            $users = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT ID, display_name, user_nicename FROM {$wpdb->users} WHERE user_nicename IN ({$placeholders});",
                    array_values($slugs)
                )
            );
            if (!empty($users)) {
                $uids     = array();
                $slug_map = array();
                foreach ($users as $u) {
                    $uid                                                   = (int) $u->ID;
                    $this->mention_slug_cache[strtolower($u->user_nicename)] = $u;
                    $uids[]                                                = $uid;
                    $slug_map[$uid]                                        = $u->user_nicename;
                }
                $this->asgarosforum->rewrite->prime_slug_cache('profile', $slug_map);
                if (!empty($uids) && $this->asgarosforum->options['highlight_admin']) {
                    $this->asgarosforum->permissions->preload_roles($uids);
                }
            }
            return;
        }

        $users = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->users} WHERE user_nicename IN ({$placeholders});",
                array_values($slugs)
            )
        );

        if (!empty($users)) {
            $uids     = array();
            $slug_map = array();
            foreach ($users as $u) {
                update_user_caches($u);
                $uids[]         = (int) $u->ID;
                $slug_map[$u->ID] = $u->user_nicename;
            }
            if (!empty($uids)) {
                update_meta_cache('user', $uids);
            }
            foreach ($users as $u) {
                $this->mention_slug_cache[strtolower($u->user_nicename)] = new WP_User($u);
            }
            $this->asgarosforum->rewrite->prime_slug_cache('profile', $slug_map);
        }
    }

    public function nice_name_to_link($content) {
        if ($this->asgarosforum->options['enable_mentioning'] && strpos($content, '@') !== false) {
            $content = preg_replace_callback($this->regex_users, array($this, 'create_link'), $content);
        }

        return $content;
    }

    private function create_link($userMatchData) {
        $link = $userMatchData[0];
        $slug = $userMatchData[1];
        $key  = strtolower($slug);

        if (!array_key_exists($key, $this->mention_slug_cache)) {
            $this->mention_slug_cache[$key] = get_user_by('slug', $slug);
        }

        $user = $this->mention_slug_cache[$key];

        if ($user) {
            $link = $this->asgarosforum->renderUsername($user, '@'.$slug).$userMatchData[2];
        }

        return $link;
    }

    public function user_wants_notification($user_id) {
        $mention_user = get_user_meta($user_id, 'asgarosforum_mention_notify', true);

        if ($mention_user == 'no') {
            return false;
        }

        return true;
    }

    public function mention_users($post_id) {
        // Cancel if this functionality is not enabled.
        if (!$this->asgarosforum->options['enable_mentioning']) {
            return false;
        }

        // Return-variable which contains all receivers.
        $receivers = false;

        // Load required data.
        $post  = $this->asgarosforum->content->get_post($post_id);
        $text  = stripslashes($post->text);

        // Fast path: skip DOM parsing and topic lookup when no @ mention exists.
        if (strpos($text, '@') === false) {
            return false;
        }

        $topic = $this->asgarosforum->content->get_topic($post->parent_id);

        // Try to remove blockquotes to prevent unnecessary mentionings.
        // This functionality requires the libxml and dom extensions of PHP.
        if (stripos($text, '<blockquote') !== false && extension_loaded('libxml') && extension_loaded('dom')) {
            // Enable search.
            $search = true;

            // Load the HTML-document.
            $document = new DOMDocument();
            libxml_use_internal_errors(true);
            $document->loadHTML($text);
            libxml_clear_errors();

            // A search will performed multiple times because otherwise nested
            // blockquotes caused by multiple quotes can not get removed correctly.
            do {
                // Look for blockquotes inside of the HTML-document.
                $elements = $document->getElementsByTagName('blockquote');

                if ($elements->length === 0) {
                    // Stop search when no blockquotes are found.
                    $search = false;
                } else {
                    // Remove the first found blockquote from the HTML-document.
                    $elements[0]->parentNode->removeChild($elements[0]);
                }
            } while ($search === true);

            // Get the cleaned-up HTML-document.
            $text = $document->saveHTML();
        }

        // Find mentioned users in the post-text.
        $matches = array();
        preg_match_all($this->regex_users, $text, $matches, PREG_SET_ORDER);

        if (!empty($matches)) {
            foreach ($matches as $match) {
                $user = get_user_by('slug', $match[1]);

                if ($user && $this->user_wants_notification($user->ID)) {
                    $this->asgarosforum->notifications->add_to_mailing_list($user->user_email);
                }
            }

            if (!empty($this->asgarosforum->notifications->mailing_list)) {
                // Set receivers-list.
                $receivers = $this->asgarosforum->notifications->mailing_list;

                // Get author-username.
                $author_name = $this->asgarosforum->getUsername($post->author_id);

                // Get post-link.
                $post_link = $this->asgarosforum->rewrite->get_post_link($post_id, $topic->id);

                // Prepare message-content.
                $message_content  = wpautop(stripslashes($post->text));
                $message_content .= $this->asgarosforum->uploads->show_uploaded_files($post->id, $post->uploads);

                // Create mail content.
                $replacements = array(
                    '###AUTHOR###'  => $author_name,
                    '###LINK###'    => '<a href="'.$post_link.'">'.$post_link.'</a>',
                    '###TITLE###'   => esc_html(stripslashes($topic->name)),
                    '###CONTENT###' => $message_content,
                );

                $notification_subject = $this->asgarosforum->options['mail_template_mentioned_subject'];
                $notification_message = $this->asgarosforum->options['mail_template_mentioned_message'];
                $notification_message = apply_filters('asgarosforum_filter_notify_mentioned_user_message', $notification_message, $replacements);

                // Send the notifications.
                $this->asgarosforum->notifications->send_notifications($this->asgarosforum->notifications->mailing_list, $notification_subject, $notification_message, $replacements);
            }
        }

        // Return all receivers.
        return $receivers;
    }
}
