<?php

if (!defined('ABSPATH')) {
    exit;
}

class AsgarosForumUnread {
    private $asgarosforum = null;
    private $user_id;
    public $excluded_items = array();

    public function __construct($asgarosForumObject) {
        $this->asgarosforum = $asgarosForumObject;

        add_action('asgarosforum_prepare', array($this, 'prepare_unread_status'));
        add_action('asgarosforum_prepare_markallread', array($this, 'mark_all_read'));
        add_action('asgarosforum_prepare_topic', array($this, 'mark_topic_read'));
        add_action('asgarosforum_breadcrumbs_unread', array($this, 'add_breadcrumbs'));
    }

    public function prepare_unread_status() {
        // Determine with the user ID if the user is logged in.
        $this->user_id = get_current_user_id();

        // Initialize data. For guests we use a cookie as source, otherwise use database.
        if ($this->user_id) {
            // Create database entry when it does not exist.
            if (!get_user_meta($this->user_id, 'asgarosforum_unread_cleared', true)) {
                add_user_meta($this->user_id, 'asgarosforum_unread_cleared', '1000-01-01 00:00:00');
            }

            // Get IDs of excluded topics.
            $items = get_user_meta($this->user_id, 'asgarosforum_unread_exclude', true);

            // Only add it to the exclude-list when the result is not empty because otherwise the array is converted to a string.
            if (!empty($items)) {
                $this->excluded_items = $items;
            }
        } else {
            // Create a cookie when it does not exist (skip on speculative prefetch/prerender so responses stay side-effect free).
            if (!isset($_COOKIE['asgarosforum_unread_cleared'])) {
                if (!(method_exists($this->asgarosforum, 'is_speculative_request') && $this->asgarosforum->is_speculative_request())) {
                    // There is no cookie set so basically the forum has never been visited.
                    setcookie('asgarosforum_unread_cleared', '1000-01-01 00:00:00', 2147483647, COOKIEPATH, COOKIE_DOMAIN);
                }
            }

            // Get IDs of excluded topics.
            if (isset($_COOKIE['asgarosforum_unread_exclude'])) {
                $this->excluded_items = (array) json_decode(sanitize_text_field(stripslashes($_COOKIE['asgarosforum_unread_exclude'])));

                // Remove all elements which are not integers to avoid SQL injections.
                foreach ($this->excluded_items as $key => $value) {
                    if (!is_int($key) || !is_int($value)) {
                        unset($this->excluded_items[$key]);
                    }
                }
            }
        }
    }

    public function mark_all_read() {
        if (!empty($_REQUEST['_wpnonce'])) {
            if (wp_verify_nonce(sanitize_key($_REQUEST['_wpnonce']), 'asgaros_forum_markallread')) {
                $current_time = $this->asgarosforum->current_time();

                if ($this->user_id) {
                    update_user_meta($this->user_id, 'asgarosforum_unread_cleared', $current_time);
                    delete_user_meta($this->user_id, 'asgarosforum_unread_exclude');
                    if (class_exists('AsgarosForumEdgeCache')) {
                        AsgarosForumEdgeCache::bump_user($this->user_id);
                    }
                } else {
                    setcookie('asgarosforum_unread_cleared', $current_time, 2147483647, COOKIEPATH, COOKIE_DOMAIN);
                    unset($_COOKIE['asgarosforum_unread_exclude']);
                    setcookie('asgarosforum_unread_exclude', '', time() - 3600, COOKIEPATH, COOKIE_DOMAIN);
                }
            }
        }

        // Redirect to the forum overview.
        wp_safe_redirect(html_entity_decode($this->asgarosforum->get_link('home')));
        exit;
    }

    // Marks a topic as read when an user opens it.
    public function mark_topic_read() {
        // Never mark a topic read during speculative hover prefetch/prerender; the post-activation beacon handles it.
        if (method_exists($this->asgarosforum, 'is_speculative_request') && $this->asgarosforum->is_speculative_request()) {
            return;
        }

        if ($this->asgarosforum->current_topic) {
            $this->mark_topic_read_by_id((int) $this->asgarosforum->current_topic);
        }
    }

