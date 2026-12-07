<?php

if (!defined('ABSPATH')) {
    exit;
}

class AsgarosForumContent {
    private $asgarosforum         = null;
    private static $taxonomy_name = 'asgarosforum-category';
    private $categories_cache     = array();
    private $first_post_cache     = array();
    private $action               = false;
    private $data_subject;
    private $data_content;

    public function __construct($asgarosForumObject) {
		$this->asgarosforum = $asgarosForumObject;

        add_action('init', array($this, 'initialize'));

        // Keep per-request category cache coherent with term/meta mutations.
        add_action('updated_term_meta', array($this, 'clear_categories_cache'));
        add_action('added_term_meta', array($this, 'clear_categories_cache'));
        add_action('deleted_term_meta', array($this, 'clear_categories_cache'));
        add_action('created_term', array($this, 'clear_categories_cache'));
        add_action('edited_term', array($this, 'clear_categories_cache'));
        add_action('delete_term', array($this, 'clear_categories_cache'));
    }

    public function clear_categories_cache() {
        $this->categories_cache = array();
    }

    public function clear_first_post_cache($topic_id = 0) {
        if ($topic_id) {
            unset($this->first_post_cache[(int) $topic_id]);
        } else {
            $this->first_post_cache = array();
        }
    }

    public function initialize() {
        self::initialize_taxonomy();
    }

    public static function initialize_taxonomy() {
        // Register the taxonomies.
        register_taxonomy(
			self::$taxonomy_name,
			null,
			array(
				'public'  => false,
				'rewrite' => false,
			)
		);
    }

    public function do_insertion() {
        if ($this->prepare_execution()) {
            $this->insert_data();
        }
    }

    private function get_action() {
        // If no action is set, try to determine one.
        if (!$this->action && !empty($_POST['submit_action']) && ($_POST['submit_action'] === 'add_topic' || $_POST['submit_action'] === 'add_post' || $_POST['submit_action'] === 'edit_post')) {
            $this->action = sanitize_key($_POST['submit_action']);
        }

        return $this->action;
    }

    private function set_data() {
        if (isset($_POST['subject'])) {
            $this->data_subject = apply_filters('asgarosforum_filter_subject_before_insert', sanitize_text_field($_POST['subject']));
        }

        if (isset($_POST['message'])) {
            $this->data_content = apply_filters('asgarosforum_filter_content_before_insert', wp_kses_post($_POST['message']));
        }
    }

