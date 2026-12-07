<?php

if (!defined('ABSPATH')) {
    exit;
}

class AsgarosForumReactions {
    private $asgarosforum   = null;
    private $reactions_list   = array();
    private $post_reactions   = array();
    private $initialized      = false;
    private $ordered_keys     = array();
    private $reaction_meta    = array();
    private $picker_prefix    = '';

    public function __construct($asgarosForumObject) {
        $this->asgarosforum = $asgarosForumObject;

        add_action('rest_api_init', array($this, 'initialize_routes'));
    }

    private function ensure_initialized() {
        if (!$this->initialized) {
            $this->initialize();
        }
    }

    public function initialize() {
        $this->initialized    = true;
        $this->reactions_list = array();
        // Stable ASCII keys preserve existing votes and work with any database charset.
        $emojis = array(
            'up' => array('👍', __('Thumbs up', 'asgaros-forum')),
            'down' => array('👎', __('Thumbs down', 'asgaros-forum')),
            'heart' => array('❤️', __('Heart', 'asgaros-forum')),
            'laugh' => array('😂', __('Laugh', 'asgaros-forum')),
            'celebrate' => array('🎉', __('Celebrate', 'asgaros-forum')),
            'surprised' => array('😮', __('Surprised', 'asgaros-forum')),
            'sad' => array('😢', __('Sad', 'asgaros-forum')),
            'thinking' => array('🤔', __('Thinking', 'asgaros-forum')),
            'fire' => array('🔥', __('Fire', 'asgaros-forum')),
            'eyes' => array('👀', __('Eyes', 'asgaros-forum')),
            'clap' => array('👏', __('Clap', 'asgaros-forum')),
            'hundred' => array('💯', __('Hundred', 'asgaros-forum')),
            'grin' => array('😆', __('Grinning squinting face', 'asgaros-forum')),
            'sob' => array('😭', __('Loudly crying face', 'asgaros-forum')),
            'diamond' => array('💎', __('Gem stone', 'asgaros-forum')),
            'speak' => array('🗣️', __('Speaking head', 'asgaros-forum')),
            'vote' => array('🗳️', __('Ballot box', 'asgaros-forum')),
            'check' => array('✅', __('Check mark button', 'asgaros-forum')),
            'cross' => array('❌', __('Cross mark', 'asgaros-forum')),
            'angry' => array('😡', __('Angry face', 'asgaros-forum')),
            'skull' => array('💀', __('Skull', 'asgaros-forum')),
        );
        foreach ($emojis as $key => $emoji) {
            $this->reactions_list[$key] = array('emoji' => $emoji[0], 'screen_reader_text' => $emoji[1]);
        }

        if ($this->asgarosforum->options['enable_reactions']) {
            // Allow filtering of reactions.
            $this->reactions_list = apply_filters('asgarosforum_reactions', $this->reactions_list);

            // Keep flags out of both the picker and accepted reactions, including
            // country pairs and subdivision/ZWJ sequences added by extensions.
            $this->reactions_list = array_filter($this->reactions_list, function($reaction) {
                return empty($reaction['emoji']) || !preg_match(
                    '/[\x{26F3}\x{1F1E6}-\x{1F1FF}\x{1F38C}\x{1F3C1}\x{1F3F3}\x{1F3F4}\x{1F6A9}]/u',
                    $reaction['emoji']
                );
            });
        }

        // Precompute ordered keys and static escaped markup fragments once instead of per post.
        $this->ordered_keys  = array();
        $this->reaction_meta = array();
        foreach (array_unique(array_merge(array('down', 'up'), array_keys($this->reactions_list))) as $key) {
            if (!isset($this->reactions_list[$key])) {
                continue;
            }
            $this->ordered_keys[]      = $key;
            $reaction                  = $this->reactions_list[$key];
            $is_vote                   = ($key === 'up' || $key === 'down');
            $this->reaction_meta[$key] = array(
                'is_vote'   => $is_vote,
                'key_attr'  => esc_attr($key),
                'text'      => $reaction['screen_reader_text'],
                'text_attr' => esc_attr($reaction['screen_reader_text']),
                'icon_html' => $is_vote ? '<i aria-hidden="true" class="fas fa-thumbs-'.esc_attr($key).'"></i>' : $this->reaction_icon($reaction),
                'raw_icon'  => $this->reaction_icon($reaction),
            );
        }
        $add_label           = esc_attr__('Add reaction', 'asgaros-forum');
        $choose_label        = esc_attr__('Choose a reaction', 'asgaros-forum');
        $this->picker_prefix = '<details class="reaction-picker"><summary aria-label="'.$add_label.'" title="'.$add_label.'"><span aria-hidden="true">+</span></summary><div class="reaction-picker-options" role="group" aria-label="'.$choose_label.'">';
    }