    public function mark_topic_read_by_id($topic_id) {
        $topic_id = (int) $topic_id;
        if ($topic_id <= 0) {
            return;
        }

        $lastpost = $this->asgarosforum->get_lastpost_in_topic($topic_id);

        // Ensure that a lastpost exists. This is a required check in case a topic is empty due to problems during post-creation.
        if (!empty($lastpost)) {
            $lastpost_id = (int) $lastpost->id;
            $last_visit  = $this->get_last_visit();

            // Skip redundant write when topic is already covered by last_visit or already marked at this post ID.
            if (!empty($last_visit) && $lastpost->date < $last_visit) {
                return;
            }
            if (isset($this->excluded_items[$topic_id]) && (int) $this->excluded_items[$topic_id] >= $lastpost_id) {
                return;
            }

            $this->excluded_items[$topic_id] = $lastpost_id;
            $this->forum_unread_map          = null;
            $this->forum_unread_loaded_all   = false;
            $this->forum_unread_checked      = array();

            if ($this->user_id) {
                update_user_meta($this->user_id, 'asgarosforum_unread_exclude', $this->excluded_items);
                if (class_exists('AsgarosForumEdgeCache')) {
                    AsgarosForumEdgeCache::bump_user($this->user_id);
                }
            } else {
                setcookie('asgarosforum_unread_exclude', json_encode($this->excluded_items), 2147483647, COOKIEPATH, COOKIE_DOMAIN);
            }
        }
    }

    public function add_breadcrumbs() {
        $element_link  = $this->asgarosforum->get_link('unread');
        $element_title = __('Unread Topics', 'asgaros-forum');
        $this->asgarosforum->breadcrumbs->add_breadcrumb($element_link, $element_title);
    }

    private $last_visit_cache            = null;
    private $last_visit_ts_cache         = null;
    private $last_visit_user_id          = null;
    private $forum_unread_map            = null;
    private $forum_unread_loaded_all     = false;
    private $forum_unread_checked        = array();
    private $topic_latest_by_forum_cache = null;

    public function clear_request_caches() {
        $this->topic_latest_by_forum_cache = null;
        $this->forum_unread_map            = null;
        $this->forum_unread_loaded_all     = false;
        $this->forum_unread_checked        = array();
    }

    /**
     * Compact cache of every approved topic's latest post grouped by forum_id (ordered newest-first).
     * Each entry is [topic_id, max_post_id, max_date_mysql, max_author_id].
     * Stored in the 'content' generation namespace so every post/topic/edit/delete/move/approve write invalidates it immediately.
     */
    private function get_topic_latest_by_forum() {
        if ($this->topic_latest_by_forum_cache !== null) {
            return $this->topic_latest_by_forum_cache;
        }

        $cached = AsgarosForumCache::get('content', 'topic_latest_by_forum', $found);
        if ($found && is_array($cached)) {
            $this->topic_latest_by_forum_cache = $cached;
            return $this->topic_latest_by_forum_cache;
        }

        $rows = $this->asgarosforum->db->get_results(
            "SELECT t.id AS topic_id, t.parent_id AS forum_id, p.id AS max_id, p.date AS max_date, p.author_id AS max_author_id
             FROM {$this->asgarosforum->tables->topics} AS t
             INNER JOIN (
                 SELECT parent_id, MAX(id) AS max_id
                 FROM {$this->asgarosforum->tables->posts}
                 GROUP BY parent_id
             ) AS lp ON lp.parent_id = t.id
             INNER JOIN {$this->asgarosforum->tables->posts} AS p ON p.id = lp.max_id
             WHERE t.approved = 1
             ORDER BY lp.max_id DESC;"
        );

        $by_forum = array();
        if (!empty($rows)) {
            foreach ($rows as $row) {
                $fid              = (int) $row->forum_id;
                $by_forum[$fid][] = array(
                    (int) $row->topic_id,
                    (int) $row->max_id,
                    (string) $row->max_date,
                    (int) $row->max_author_id,
                );
            }
        }

        AsgarosForumCache::set('content', 'topic_latest_by_forum', $by_forum, 300);
        $this->topic_latest_by_forum_cache = $by_forum;

        return $this->topic_latest_by_forum_cache;
    }