    private function prepare_execution() {
        // Cancel if there is already an error.
        if (!empty($this->asgarosforum->error)) {
            return false;
        }

        // Cancel if the current user is not logged-in and guest postings are disabled.
        if (!is_user_logged_in() && !$this->asgarosforum->options['allow_guest_postings']) {
            $this->asgarosforum->error = __('You are not allowed to do this.', 'asgaros-forum');
            return false;
        }

        // Cancel if the current user is banned.
        if ($this->asgarosforum->permissions->isBanned('current')) {
            $this->asgarosforum->error = __('You are banned!', 'asgaros-forum');
            return false;
        }

        // Cancel if parents are not set. Prevents the creation of hidden content caused by spammers.
        if (!$this->asgarosforum->parents_set) {
            $this->asgarosforum->error = __('You are not allowed to do this.', 'asgaros-forum');
            return false;
        }

        // Cancel when no action could be determined.
        if (!$this->get_action()) {
            $this->asgarosforum->error = __('You are not allowed to do this.', 'asgaros-forum');
            return false;
        }

        // Verify the corresponding nonce.
        if (empty($_REQUEST['_wpnonce']) || !wp_verify_nonce(sanitize_key($_REQUEST['_wpnonce']), 'asgaros_forum_'.$this->get_action())) {
            $this->asgarosforum->error = __('You are not allowed to do this.', 'asgaros-forum');
            return false;
        }

        // Set the data.
        $this->set_data();

        // Cancel if the current user is not allowed to edit that post.
        if ($this->get_action() === 'edit_post') {
            $user_id = $this->asgarosforum->permissions->currentUserID;

            if (!$this->asgarosforum->permissions->can_edit_post($user_id, $this->asgarosforum->current_post)) {
                $this->asgarosforum->error = __('You are not allowed to do this.', 'asgaros-forum');
                return false;
            }
        }

        // Cancel if the forum is closed for the current user.
        if ($this->get_action() === 'add_topic') {
            if (!$this->asgarosforum->forumIsOpen()) {
                $this->asgarosforum->error = __('You are not allowed to do this.', 'asgaros-forum');
                return false;
            }
        }

        // Cancel if the topic is closed and the user is not a moderator.
        if ($this->get_action() === 'add_post') {
            if ($this->asgarosforum->is_topic_closed($this->asgarosforum->current_topic) && !$this->asgarosforum->permissions->isModerator('current')) {
                $this->asgarosforum->error = __('You are not allowed to do this.', 'asgaros-forum');
                return false;
            }
        }

        // Cancel if subject is empty.
        if (($this->get_action() === 'add_topic' || ($this->get_action() === 'edit_post' && $this->asgarosforum->is_first_post($this->asgarosforum->current_post))) && empty($this->data_subject)) {
            $this->asgarosforum->add_notice(__('You must enter a subject.', 'asgaros-forum'));
            return false;
        }

        // Ensure we have a subject.
        if (empty($this->data_subject)) {
            $this->data_subject = $this->get_topic_title($this->asgarosforum->current_topic);
        }

        // Cancel if content is empty.
        if (empty($this->data_content)) {
            $this->asgarosforum->add_notice(__('You must enter a message.', 'asgaros-forum'));
            return false;
        }

        // Cancel when the file extension of uploads are not allowed.
        if (!$this->asgarosforum->uploads->check_uploads_extension()) {
            $this->asgarosforum->add_notice(__('You are not allowed to upload files with that file extension.', 'asgaros-forum'));
            return false;
        }

        // Cancel when the file size of uploads is too big.
        if (!$this->asgarosforum->uploads->check_uploads_size()) {
            $this->asgarosforum->add_notice(__('You are not allowed to upload files with that file size.', 'asgaros-forum'));
            return false;
        }

		// Cancel when the minimum time between posts didn't pass yet.
		if ($this->get_action() === 'add_post' || $this->get_action() === 'add_topic') {
			$user_id = $this->asgarosforum->permissions->currentUserID;

            if (!$this->asgarosforum->permissions->check_minimum_time($user_id)) {
                $this->asgarosforum->add_notice(__("The minimum time between new posts didn't pass yet.", 'asgaros-forum'));
                return false;
            }
		}

        // Do custom insert validation checks.
        $custom_check = apply_filters('asgarosforum_filter_insert_custom_validation', true);
        if (!$custom_check) {
            return false;
        }

        return true;
    }