    public function prepare() {
        if ($this->asgarosforum->options['enable_reactions']) {
            // Load the reactions for the current topic.
            $this->load_reactions($this->asgarosforum->current_topic);
        }
    }

    // Loads all reactions for a specific batch of post IDs (indexed PK lookup, no join).
    public function load_reactions_for_posts(array $post_ids) {
        $this->post_reactions = array();
        $ids                  = array();
        foreach ($post_ids as $pid) {
            $pid = (int) $pid;
            if ($pid > 0) {
                $ids[$pid] = $pid;
            }
        }

        if (empty($ids)) {
            return;
        }

        $reactions = $this->asgarosforum->db->get_results(
            "SELECT post_id, user_id, reaction FROM {$this->asgarosforum->tables->reactions} WHERE post_id IN (".implode(',', $ids).');'
        );

        $user_ids = array();
        if (!empty($reactions)) {
            foreach ($reactions as $reaction) {
                $this->post_reactions[$reaction->post_id][$reaction->reaction][] = $reaction->user_id;
                $uid                                                             = (int) $reaction->user_id;
                if ($uid > 0) {
                    $user_ids[$uid] = $uid;
                }
            }
        }

        if (!empty($user_ids) && $this->asgarosforum->options['reactions_show_names']) {
            $this->asgarosforum->prime_plain_usernames(array_values($user_ids));
        }
    }

    // Loads all reactions for the given topic.
    public function load_reactions($topic_id) {
        if ($topic_id) {
            $this->post_reactions = array();

            $reactions = $this->asgarosforum->db->get_results(
                $this->asgarosforum->db->prepare(
                    "SELECT r.post_id, r.user_id, r.reaction FROM {$this->asgarosforum->tables->reactions} AS r INNER JOIN {$this->asgarosforum->tables->posts} AS p ON p.id = r.post_id WHERE p.parent_id = %d;",
                    $topic_id
                )
            );

            $user_ids = array();
            foreach ($reactions as $reaction) {
                $this->post_reactions[$reaction->post_id][$reaction->reaction][] = $reaction->user_id;
                $uid                                                             = (int) $reaction->user_id;
                if ($uid > 0) {
                    $user_ids[$uid] = $uid;
                }
            }

            if (!empty($user_ids) && $this->asgarosforum->options['reactions_show_names']) {
                $this->asgarosforum->prime_plain_usernames(array_values($user_ids));
            }
        }
    }

    private $routes_registered = false;

    public function initialize_routes() {
        if ($this->routes_registered) {
            return;
        }
        $this->routes_registered = true;
        if ($this->asgarosforum->options['enable_reactions']) {
            register_rest_route(
                'asgaros-forum/v1',
                '/reaction/(?P<post_id>\d+)/(?P<reaction>[a-zA-Z0-9-]+)',
                array(
                    'methods'             => 'POST',
                    'callback'            => array($this, 'reaction_callback'),
                    'permission_callback' => 'is_user_logged_in',
                )
            );
        }
    }