    public function get_last_visit() {
        if ($this->last_visit_cache === null || $this->last_visit_user_id !== $this->user_id) {
            $this->last_visit_user_id = $this->user_id;
            if ($this->user_id) {
                $this->last_visit_cache = get_user_meta($this->user_id, 'asgarosforum_unread_cleared', true);
            } else if (isset($_COOKIE['asgarosforum_unread_cleared'])) {
                $this->last_visit_cache = sanitize_text_field($_COOKIE['asgarosforum_unread_cleared']);
            } else {
                $this->last_visit_cache = '1000-01-01 00:00:00';
            }
            $this->last_visit_ts_cache = strtotime($this->last_visit_cache);
        }

        return $this->last_visit_cache;
    }

    public function prime_forum_unread_status(array $forum_ids) {
        $this->load_forum_unread_map($forum_ids);
    }

    private function load_forum_unread_map($target_forum_ids = null) {
        if ($this->forum_unread_loaded_all) {
            return;
        }

        if ($this->forum_unread_map === null) {
            $this->forum_unread_map = array();
        }

        $target_ids = array();
        if (is_array($target_forum_ids)) {
            foreach ($target_forum_ids as $fid) {
                $fid = (int) $fid;
                if ($fid > 0 && !isset($this->forum_unread_checked[$fid])) {
                    $target_ids[$fid] = $fid;
                }
            }
            if (empty($target_ids)) {
                return;
            }
            $target_ids = array_values($target_ids);
        } else {
            $all_forums = $this->asgarosforum->get_all_forums_cached();
            foreach ($all_forums as $f) {
                $fid = (int) $f->id;
                if ($fid > 0 && !isset($this->forum_unread_checked[$fid])) {
                    $target_ids[] = $fid;
                }
            }
            $this->forum_unread_loaded_all = true;
            if (empty($target_ids)) {
                return;
            }
        }

        foreach ($target_ids as $fid) {
            $this->forum_unread_checked[$fid] = true;
        }

        $last_visit  = (string) $this->get_last_visit();
        $user_id     = (int) $this->user_id;
        $visited_ids = array();
        if (!empty($this->excluded_items) && is_array($this->excluded_items)) {
            foreach ($this->excluded_items as $tid => $pid) {
                $tid = (int) $tid;
                if ($tid > 0) {
                    $visited_ids[$tid] = (int) $pid;
                }
            }
        }

        // Fast path: evaluate all target forums from the generation-cached topic-latest index (0 SQL queries on warm Redis,
        // avoiding a full-table scan of wp_forum_posts on every /forum/ overview load).
        $by_forum                 = $this->get_topic_latest_by_forum();
        $self_authored_candidates = array(); // [topic_id => array(forum_id, min_post_id_exclusive)]

        foreach ($target_ids as $fid) {
            if (empty($by_forum[$fid])) {
                continue;
            }
            $forum_self_candidates = array();
            $marked_unread         = false;

            foreach ($by_forum[$fid] as $entry) {
                $tid           = $entry[0];
                $max_id        = $entry[1];
                $max_date      = $entry[2];
                $max_author_id = $entry[3];

                if ($max_date <= $last_visit) {
                    continue;
                }

                $visited_pid = isset($visited_ids[$tid]) ? $visited_ids[$tid] : 0;
                if ($visited_pid > 0 && $max_id <= $visited_pid) {
                    continue;
                }

                if ($user_id === 0 || $max_author_id !== $user_id) {
                    $this->forum_unread_map[$fid] = true;
                    $marked_unread                = true;
                    break;
                }

                // Latest post is by the current user; there may still be an unread post by someone else
                // in this topic with date > last_visit (and id > visited_pid if previously visited).
                $forum_self_candidates[$tid] = array($fid, $visited_pid);
            }

            if (!$marked_unread && !empty($forum_self_candidates)) {
                foreach ($forum_self_candidates as $tid => $meta) {
                    $self_authored_candidates[$tid] = $meta;
                }
            }
        }

        // Targeted indexed probe ONLY for forums not already marked unread that have self-authored latest posts.
        if (!empty($self_authored_candidates)) {
            $candidate_tids_sql = implode(',', array_keys($self_authored_candidates));
            $rows               = $this->asgarosforum->db->get_results(
                $this->asgarosforum->db->prepare(
                    "SELECT parent_id, MAX(id) AS max_other_id
                     FROM {$this->asgarosforum->tables->posts}
                     WHERE parent_id IN ({$candidate_tids_sql})
                       AND date > %s
                       AND author_id <> %d
                     GROUP BY parent_id;",
                    $last_visit,
                    $user_id
                )
            );
            if (!empty($rows)) {
                foreach ($rows as $row) {
                    $tid = (int) $row->parent_id;
                    if (isset($self_authored_candidates[$tid])) {
                        $fid         = $self_authored_candidates[$tid][0];
                        $visited_pid = $self_authored_candidates[$tid][1];
                        if ((int) $row->max_other_id > $visited_pid) {
                            $this->forum_unread_map[$fid] = true;
                        }
                    }
                }
            }
        }
    }