    private function insert_data() {
        $link        = '';
        $redirect    = '';
        $upload_list = $this->asgarosforum->uploads->get_upload_list();
        $author_id   = $this->asgarosforum->permissions->currentUserID;

        if ($this->get_action() === 'add_topic') {
            $add_topic = array(
                'forum'       => $this->asgarosforum->current_forum,
                'subject'     => $this->data_subject,
                'content'     => $this->data_content,
                'author'      => $author_id,
                'upload_list' => $upload_list,
                'warning'     => null,
                'error'       => null,
                'redirect'    => null,
                'add_topic'   => true,
            );

            // apply filter to change topic content
            $add_topic = apply_filters('asgarosforum_filter_before_topic_submit', $add_topic);

            // Check if add topic is being cancelled
            if ($add_topic['add_topic']) {
                // Create the topic.
                $inserted_ids = $this->insert_topic($add_topic['forum'], $add_topic['subject'], $add_topic['content'], $add_topic['author'], $add_topic['upload_list']);

                // Assign the inserted IDs.
                $this->asgarosforum->current_topic = $inserted_ids->topic_id;
                $this->asgarosforum->current_post  = $inserted_ids->post_id;

                // Upload files.
                $this->asgarosforum->uploads->upload_files($this->asgarosforum->current_post, $add_topic['upload_list']);

                // Create link (new topic's opening post is always on page 1).
                $link = html_entity_decode($this->asgarosforum->rewrite->get_post_link($this->asgarosforum->current_post, $this->asgarosforum->current_topic, 1));

                // Special instructions for un/approved topics.
                if ($this->asgarosforum->approval->is_topic_approved($this->asgarosforum->current_topic)) {
                    // Send notifications about mentionings.
                    $receivers = $this->asgarosforum->mentioning->mention_users($this->asgarosforum->current_post);

                    // Send notifications about new topic.
                    $this->asgarosforum->notifications->notify_about_new_topic($this->asgarosforum->current_topic, $receivers);

                } else {
                    // Notify siteowner about new unapproved topic.
                    $this->asgarosforum->approval->notify_about_new_unapproved_topic($this->asgarosforum->current_topic);

                    // Set link for redirection.
                    $link = $this->asgarosforum->rewrite->get_link('home', false, array('new_unapproved_topic' => 1));
                }

                $_POST['message'] = '';
                $_POST['subject'] = '';

            } else {
                $link = $this->asgarosforum->rewrite->get_link('home');
            }

            // Add error message and stop redirecting
            if ($add_topic['error']) {
                $this->asgarosforum->error = $add_topic['error'];
                return;
            }

            // Add warning and stop redirecting
            if ($add_topic['warning']) {
                $this->asgarosforum->add_notice($add_topic['warning']);
                return;
            }

            // Set redirect.
            $redirect = $add_topic['redirect'] ? $add_topic['redirect'] : $link;

        } else if ($this->get_action() === 'add_post') {

            $add_post = array(
                'topic'       => $this->asgarosforum->current_topic,
                'forum'       => $this->asgarosforum->current_forum,
                'content'     => $this->data_content,
                'author'      => $author_id,
                'upload_list' => $upload_list,
                'warning'     => null,
                'error'       => null,
                'redirect'    => null,
                'add_post'    => true,
            );

            // apply filter to change post content
            $add_post = apply_filters('asgarosforum_filter_before_post_submit', $add_post);

            // Check if add post is canceled
            if ($add_post['add_post']) {
                // Create the post.
                $this->asgarosforum->current_post = $this->insert_post($add_post['topic'], $add_post['forum'], $add_post['content'], $add_post['author'], $add_post['upload_list']);

                // Upload files.
                $this->asgarosforum->uploads->upload_files($this->asgarosforum->current_post, $add_post['upload_list']);

                // Send notifications about mentionings.
                $receivers = $this->asgarosforum->mentioning->mention_users($this->asgarosforum->current_post);

                // Send notifications about new post.
                $this->asgarosforum->notifications->notify_about_new_post($this->asgarosforum->current_post, $receivers);

                // Create link.
                $link = html_entity_decode($this->asgarosforum->rewrite->get_post_link($this->asgarosforum->current_post, $add_post['topic']));

                // unset message to prevent duplicate posts
                $_POST['message'] = '';
            } else {
                // Create link.
                $link = html_entity_decode($this->asgarosforum->rewrite->get_link('topic', $add_post['topic']));
            }

            // Add error message and stop redirecting
            if ($add_post['error']) {
                $this->asgarosforum->error = $add_post['error'];
                return;
            }

            // Add warning and stop redirecting
            if ($add_post['warning']) {
                $this->asgarosforum->add_notice($add_post['warning']);
                return;
            }

            // Set redirect.
            $redirect = $add_post['redirect'] ? $add_post['redirect'] : $link;
        } else if ($this->get_action() === 'edit_post') {

            $edit_post = array(
                'subject'     => $this->data_subject,
                'content'     => $this->data_content,
                'editor'      => $this->asgarosforum->permissions->currentUserID,
                'upload_list' => $upload_list,
                'warning'     => null,
                'error'       => null,
                'redirect'    => null,
                'edit_post'   => true,
            );

            // apply filter to change post content
            $edit_post = apply_filters('asgarosforum_filter_before_edit_post_submit', $edit_post);

            // Check if edit post if cancelled
            if ($edit_post['edit_post']) {
                $date        = $this->asgarosforum->current_time();
                $upload_list = $this->asgarosforum->uploads->upload_files($this->asgarosforum->current_post, $edit_post['upload_list']);
                $this->asgarosforum->db->update($this->asgarosforum->tables->posts, array(
					'text'        => $edit_post['content'],
					'uploads'     => maybe_serialize($upload_list),
					'date_edit'   => $date,
					'author_edit' => $edit_post['editor'],
				), array('id' => $this->asgarosforum->current_post), array('%s', '%s', '%s', '%d'), array('%d'));

                if ($this->asgarosforum->is_first_post($this->asgarosforum->current_post) && !empty($edit_post['subject'])) {
                    $this->asgarosforum->db->update($this->asgarosforum->tables->topics, array('name' => $edit_post['subject']), array('id' => $this->asgarosforum->current_topic), array('%s'), array('%d'));
                }
                $this->asgarosforum->clear_content_caches();

                // Create link (new topic's opening post is always on page 1).
                $link = html_entity_decode($this->asgarosforum->rewrite->get_post_link($this->asgarosforum->current_post, $this->asgarosforum->current_topic, 1));
            } else {
                $link = $this->asgarosforum->rewrite->get_link('home');
            }

            // Add error message and stop redirecting
            if ($edit_post['error']) {
                $this->asgarosforum->error = $edit_post['error'];
                return;
            }

            // Add warning and stop redirecting
            if ($edit_post['warning']) {
                $this->asgarosforum->add_notice($edit_post['warning']);
                return;
            }

            // Set redirect.
            $redirect = $link;
        }

        $this->asgarosforum->notifications->update_topic_subscription_status($this->asgarosforum->current_topic);
        if ($this->asgarosforum->options['enable_mentioning']) {
            $this->asgarosforum->mentioning;
        }

        do_action('asgarosforum_after_'.$this->get_action().'_submit', $this->asgarosforum->current_post, $this->asgarosforum->current_topic, $this->data_subject, $this->data_content, $link, $author_id);

        wp_safe_redirect($redirect);
        exit;
    }