    public function reaction_callback($data) {
        // Build response-array.
        $response           = array();
        $response['status'] = false;

        // Ensure user is logged-in.
        if (is_user_logged_in()) {
			$post_id = absint($data['post_id']);

            // Load post + topic + forum access context in 1 single PK join (skipping correlated author_posts count).
            $ctx = $this->asgarosforum->db->get_row(
                $this->asgarosforum->db->prepare(
                    "SELECT p.id, p.parent_id, p.author_id,
                            t.parent_id AS forum_id, t.approved AS topic_approved, t.author_id AS topic_author_id,
                            f.parent_id AS category_id, f.forum_status
                     FROM {$this->asgarosforum->tables->posts} AS p
                     INNER JOIN {$this->asgarosforum->tables->topics} AS t ON t.id = p.parent_id
                     INNER JOIN {$this->asgarosforum->tables->forums} AS f ON f.id = t.parent_id
                     WHERE p.id = %d;",
                    $post_id
                )
            );

            // Apply the same access checks as the forum before returning reaction names.
            if ($ctx && $this->can_react_context($ctx)) {
                $this->ensure_initialized();
                // Change reaction using the already-validated context.
                $response['status'] = $this->reaction_change($post_id, get_current_user_id(), $data['reaction'], $ctx->author_id, $ctx);
                if ($response['status'] && class_exists('AsgarosForumEdgeCache')) {
                    AsgarosForumEdgeCache::bump_global('reactions');
                    AsgarosForumEdgeCache::bump_user(get_current_user_id());
                }

                // Load reactions for only this post.
                $this->load_reactions_for_posts(array($post_id));

                // Build updated reactions for posts.
                $response['data']['reactions'] = $this->render_reactions($post_id, $ctx->author_id);
                $response['data']['summary']   = ($this->asgarosforum->options['reactions_show_names']) ? $this->render_reactions_summary($post_id) : '';
            }
        }

        return new WP_REST_Response($response, 200);
    }

    private function can_react_context($ctx) {
        $user_id = get_current_user_id();
        if (!$this->asgarosforum->options['enable_reactions'] || !$user_id || $this->asgarosforum->permissions->isBanned($user_id)) {
            return false;
        }
        if (!$this->asgarosforum->permissions->can_access_category($user_id, $ctx->category_id)
            || !AsgarosForumUserGroups::canUserAccessForumCategory($user_id, $ctx->category_id)
            || !apply_filters('asgarosforum_filter_check_access', true, $ctx->category_id)) {
            return false;
        }
        if (!$this->asgarosforum->permissions->isModerator($user_id)) {
            if (!$ctx->topic_approved) {
                return false;
            }
            if ($ctx->forum_status === 'private' && $ctx->topic_author_id != $user_id) {
                return false;
            }
        }
        return true;
    }

    // Renders reactions-area if the reactions-functionality is enabled.
    public function render_reactions_area($post_id, $author_id) {
        if ($this->asgarosforum->options['enable_reactions']) {
            echo '<div class="post-reactions">';
            echo $this->render_reactions($post_id, $author_id);
            echo '</div>';
        }
    }

    // Reaction access must also be enforced on direct REST requests.
    private function can_react($post) {
        $user_id = get_current_user_id();
        if (!$this->asgarosforum->options['enable_reactions'] || !$user_id || $this->asgarosforum->permissions->isBanned($user_id)) {
            return false;
        }
        $topic = $this->asgarosforum->content->get_topic($post->parent_id);
        $forum = $topic ? $this->asgarosforum->content->get_forum($topic->parent_id) : false;
        if (!$forum || !$this->asgarosforum->permissions->can_access_category($user_id, $forum->parent_id)
            || !AsgarosForumUserGroups::canUserAccessForumCategory($user_id, $forum->parent_id)
            || !apply_filters('asgarosforum_filter_check_access', true, $forum->parent_id)) {
            return false;
        }
        if (!$this->asgarosforum->permissions->isModerator($user_id)) {
            if (!$topic->approved) {
                return false;
            }
            if ($this->asgarosforum->private->is_private_forum($forum->id) && $topic->author_id != $user_id) {
                return false;
            }
        }
        return true;
    }

    private function reaction_icon($reaction) {
        if (isset($reaction['emoji'])) {
            return '<span class="reaction-emoji wp-exclude-emoji" aria-hidden="true">'.esc_html($reaction['emoji']).'</span>';
        }
        // Preserve the existing asgarosforum_reactions filter for icon-based extensions.
        return '<i aria-hidden="true" class="'.esc_attr(isset($reaction['icon']) ? $reaction['icon'] : '').'"></i>';
    }