    public function get_status_forum($forum_id, $topic_counter) {
        // Only do the checks when there are topics available.
        if ($topic_counter) {
            // Check first if the given forum has an unread topic.
			if ($this->get_forum_unread_status($forum_id) === 'unread') {
				return 'unread';
			}

			// Also check the sub-forums of the given forum for unread topics.
			$subforums = $this->asgarosforum->get_subforums($forum_id);

			if (!empty($subforums)) {
				foreach ($subforums as $subforum) {
					if ($this->get_forum_unread_status($subforum->id) === 'unread') {
						return 'unread';
					}
				}
			}
        }

        return 'read';
    }

	// Checks if a specific forum has unread topics. It does not check sub-forums.
	public function get_forum_unread_status($forum_id) {
		// Allow overwriting forum-status.
		$overwrite_forum_status = apply_filters('asgarosforum_overwrite_forum_status', false, $forum_id);

		if ($overwrite_forum_status !== false) {
			return $overwrite_forum_status;
		}

		$fid = (int) $forum_id;
		if (!isset($this->forum_unread_checked[$fid])) {
			$this->load_forum_unread_map();
		}

		return !empty($this->forum_unread_map[$fid]) ? 'unread' : 'read';
	}

    public function get_status_topic($topic_id) {
        $lastpost = $this->asgarosforum->get_lastpost_in_topic($topic_id);

        // Set empty lastpostData for loggedin user when he is the author of the last post or when topic already read.
        if ($lastpost) {
            return $this->get_status_post($lastpost->id, $lastpost->author_id, $lastpost->date, $topic_id);
        }

        return 'unread';
    }

    public function get_status_post($post_id, $post_author, $post_date, $topic_id) {
        // If post has been written before last read-marker: read
        $this->get_last_visit();
        $date_post = strtotime($post_date);

        if ($date_post < $this->last_visit_ts_cache) {
            return 'read';
        }

        // If post has been written from visitor: read
        if ($this->user_id && $post_author == $this->user_id) {
            return 'read';
        }

        // If the same or a newer post in this topic has already been read: read
        if (isset($this->excluded_items[$topic_id]) && $this->excluded_items[$topic_id] >= $post_id) {
            return 'read';
        }

        // In all other cases the post has not been read yet.
        return 'unread';
    }

    public function show_unread_controls() {
        echo '<div id="read-unread">';
            echo '<span class="indicator unread"></span>';
            echo '<span class="indicator-label">'.esc_html__('New posts', 'asgaros-forum').'</span>';
            echo '<span class="indicator read"></span>';
            echo '<span class="indicator-label">'.esc_html__('Nothing new', 'asgaros-forum').'</span>';

            echo '<span class="indicator-label">';
                echo '<span class="fas fa-check"></span>';
                echo '<a href="'.esc_url($this->asgarosforum->get_link('markallread', false, array('_wpnonce' => wp_create_nonce('asgaros_forum_markallread')))).'">'.esc_html__('Mark All Read', 'asgaros-forum').'</a>';
            echo '</span>';

            echo '<span class="indicator-label">';
                echo '<span class="fas fa-history"></span>';
                echo '<a href="'.esc_url($this->asgarosforum->get_link('unread')).'">'.esc_html__('Show Unread Topics', 'asgaros-forum').'</a>';
            echo '</span>';

            echo '<div class="clear"></div>';
        echo '</div>';
    }

    public function show_unread_menu() {
        echo '<div class="forum-menu">';
            echo '<a class="button button-normal" href="'.esc_url($this->asgarosforum->get_link('markallread', false, array('_wpnonce' => wp_create_nonce('asgaros_forum_markallread')))).'">';
                echo '<span class="menu-icon fas fa-check"></span>';
                echo esc_html__('Mark All Read', 'asgaros-forum');
            echo '</a>';
        echo '</div>';
    }