    //======================================================================
    // FUNCTIONS FOR INSERTING CONTENT.
    //======================================================================

    // Inserts a new forum.
    public function insert_forum($category_id, $name, $description, $parent_forum, $icon, $order, $status = 'normal') {
        // Get a slug for the new forum.
        $forum_slug = $this->asgarosforum->rewrite->create_unique_slug($name, $this->asgarosforum->tables->forums, 'forum');

        // Insert the forum.
        $this->asgarosforum->db->insert(
            $this->asgarosforum->tables->forums,
            array(
				'name'         => $name,
				'parent_id'    => $category_id,
				'parent_forum' => $parent_forum,
				'description'  => $description,
				'icon'         => $icon,
				'sort'         => $order,
				'forum_status' => $status,
				'slug'         => $forum_slug,
			),
            array('%s', '%d', '%d', '%s', '%s', '%d', '%s', '%s')
        );

        // Return the ID of the inserted forum.
        $forum_id = $this->asgarosforum->db->insert_id;
        $this->asgarosforum->clear_forums_cache();
        $this->asgarosforum->clear_content_caches();
        return $forum_id;
    }

    // Inserts a new topic.
    public function insert_topic($forum_id, $name, $text, $author_id = false, $uploads = array()) {
        // Set the author ID.
        if (!$author_id) {
            $author_id = $this->asgarosforum->permissions->currentUserID;
        }

        // Get a slug for the new topic.
        $topic_slug = $this->asgarosforum->rewrite->create_unique_slug($name, $this->asgarosforum->tables->topics, 'topic');

        // Set the approval-status for the topic.
        $approved = 1;

        if ($this->asgarosforum->approval->forum_requires_approval($forum_id, $author_id)) {
            $approved = 0;
        }

        // Insert the topic.
        $this->asgarosforum->db->insert(
            $this->asgarosforum->tables->topics,
            array(
				'name'      => $name,
				'parent_id' => $forum_id,
				'slug'      => $topic_slug,
				'approved'  => $approved,
				'author_id' => $author_id,
			),
            array('%s', '%d', '%s', '%d', '%d')
        );

        // Save the ID of the new topic.
        $inserted_ids           = new stdClass();
        $inserted_ids->topic_id = $this->asgarosforum->db->insert_id;

        // Prime approval and slug caches for immediate follow-up operations.
        $this->asgarosforum->approval->prime_topic_approved($inserted_ids->topic_id, $approved);
        $this->asgarosforum->rewrite->prime_slug_cache('topic', array($inserted_ids->topic_id => $topic_slug));

        // Now create a post inside this topic and save its ID as well.
        $inserted_ids->post_id = $this->insert_post($inserted_ids->topic_id, $forum_id, $text, $author_id, $uploads);

        // Return the IDs of the inserted content.
        return $inserted_ids;
    }