    public function render_reactions($post_id, $author_id) {
        $this->ensure_initialized();
        $output      = '';
        $votes       = '';
        $current_uid = get_current_user_id();
        $pid_attr    = absint($post_id);
        $post_map    = isset($this->post_reactions[$post_id]) ? $this->post_reactions[$post_id] : array();
        // Rendering already occurs inside an authorized topic; REST checks access separately.
        $can_react = ($current_uid > 0) && !$this->asgarosforum->permissions->isBanned($current_uid);
        foreach ($this->ordered_keys as $key) {
            $meta    = $this->reaction_meta[$key];
            $users   = isset($post_map[$key]) ? $post_map[$key] : array();
            $is_vote = $meta['is_vote'];
            if (!$users && !$is_vote) {
                continue;
            }
            $cnt        = count($users);
            $cnt_i18n   = ($cnt < 1000) ? (string) $cnt : number_format_i18n($cnt);
            $active     = ($current_uid > 0 && $cnt > 0) && in_array($current_uid, $users);
            $label_attr = esc_attr($meta['text'].' ('.$cnt_i18n.')');
            $attributes = ' class="reaction-pill'.($is_vote ? ' reaction-vote reaction-'.$key : '').($active ? ' reaction-active' : '').'" aria-label="'.$label_attr.'" title="'.$label_attr.'"';
            if ($can_react) {
                $item = '<button type="button"'.$attributes.' aria-pressed="'.($active ? 'true' : 'false').'" data-post-id="'.$pid_attr.'" data-reaction="'.$meta['key_attr'].'">'.$meta['icon_html'].'<span class="reaction-count">'.$cnt_i18n.'</span></button>';
            } else {
                $item = '<span'.$attributes.'>'.$meta['icon_html'].'<span class="reaction-count">'.$cnt_i18n.'</span></span>';
            }
            if ($is_vote) {
                $votes .= $item;
            } else {
                $output .= $item;
            }
        }
        $other_reactions = $output;
        $output          = $votes;
        if ($can_react) {
            $output .= $this->picker_prefix;
            foreach ($this->ordered_keys as $key) {
                $meta = $this->reaction_meta[$key];
                if ($meta['is_vote']) {
                    continue;
                }
                $pressed = (!empty($post_map[$key]) && in_array($current_uid, $post_map[$key])) ? 'true' : 'false';
                $output .= '<button type="button" data-post-id="'.$pid_attr.'" data-reaction="'.$meta['key_attr'].'" aria-pressed="'.$pressed.'" title="'.$meta['text_attr'].'" aria-label="'.$meta['text_attr'].'">'.$meta['raw_icon'].'</button>';
            }
            $output .= '</div></details>';
        }
        $output .= $other_reactions;
        if ($can_react) {
            $output .= '<span class="reaction-feedback" role="status" aria-live="polite"></span>';
        }
        return $output;
    }

    // Renders reactions-summary-area if the reactions-functionality is enabled.
    public function render_reactions_summary_area($post_id) {
        if ($this->asgarosforum->options['enable_reactions'] && $this->asgarosforum->options['reactions_show_names']) {
            echo '<div class="post-reactions-summary">';
            echo $this->render_reactions_summary($post_id);
            echo '</div>';
        }
    }

    // Renders a summary of given reactions.
    public function render_reactions_summary($post_id) {
        $this->ensure_initialized();
        $output = '';

        if (empty($this->post_reactions[$post_id])) {
            return '';
        }

        // Build arrays with names.
        $reaction_names         = array();
        $reaction_names_grouped = array();

        foreach ($this->reactions_list as $key => $reaction) {
            if (!empty($this->post_reactions[$post_id][$key])) {
                $reaction_names_grouped[$key] = array();

                foreach ($this->post_reactions[$post_id][$key] as $userId) {
                    if (!isset($reaction_names[$userId])) {
                        $reaction_names[$userId] = esc_html($this->asgarosforum->get_plain_username($userId));
                    }
                    $reaction_names_grouped[$key][] = $reaction_names[$userId];
                }
            }
        }

        $reaction_names = array_values($reaction_names);

        // Render summary and details.
        if (!empty($reaction_names)) {
            $output .= '<div class="reaction-names">';

            if (count($reaction_names) === 1) {
                $output .= sprintf(__('%s has reacted to this post.', 'asgaros-forum'), $reaction_names[0]);
            } else if (count($reaction_names) === 2) {
                $output .= sprintf(__('%1$s and %2$s have reacted to this post.', 'asgaros-forum'), $reaction_names[0], $reaction_names[1]);
            } else if (count($reaction_names) === 3) {
                $output .= sprintf(__('%1$s, %2$s and %3$s have reacted to this post.', 'asgaros-forum'), $reaction_names[0], $reaction_names[1], $reaction_names[2]);
            } else {
                $output .= sprintf(__('%1$s, %2$s and %3$s other users have reacted to this post.', 'asgaros-forum'), $reaction_names[0], $reaction_names[1], count($reaction_names) - 2);
            }

            $output .= '</div>';

            // Render details-container.
            $output .= '<div class="temporary-modal-container">';
            $output .= '<div class="asgarosforum-reaction-details">';

            foreach ($reaction_names_grouped as $reaction_name => $reaction_users) {
                foreach ($reaction_users as $reaction_user) {
                    $output .= '<span>'.$this->reaction_icon($this->reactions_list[$reaction_name]).' '.$reaction_user.'</span>';
                }
            }

            $output .= '</div>';
            $output .= '</div>';
        }

        return $output;
    }