    // Renders a view with all unread topics (loads only 2 ints per candidate topic and full metadata only for the 50 displayed rows).
    public function show_unread_topics() {
        $ids_categories = $this->asgarosforum->content->get_categories_ids();
        $candidate_rows = array();

        if (!empty($ids_categories)) {
            $ids_categories_sql = implode(',', $ids_categories);
            $last_visit         = $this->get_last_visit();
            if ($this->asgarosforum->permissions->isModerator('current')) {
                $privacy_sql = '';
            } elseif (get_current_user_id() === 0) {
                $privacy_sql = " AND f.forum_status <> 'private'";
            } else {
                $privacy_sql = $this->asgarosforum->db->prepare(" AND (f.forum_status <> 'private' OR (f.forum_status = 'private' AND t.author_id = %d))", get_current_user_id());
            }

            $candidate_rows = $this->asgarosforum->db->get_results(
                $this->asgarosforum->db->prepare(
                    "SELECT p.parent_id AS topic_id, MAX(p.id) AS max_id
                     FROM {$this->asgarosforum->tables->posts} AS p
                     INNER JOIN {$this->asgarosforum->tables->topics} AS t ON t.id = p.parent_id
                     INNER JOIN {$this->asgarosforum->tables->forums} AS f ON f.id = t.parent_id
                     WHERE f.parent_id IN ({$ids_categories_sql}) AND p.date > %s AND t.approved = 1{$privacy_sql}
                     GROUP BY p.parent_id
                     ORDER BY MAX(p.id) DESC;",
                    $last_visit
                )
            );
        }

        $unread_ids = array();
        if (!empty($candidate_rows)) {
            foreach ($candidate_rows as $row) {
                $tid = (int) $row->topic_id;
                if (!empty($this->excluded_items) && isset($this->excluded_items[$tid]) && (int) $row->max_id <= (int) $this->excluded_items[$tid]) {
                    continue;
                }
                $unread_ids[] = $tid;
            }
        }

        $unread_topics_counter = count($unread_ids);

        // Render pagination.
        $pagination_rendering = $this->asgarosforum->pagination->renderPagination('unread', false, $unread_topics_counter);

        echo '<div class="pages-and-menu">';
            echo $pagination_rendering;
            $this->show_unread_menu();
            echo '<div class="clear"></div>';
        echo '</div>';

        echo '<div class="title-element"></div>';
        echo '<div class="content-container">';

        if ($unread_topics_counter > 0) {
            $page_elements = 50;
            $page_start    = $this->asgarosforum->current_page * $page_elements;
            $page_ids      = array_slice($unread_ids, $page_start, $page_elements);
            $data_sliced   = array();

            if (!empty($page_ids)) {
                $rows = $this->asgarosforum->db->get_results(
                    "SELECT t.id AS topic_id, t.name AS topic_name, t.slug AS topic_slug, t.sticky, t.closed, f.id AS forum_id, f.name AS forum_name, f.slug AS forum_slug
                     FROM {$this->asgarosforum->tables->topics} AS t
                     INNER JOIN {$this->asgarosforum->tables->forums} AS f ON f.id = t.parent_id
                     WHERE t.id IN (".implode(',', $page_ids).');'
                );
                $by_tid = array();
                if (!empty($rows)) {
                    foreach ($rows as $r) {
                        $by_tid[(int) $r->topic_id] = $r;
                    }
                }
                foreach ($page_ids as $tid) {
                    if (isset($by_tid[$tid])) {
                        $data_sliced[] = $by_tid[$tid];
                    }
                }
            }

            // Batch-prime flags, slugs, polls, first unread posts (id/parent_id/date only), and post pages!
            $topic_ids      = array();
            $topic_slugs    = array();
            $forum_slugs    = array();
            $unvisited_ids  = array();
            $visited_conds  = array();

            foreach ($data_sliced as $topic) {
                $tid         = (int) $topic->topic_id;
                $topic_ids[] = $tid;
                $this->asgarosforum->prime_topic_state($tid, $topic->sticky, $topic->closed);
                if (!empty($topic->topic_slug)) {
                    $topic_slugs[$tid] = $topic->topic_slug;
                }
                if (!empty($topic->forum_slug)) {
                    $forum_slugs[(int) $topic->forum_id] = $topic->forum_slug;
                }
                if (isset($this->excluded_items[$tid])) {
                    $visited_conds[] = '(parent_id = '.$tid.' AND id > '.((int) $this->excluded_items[$tid]).')';
                } else {
                    $unvisited_ids[] = $tid;
                }
            }

            $this->asgarosforum->rewrite->prime_slug_cache('topic', $topic_slugs);
            $this->asgarosforum->rewrite->prime_slug_cache('forum', $forum_slugs);
            $this->asgarosforum->polls->prime_has_poll($topic_ids);

            $first_post_ids = array();
            if (!empty($unvisited_ids)) {
                $rows = $this->asgarosforum->db->get_results(
                    $this->asgarosforum->db->prepare(
                        "SELECT parent_id, MIN(id) AS first_id FROM {$this->asgarosforum->tables->posts} WHERE parent_id IN (".implode(',', $unvisited_ids).') AND date > %s GROUP BY parent_id;',
                        $this->get_last_visit()
                    )
                );
                if (!empty($rows)) {
                    foreach ($rows as $r) {
                        $first_post_ids[(int) $r->parent_id] = (int) $r->first_id;
                    }
                }
            }
            if (!empty($visited_conds)) {
                $rows = $this->asgarosforum->db->get_results(
                    "SELECT parent_id, MIN(id) AS first_id FROM {$this->asgarosforum->tables->posts} WHERE ".implode(' OR ', $visited_conds).' GROUP BY parent_id;'
                );
                if (!empty($rows)) {
                    foreach ($rows as $r) {
                        $first_post_ids[(int) $r->parent_id] = (int) $r->first_id;
                    }
                }
            }

            $first_unread_by_topic = array();
            $post_to_topic_map     = array();
            if (!empty($first_post_ids)) {
                $post_rows = $this->asgarosforum->db->get_results(
                    "SELECT id, parent_id, date FROM {$this->asgarosforum->tables->posts} WHERE id IN (".implode(',', array_values($first_post_ids)).');'
                );
                if (!empty($post_rows)) {
                    foreach ($post_rows as $pr) {
                        $first_unread_by_topic[(int) $pr->parent_id] = $pr;
                        $post_to_topic_map[(int) $pr->id]            = (int) $pr->parent_id;
                    }
                }
            }

            $this->asgarosforum->rewrite->prime_post_positions($post_to_topic_map);

            foreach ($data_sliced as $topic) {
                $topic_title = esc_html(stripslashes($topic->topic_name));
                $tid         = (int) $topic->topic_id;

                echo '<div class="content-element unread-topic topic-normal">';
                    echo '<div class="topic-status far fa-comments unread"></div>';
                    echo '<div class="topic-name">';
                        $first_unread_post = isset($first_unread_by_topic[$tid]) ? $first_unread_by_topic[$tid] : $this->asgarosforum->content->get_first_unread_post($tid);
                        $link              = $this->asgarosforum->rewrite->get_post_link($first_unread_post->id, $first_unread_post->parent_id);
                        $human_time_diff   = $this->asgarosforum->get_activity_timestamp($first_unread_post->date);

                        if ($this->asgarosforum->is_topic_sticky($topic->topic_id)) {
                            echo '<span class="topic-icon fas fa-thumbtack"></span>';
                        }

                        if ($this->asgarosforum->is_topic_closed($topic->topic_id)) {
                            echo '<span class="topic-icon fas fa-lock"></span>';
                        }

                        if ($this->asgarosforum->polls->has_poll($topic->topic_id)) {
                            echo '<span class="topic-icon fas fa-poll-h"></span>';
                        }

                        echo '<a href="'.esc_url($link).'" title="'.esc_attr($topic_title).'">'.esc_html($topic_title).'</a>';

                        echo '<small>';
                        echo esc_html__('In', 'asgaros-forum').'&nbsp;';
                        echo '<a href="'.esc_url($this->asgarosforum->rewrite->get_link('forum', $topic->forum_id)).'">';
                        echo esc_html(stripslashes($topic->forum_name));
                        echo '</a>';
                        echo '&nbsp;&middot;&nbsp;';
                        echo '<i class="unread-time">'.esc_html($human_time_diff).'</i>';
                        echo '</small>';
                    echo '</div>';
                echo '</div>';
            }
        } else {
            $this->asgarosforum->render_notice(__('There are no unread topics.', 'asgaros-forum'));
        }

        echo '</div>';

        echo '<div class="pages-and-menu">';
            echo $pagination_rendering;
            $this->show_unread_menu();
            echo '<div class="clear"></div>';
        echo '</div>';
    }

    // Get all unread topics.
    public function get_unread_topics() {
        // Get accessible categories first.
        $ids_categories = $this->asgarosforum->content->get_categories_ids();

        // Load potential unread topics.
        $unread_topics = array();

        if (!empty($ids_categories)) {
            $ids_categories = implode(',', $ids_categories);
            $last_visit     = $this->get_last_visit();

			if ($this->asgarosforum->permissions->isModerator('current')) {
				// Full data if the user is at least a moderator.
            	$unread_topics = $this->asgarosforum->db->get_results(
                    $this->asgarosforum->db->prepare(
                        "SELECT MAX(p.id) AS max_id, t.id AS topic_id, t.name AS topic_name, t.slug AS topic_slug, t.sticky, t.closed, f.id AS forum_id, f.name AS forum_name, f.slug AS forum_slug
                         FROM {$this->asgarosforum->tables->posts} AS p
                         INNER JOIN {$this->asgarosforum->tables->topics} AS t ON (t.id = p.parent_id)
                         INNER JOIN {$this->asgarosforum->tables->forums} AS f ON (f.id = t.parent_id)
                         WHERE f.parent_id IN ({$ids_categories}) AND p.date > %s AND t.approved = 1
                         GROUP BY p.parent_id, t.id, t.name, t.slug, t.sticky, t.closed, f.id, f.name, f.slug
                         ORDER BY MAX(p.id) DESC;",
                        $last_visit
                    )
                );
			} elseif (get_current_user_id() === 0) {
				// Hide topics of private forums from guests.
				$unread_topics = $this->asgarosforum->db->get_results(
                    $this->asgarosforum->db->prepare(
                        "SELECT MAX(p.id) AS max_id, t.id AS topic_id, t.name AS topic_name, t.slug AS topic_slug, t.sticky, t.closed, f.id AS forum_id, f.name AS forum_name, f.slug AS forum_slug
                         FROM {$this->asgarosforum->tables->posts} AS p
                         INNER JOIN {$this->asgarosforum->tables->topics} AS t ON (t.id = p.parent_id)
                         INNER JOIN {$this->asgarosforum->tables->forums} AS f ON (f.id = t.parent_id)
                         WHERE f.parent_id IN ({$ids_categories}) AND p.date > %s AND t.approved = 1 AND f.forum_status <> 'private'
                         GROUP BY p.parent_id, t.id, t.name, t.slug, t.sticky, t.closed, f.id, f.name, f.slug
                         ORDER BY MAX(p.id) DESC;",
                        $last_visit
                    )
                );
			} else {
				// For everyone else only include data from topics of private forums if they got created by the current user.
				$unread_topics = $this->asgarosforum->db->get_results(
                    $this->asgarosforum->db->prepare(
                        "SELECT MAX(p.id) AS max_id, t.id AS topic_id, t.name AS topic_name, t.slug AS topic_slug, t.sticky, t.closed, f.id AS forum_id, f.name AS forum_name, f.slug AS forum_slug
                         FROM {$this->asgarosforum->tables->posts} AS p
                         INNER JOIN {$this->asgarosforum->tables->topics} AS t ON (t.id = p.parent_id)
                         INNER JOIN {$this->asgarosforum->tables->forums} AS f ON (f.id = t.parent_id)
                         WHERE f.parent_id IN ({$ids_categories}) AND p.date > %s AND t.approved = 1 AND (f.forum_status <> 'private' OR (f.forum_status = 'private' AND t.author_id = %d))
                         GROUP BY p.parent_id, t.id, t.name, t.slug, t.sticky, t.closed, f.id, f.name, f.slug
                         ORDER BY MAX(p.id) DESC;",
                        $last_visit,
                        get_current_user_id()
                    )
                );
			}
        }

        // Remove read topics from that list.
        if (!empty($unread_topics) && !empty($this->excluded_items)) {
            foreach ($unread_topics as $key => $topic) {
                if (isset($this->excluded_items[$topic->topic_id]) && $topic->max_id <= $this->excluded_items[$topic->topic_id]) {
                    unset($unread_topics[$key]);
                }
            }
        }

        return $unread_topics;
    }
}