    // Inserts a new post.
    public function insert_post($topic_id, $forum_id, $text, $author_id = false, $uploads = array()) {
        // Set the author ID.
        if (!$author_id) {
            $author_id = $this->asgarosforum->permissions->currentUserID;
        }

        // Get the current time.
        $date = $this->asgarosforum->current_time();

        // Insert the post.
        $this->asgarosforum->db->insert($this->asgarosforum->tables->posts, array(
			'text'      => $text,
			'parent_id' => $topic_id,
			'forum_id'  => $forum_id,
			'date'      => $date,
			'author_id' => $author_id,
			'uploads'   => maybe_serialize($uploads),
		), array('%s', '%d', '%d', '%s', '%d', '%s'));

        // Return the ID of the inserted post.
        $post_id = $this->asgarosforum->db->insert_id;
        unset($this->asgarosforum->cache['get_lastpost_in_topic'][$topic_id]);
        $this->asgarosforum->clear_user_post_count_cache($author_id);
        $this->asgarosforum->clear_content_caches();
        return $post_id;
    }

    //======================================================================
    // FUNCTIONS TO CHECK CONTENT-RELATED THINGS.
    //======================================================================

    // Checks if a category exists.
    public function category_exists($category_id) {
        if ($category_id) {
            $check = get_term($category_id, 'asgarosforum-category');

            if ($check) {
                return true;
            }
        }

        return false;
    }

    // Checks if a forum exists.
    public function forum_exists($forum_id) {
        if ($forum_id) {
            $check = $this->asgarosforum->db->get_var($this->asgarosforum->db->prepare("SELECT id FROM {$this->asgarosforum->tables->forums} WHERE id = %d", $forum_id));

            if ($check) {
                return true;
            }
        }

        return false;
    }

    // Checks if a topic exists.
    public function topic_exists($topic_id) {
        if ($topic_id) {
            $check = $this->asgarosforum->db->get_var($this->asgarosforum->db->prepare("SELECT id FROM {$this->asgarosforum->tables->topics} WHERE id = %d", $topic_id));

            if ($check) {
                return true;
            }
        }

        return false;
    }

    // Checks if a post exists.
    public function post_exists($post_id) {
        if ($post_id) {
            $check = $this->asgarosforum->db->get_var($this->asgarosforum->db->prepare("SELECT id FROM {$this->asgarosforum->tables->posts} WHERE id = %d", $post_id));

            if ($check) {
                return true;
            }
        }

        return false;
    }

    //======================================================================
    // FUNCTIONS FOR GETTING CONTENT.
    //======================================================================

    public function get_categories($enable_filtering = true) {
        $ids_categories_excluded = array();
        $ids_categories_included = array();
        $meta_query_filter       = array();

        if ($enable_filtering) {
            $ids_categories_excluded = apply_filters('asgarosforum_filter_get_categories', array());
            $ids_categories_included = $this->asgarosforum->shortcode->includeCategories;
        }

        $cache_key = ($enable_filtering ? '1' : '0').':'.get_current_user_id().':'.implode(',', (array) $ids_categories_excluded).':'.implode(',', (array) $ids_categories_included);
        if (isset($this->categories_cache[$cache_key])) {
            return $this->categories_cache[$cache_key];
        }

        if ($enable_filtering) {
            $meta_query_filter = $this->get_categories_filter();
        }

        $categories_list = get_terms(array(
            'taxonomy'   => 'asgarosforum-category',
            'hide_empty' => false,
            'exclude'    => $ids_categories_excluded,
            'include'    => $ids_categories_included,
            'meta_query' => $meta_query_filter,
        ));

        // Filter categories by usergroups.
        if ($enable_filtering) {
            $categories_list = AsgarosForumUserGroups::filterCategories($categories_list);
        }

        if (!empty($categories_list) && !is_wp_error($categories_list)) {
            update_termmeta_cache(wp_list_pluck($categories_list, 'term_id'));

            // Get information about ordering.
            foreach ($categories_list as $category) {
                $category->order = get_term_meta($category->term_id, 'order', true);
            }

            // Sort the categories based on ordering information.
            usort($categories_list, array($this, 'get_categories_compare'));
        }

        $this->categories_cache[$cache_key] = $categories_list;

        return $categories_list;
    }