    public function reaction_change($post_id, $user_id, $reaction, $author_id, $validated_post = null) {
        $this->ensure_initialized();

        // Check cheap conditions before hitting the database.
        if (!is_user_logged_in() || empty($reaction) || !isset($this->reactions_list[$reaction])) {
            return false;
        }

        if ($user_id != get_current_user_id()) {
            return false;
        }

        if ($validated_post !== null) {
            $post = $validated_post;
        } else {
            if ($this->asgarosforum->permissions->isBanned($user_id)) {
                return false;
            }
            $post = $this->asgarosforum->content->get_post($post_id);
            if (!$post || !$this->can_react($post)) {
                return false;
            }
        }

        // Check the exact emoji in the database, not a cached first reaction.
        $exists = $this->asgarosforum->db->get_var($this->asgarosforum->db->prepare(
            "SELECT user_id FROM {$this->asgarosforum->tables->reactions} WHERE post_id = %d AND user_id = %d AND reaction = %s",
            $post_id, $user_id, $reaction
        ));
        if ($exists !== null) {
            return $this->remove_reaction($post_id, $user_id, $reaction);
        }
        return $this->add_reaction($post_id, $user_id, $reaction, $post->author_id);
    }

    public function add_reaction($post_id, $user_id, $reaction, $author_id) {
		// Get the current time.
        $date = $this->asgarosforum->current_time();

        $result = $this->asgarosforum->db->insert($this->asgarosforum->tables->reactions, array(
			'post_id'   => $post_id,
			'user_id'   => $user_id,
			'reaction'  => $reaction,
			'author_id' => $author_id,
			'datestamp' => $date,
		), array('%d', '%d', '%s', '%d', '%s'));

        if ($result === false) {
            return false;
        }
        do_action('asgarosforum_after_add_reaction', $post_id, $user_id, $reaction);
        return true;
    }

    public function remove_reaction($post_id, $user_id, $reaction) {

        $result = $this->asgarosforum->db->delete($this->asgarosforum->tables->reactions, array(
			'post_id'  => $post_id,
			'user_id'  => $user_id,
			'reaction' => $reaction,
		), array('%d', '%d', '%s'));

        if ($result === false) {
            return false;
        }
        do_action('asgarosforum_after_remove_reaction', $post_id, $user_id, $reaction);
        return true;
    }

    // Backwards-compatible entrypoint: add this emoji without overwriting other reactions.
    public function update_reaction($post_id, $user_id, $reaction) {
        return $this->reaction_change($post_id, $user_id, $reaction, 0);
    }

    // Removes all reactions from a specific post.
    public function remove_all_reactions($post_id) {
        // Remove reactions from database.
        $this->asgarosforum->db->delete($this->asgarosforum->tables->reactions, array('post_id' => $post_id), array('%d'));

        // Remove reactions from object.
        if (isset($this->post_reactions[$post_id])) {
            unset($this->post_reactions[$post_id]);
        }
    }

    public function reaction_exists($post_id, $user_id) {
        // Cancel if user-ID is 0.
        if ($user_id === 0) {
            return false;
        }

        if (isset($this->post_reactions[$post_id])) {
            foreach ($this->post_reactions[$post_id] as $reaction => $user_ids) {
                if (in_array($user_id, $user_ids)) {
                    return $reaction;
                }
            }
        }

        return false;
    }

    public function get_reactions_received($user_id, $reaction) {
        return $this->asgarosforum->db->get_var(
            $this->asgarosforum->db->prepare(
                "SELECT COUNT(*) FROM {$this->asgarosforum->tables->reactions} WHERE author_id = %d AND reaction = %s;",
                $user_id,
                $reaction
            )
        );
    }
}