    public function get_categories_ids() {
        $categories     = $this->get_categories(true);
        $categories_ids = array();

        foreach ($categories as $category) {
            $categories_ids[] = $category->term_id;
        }

        return $categories_ids;
    }

    public function get_categories_filter() {
        $meta_query_filter = array('relation' => 'AND');

        if (!$this->asgarosforum->permissions->isModerator('current')) {
            $meta_query_filter[] = array(
                'key'     => 'category_access',
                'value'   => 'moderator',
                'compare' => 'NOT LIKE',
            );
        }

        if (!is_user_logged_in()) {
            $meta_query_filter[] = array(
                'key'     => 'category_access',
                'value'   => 'loggedin',
                'compare' => 'NOT LIKE',
            );
        }

        if (count($meta_query_filter) > 1) {
            return $meta_query_filter;
        } else {
            return array();
        }
    }

    public function get_categories_compare($a, $b) {
        return ($a->order < $b->order) ? -1 : (($a->order > $b->order) ? 1 : 0);
    }

    public function get_topic($topic_id) {
        return $this->asgarosforum->db->get_row("SELECT * FROM {$this->asgarosforum->tables->topics} WHERE id = {$topic_id};");
    }

    public function get_post($post_id) {
        $post = $this->asgarosforum->db->get_row($this->asgarosforum->db->prepare("SELECT * FROM {$this->asgarosforum->tables->posts} WHERE id = %d;", $post_id));
        if ($post) {
            $post->author_posts = $this->asgarosforum->countPostsByUser($post->author_id);
        }
        return $post;
    }

    public function get_first_post($topic_id) {
        $tid = (int) $topic_id;
        if (!array_key_exists($tid, $this->first_post_cache)) {
            $this->first_post_cache[$tid] = $this->asgarosforum->db->get_row($this->asgarosforum->db->prepare("SELECT * FROM {$this->asgarosforum->tables->posts} WHERE parent_id = %d ORDER BY id ASC LIMIT 1;", $tid));
        }

        return $this->first_post_cache[$tid];
    }

    public function get_posts_by_user($user_id) {
        return $this->asgarosforum->db->get_results($this->asgarosforum->db->prepare("SELECT p.id, p.text, p.date, p.parent_id, t.name FROM {$this->asgarosforum->tables->posts} AS p, {$this->asgarosforum->tables->topics} AS t WHERE p.author_id = %d AND p.parent_id = t.id AND t.approved = 1 ORDER BY p.id DESC;", $user_id));
    }

    public function get_first_unread_post($topic_id) {
        if (isset($this->asgarosforum->unread->excluded_items[$topic_id])) {
            // If we have opened this topic already, we take the post with the next-higher ID.
            return $this->asgarosforum->db->get_row("SELECT p.* FROM {$this->asgarosforum->tables->posts} AS p WHERE p.parent_id = {$topic_id} AND p.id > {$this->asgarosforum->unread->excluded_items[$topic_id]} ORDER BY p.id ASC LIMIT 1;");
        } else {
            // If we havent opened it yet, we take the first post since last clearing-date.
            return $this->asgarosforum->db->get_row("SELECT p.* FROM {$this->asgarosforum->tables->posts} AS p WHERE p.parent_id = {$topic_id} AND p.date > '{$this->asgarosforum->unread->get_last_visit()}' ORDER BY p.id ASC LIMIT 1;");
        }
    }

    public function get_forum($forum_id) {
        return $this->asgarosforum->db->get_row("SELECT * FROM {$this->asgarosforum->tables->forums} WHERE id = {$forum_id};");
    }

    public function get_topic_title($topic_id) {
        return $this->asgarosforum->db->get_var("SELECT name FROM {$this->asgarosforum->tables->topics} WHERE id = {$topic_id};");
    }

    public function get_sticky_topics($forum_id) {
        // Get accessible categories first.
        $ids_categories = $this->get_categories_ids();

        // Cancel if there are no accessible categories.
        if (empty($ids_categories)) {
            return false;
        }

        $ids_categories = implode(',', $ids_categories);

        // Build query-part for ordering.
        $default_order = "(SELECT MAX(id) FROM {$this->asgarosforum->tables->posts} WHERE parent_id = t.id) DESC";
        $query_order   = apply_filters('asgarosforum_filter_get_threads_order', $default_order);

        // Build query for calculating answers.
        $query_answers = "SELECT (COUNT(*) - 1) FROM {$this->asgarosforum->tables->posts} WHERE parent_id = t.id";

        if ($query_order === $default_order && !has_filter('asgarosforum_overwrite_get_sticky_topics_query')) {
            $can_cache = !has_filter('asgarosforum_filter_get_threads');
            $cache_key = 'sticky_f'.((int) $forum_id).'_c'.md5($ids_categories);
            if ($can_cache) {
                $cached = AsgarosForumCache::get('content', $cache_key, $found);
                if ($found && is_array($cached)) {
                    return $cached;
                }
            }

            // Fetch sticky topics first (tiny set via KEY parent_approved_sticky) to avoid scanning all forum posts.
            $results = $this->asgarosforum->db->get_results(
                $this->asgarosforum->db->prepare(
                    "SELECT t.id, t.name, t.slug, t.views, t.sticky, t.closed, t.author_id
                     FROM {$this->asgarosforum->tables->topics} AS t
                     INNER JOIN {$this->asgarosforum->tables->forums} AS f ON t.parent_id = f.id
                     WHERE f.parent_id IN ({$ids_categories})
                       AND t.approved = 1
                       AND ((t.sticky = 2) OR (t.parent_id = %d AND t.sticky = 1));",
                    $forum_id
                )
            );

            if (!empty($results)) {
                $sticky_ids = array();
                foreach ($results as $row) {
                    $sticky_ids[] = (int) $row->id;
                }
                $stats_rows = $this->asgarosforum->db->get_results(
                    "SELECT parent_id, MAX(id) AS last_post_id, (COUNT(*) - 1) AS answers
                     FROM {$this->asgarosforum->tables->posts}
                     WHERE parent_id IN (".implode(',', $sticky_ids).')
                     GROUP BY parent_id;'
                );
                $stats_map = array();
                if (!empty($stats_rows)) {
                    foreach ($stats_rows as $sr) {
                        $stats_map[(int) $sr->parent_id] = $sr;
                    }
                }
                foreach ($results as $row) {
                    $tid               = (int) $row->id;
                    $row->answers      = isset($stats_map[$tid]) ? $stats_map[$tid]->answers : 0;
                    $row->last_post_id = isset($stats_map[$tid]) ? (int) $stats_map[$tid]->last_post_id : 0;
                }
                usort($results, function ($a, $b) {
                    return $b->last_post_id <=> $a->last_post_id;
                });
            }

            if ($can_cache) {
                AsgarosForumCache::set('content', $cache_key, is_array($results) ? $results : array(), 300);
            }

            $results = apply_filters('asgarosforum_filter_get_threads', $results);

            return $results;
        } else {
            // Build final query and get results.
            $query = "SELECT t.id, t.name, t.slug, t.views, t.sticky, t.closed, t.author_id, ({$query_answers}) AS answers FROM {$this->asgarosforum->tables->topics} AS t, {$this->asgarosforum->tables->forums} AS f WHERE t.parent_id = f.id AND f.parent_id IN ({$ids_categories}) AND t.approved = 1 AND ((t.sticky = 2) OR (t.parent_id = %d AND t.sticky = 1)) ORDER BY ".$query_order.';';
            $query = $this->asgarosforum->db->prepare($query, $forum_id);
            $query = apply_filters('asgarosforum_overwrite_get_sticky_topics_query', $query, $forum_id, $query_answers, $query_order);
        }

		$results = $this->asgarosforum->db->get_results($query);
        $results = apply_filters('asgarosforum_filter_get_threads', $results);

        return $results;
    }

    // Returns all subforums.
    private $get_all_subforums_cache = false;
    public function get_all_subforums() {
        return $this->asgarosforum->get_all_subforums_cached();
    }

    public function get_topics($forum_id, $topic_offset, $number_of_topics) {
        // Build query-part for pagination.
        $query_limit = $this->asgarosforum->db->prepare('LIMIT %d, %d', $topic_offset, $number_of_topics);

        // Build query-part for ordering.
        $default_order = "(SELECT MAX(id) FROM {$this->asgarosforum->tables->posts} WHERE parent_id = t.id) DESC";
        $query_order   = apply_filters('asgarosforum_filter_get_threads_order', $default_order);

        // Build query for calculating answers.
        $query_answers = "SELECT (COUNT(*) - 1) FROM {$this->asgarosforum->tables->posts} WHERE parent_id = t.id";

        $can_cache = (
            $query_order === $default_order
            && !has_filter('asgarosforum_overwrite_get_topics_query')
            && !has_filter('asgarosforum_filter_get_threads')
            && (int) $topic_offset >= 0
            && (int) $number_of_topics > 0
            && (int) $topic_offset <= ((int) $number_of_topics * 4)
        );
        $cache_key = 'topics_f'.((int) $forum_id).'_o'.((int) $topic_offset).'_n'.((int) $number_of_topics);
        if ($can_cache) {
            $results = AsgarosForumCache::remember('content', $cache_key, 300, function () use ($forum_id, $query_limit) {
                $q = $this->asgarosforum->db->prepare(
                    "SELECT t.id, t.name, t.slug, t.views, t.sticky, t.closed, t.author_id,
                            COALESCE(ps.answers, 0) AS answers,
                            COALESCE(ps.last_post_id, 0) AS last_post_id
                     FROM {$this->asgarosforum->tables->topics} AS t
                     LEFT JOIN (
                         SELECT parent_id, MAX(id) AS last_post_id, (COUNT(*) - 1) AS answers
                         FROM {$this->asgarosforum->tables->posts}
                         WHERE forum_id = %d
                         GROUP BY parent_id
                     ) AS ps ON ps.parent_id = t.id
                     WHERE t.parent_id = %d AND t.sticky = 0 AND t.approved = 1
                     ORDER BY ps.last_post_id DESC {$query_limit};",
                    $forum_id,
                    $forum_id
                );
                $rows = $this->asgarosforum->db->get_results($q);
                return is_array($rows) ? $rows : array();
            });
            return $results;
        }

        if ($query_order === $default_order && !has_filter('asgarosforum_overwrite_get_topics_query')) {
            // Pre-aggregate post stats for this forum using KEY forum_id_id instead of 2 correlated subqueries per topic.
            $query = $this->asgarosforum->db->prepare(
                "SELECT t.id, t.name, t.slug, t.views, t.sticky, t.closed, t.author_id,
                        COALESCE(ps.answers, 0) AS answers,
                        COALESCE(ps.last_post_id, 0) AS last_post_id
                 FROM {$this->asgarosforum->tables->topics} AS t
                 LEFT JOIN (
                     SELECT parent_id, MAX(id) AS last_post_id, (COUNT(*) - 1) AS answers
                     FROM {$this->asgarosforum->tables->posts}
                     WHERE forum_id = %d
                     GROUP BY parent_id
                 ) AS ps ON ps.parent_id = t.id
                 WHERE t.parent_id = %d AND t.sticky = 0 AND t.approved = 1
                 ORDER BY ps.last_post_id DESC {$query_limit};",
                $forum_id,
                $forum_id
            );
        } else {
            // Build final query and get results.
            $query = "SELECT t.id, t.name, t.slug, t.views, t.sticky, t.closed, t.author_id, ({$query_answers}) AS answers FROM {$this->asgarosforum->tables->topics} AS t WHERE t.parent_id = %d AND t.sticky = 0 AND t.approved = 1 ORDER BY {$query_order} {$query_limit};";
            $query = $this->asgarosforum->db->prepare($query, $forum_id);
            $query = apply_filters('asgarosforum_overwrite_get_topics_query', $query, $forum_id, $query_answers, $query_order, $query_limit);
        }

        $results = $this->asgarosforum->db->get_results($query);
        if ($can_cache) {
            AsgarosForumCache::set('content', $cache_key, is_array($results) ? $results : array(), 300);
        }
        $results = apply_filters('asgarosforum_filter_get_threads', $results);

        return $results;
    }

    public function count_posts_by_user($user_id) {
        return $this->asgarosforum->db->get_var($this->asgarosforum->db->prepare("SELECT COUNT(id) FROM {$this->asgarosforum->tables->posts} WHERE author_id = %d;", $user_id));
    }

    public function count_topic_replies($topic_id) {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare("SELECT (COUNT(*) - 1) FROM {$this->asgarosforum->tables->posts} WHERE parent_id = %d;", $topic_id));
    }
}
