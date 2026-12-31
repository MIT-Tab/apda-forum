<?php

if (!defined('ABSPATH')) {
    exit;
}

class AsgarosForum {
    public $version               = '3.5.0-apda.1';
    public $executePlugin         = false;
    public $db                    = null;
    public $tables                = null;
    public $plugin_url            = '';
    public $plugin_path           = '';
    public $date_format           = '';
    public $time_format           = '';
    public $error                 = false;
    public $current_description   = false;
    public $current_category      = false;
    public $current_forum         = false;
    public $current_forum_name    = false;
    public $current_topic         = false;
    public $current_topic_name    = false;
    public $current_post          = false;
    public $current_view          = false;
    public $current_element       = false;
    public $current_page          = 0;
    public $parent_forum          = false;
    public $parent_forum_name     = false;
    public $category_access_level = false;
    public $parents_set           = false;

    // We need this flag if want to prevent modifications of core queries in certain cases.
    public $prevent_query_modifications = false;

    public $options         = array();
    public $options_default = array(
        'forum_title'                      => '',
        'forum_description'                => '',
        'location'                         => 0,
        'posts_per_page'                   => 10,
        'topics_per_page'                  => 20,
        'members_per_page'                 => 25,
        'allow_shortcodes'                 => false,
        'embed_content'                    => true,
        'allow_guest_postings'             => false,
        'allowed_filetypes'                => 'jpg,jpeg,gif,png,bmp,pdf',
        'allow_file_uploads'               => false,
        'upload_permission'                => 'loggedin',
        'hide_uploads_from_guests'         => false,
        'hide_profiles_from_guests'        => false,
        'uploads_maximum_number'           => 5,
        'uploads_maximum_size'             => 5,
		'uploads_maximum_size_unit'        => 'MB',
        'uploads_show_thumbnails'          => true,
        'admin_subscriptions'              => false,
        'allow_subscriptions'              => true,
        'notification_sender_name'         => '',
        'notification_sender_mail'         => '',
        'receivers_admin_notifications'    => '',
        'mail_template_new_post_subject'   => '',
        'mail_template_new_post_message'   => '',
        'mail_template_new_topic_subject'  => '',
        'mail_template_new_topic_message'  => '',
        'mail_template_mentioned_subject'  => '',
        'mail_template_mentioned_message'  => '',
        'allow_signatures'                 => false,
        'signatures_permission'            => 'loggedin',
        'signatures_html_allowed'          => false,
        'signatures_html_tags'             => '<br><a><i><b><u><s><img><strong>',
        'enable_avatars'                   => true,
        'enable_mentioning'                => true,
        'enable_mentioning_suggestions'    => true,
        'enable_reactions'                 => true,
        'reactions_show_names'             => true,
        'enable_search'                    => true,
        'enable_profiles'                  => true,
        'enable_memberslist'               => true,
        'memberslist_filter_normal'        => true,
        'memberslist_filter_moderator'     => true,
        'memberslist_filter_administrator' => true,
        'memberslist_filter_banned'        => true,
        'enable_rss'                       => false,
        'load_fontawesome'                 => true,
        'load_fontawesome_compat_v4'       => true,
        'count_topic_views'                => true,
        'reports_enabled'                  => true,
        'reports_notifications'            => true,
        'memberslist_loggedin_only'        => false,
        'memberslist_filter_siteadmins'    => false,
        'show_login_button'                => true,
        'show_logout_button'               => true,
        'show_register_button'             => true,
        'show_who_is_online'               => true,
        'show_last_seen'                   => true,
        'show_newest_member'               => true,
        'show_statistics'                  => true,
		'statistics_show_online_usernames' => true,
        'enable_breadcrumbs'               => true,
        'breadcrumbs_show_category'        => true,
        'highlight_admin'                  => true,
        'highlight_authors'                => true,
        'show_author_posts_counter'        => true,
        'show_edit_date'                   => true,
		'minimum_time_between_posts'       => 30,
        'enable_edit_post'                 => true,
        'time_limit_edit_posts'            => 0,
        'enable_delete_post'               => false,
        'time_limit_delete_posts'          => 180,
        'enable_delete_topic'              => false,
        'time_limit_delete_topics'         => 180,
        'delete_topics_without_replies'    => false,
        'enable_open_topic'                => false,
        'enable_close_topic'               => false,
        'show_description_in_forum'        => false,
        'require_login'                    => false,
        'require_login_posts'              => false,
        'create_blog_topics_id'            => 0,
        'approval_for'                     => 'guests',
        'enable_activity'                  => true,
        'activity_days'                    => 14,
        'activities_per_page'              => 50,
        'enable_polls'                     => true,
        'polls_permission'                 => 'loggedin',
        'polls_results_visible'            => false,
        'enable_seo_urls'                  => true,
        'seo_url_mode_content'             => 'slug',
        'seo_url_mode_profile'             => 'slug',
        'custom_url_login'                 => '',
        'custom_url_register'              => '',
        'view_name_activity'               => 'activity',
        'view_name_subscriptions'          => 'subscriptions',
        'view_name_search'                 => 'search',
        'view_name_forum'                  => 'forum',
        'view_name_topic'                  => 'topic',
        'view_name_addtopic'               => 'addtopic',
        'view_name_movetopic'              => 'movetopic',
        'view_name_addpost'                => 'addpost',
        'view_name_editpost'               => 'editpost',
        'view_name_markallread'            => 'markallread',
        'view_name_members'                => 'members',
        'view_name_profile'                => 'profile',
        'view_name_history'                => 'history',
        'view_name_unread'                 => 'unread',
        'view_name_unapproved'             => 'unapproved',
        'view_name_reports'                => 'reports',
        'title_separator'                  => '-',
        'enable_spoilers'                  => true,
        'hide_spoilers_from_guests'        => false,
        'subforums_location'               => 'above',
        'enable_reputation'                => true,
        'reputation_level_1_posts'         => 10,
        'reputation_level_2_posts'         => 25,
        'reputation_level_3_posts'         => 100,
        'reputation_level_4_posts'         => 250,
        'reputation_level_5_posts'         => 1000,
        'activity_timestamp_format'        => 'relative',
    );
    public $options_editor  = array(
        'media_buttons' => false,
        'editor_height' => 250,
        'teeny'         => false,
        'quicktags'     => false,
    );
    public $cache           = array();   // Used to store selected database queries.
    public $rewrite         = null;
    public $shortcode       = null;
    public $content         = null;
    public $permissions     = null;

    // Lazy-loaded subsystems (instantiated on first access via __get()).
    private $lazy_subsystems = array();
    private static $lazy_class_map = array(
        'reports'       => 'AsgarosForumReports',
        'profile'       => 'AsgarosForumProfile',
        'editor'        => 'AsgarosForumEditor',
        'notifications' => 'AsgarosForumNotifications',
        'uploads'       => 'AsgarosForumUploads',
        'breadcrumbs'   => 'AsgarosForumBreadCrumbs',
        'activity'      => 'AsgarosForumActivity',
        'memberslist'   => 'AsgarosForumMembersList',
        'pagination'    => 'AsgarosForumPagination',
        'unread'        => 'AsgarosForumUnread',
        'feed'          => 'AsgarosForumFeed',
        'approval'      => 'AsgarosForumApproval',
        'polls'         => 'AsgarosForumPolls',
        'private'       => 'AsgarosForumPrivate',
        'reactions'     => 'AsgarosForumReactions',
        'mentioning'    => 'AsgarosForumMentioning',
        'appearance'    => 'AsgarosForumAppearance',
        'search'        => 'AsgarosForumSearch',
        'online'        => 'AsgarosForumOnline',
        'spoilers'      => 'AsgarosForumSpoilers',
    );
    private $statistics_initialized = false;
    private $request_start_time    = 0.0;
    private $request_start_queries = 0;

    public function __get($name) {
        if (isset(self::$lazy_class_map[$name])) {
            if (!isset($this->lazy_subsystems[$name])) {
                $class                         = self::$lazy_class_map[$name];
                $this->lazy_subsystems[$name]  = new $class($this);
            }
            return $this->lazy_subsystems[$name];
        }
        return null;
    }

    public function __isset($name) {
        return isset(self::$lazy_class_map[$name]) || isset($this->lazy_subsystems[$name]);
    }

    public function __set($name, $value) {
        if (isset(self::$lazy_class_map[$name])) {
            $this->lazy_subsystems[$name] = $value;
            return;
        }
        $this->$name = $value;
    }

    public function __construct() {
        // Initialize database.
        global $wpdb;
        $this->request_start_time    = microtime(true);
        $this->request_start_queries = isset($wpdb->num_queries) ? (int) $wpdb->num_queries : 0;

        $database     = new AsgarosForumDatabase();
        $this->tables = $database->getTables();
        $this->db     = $wpdb;

        $this->plugin_url  = plugin_dir_url(__DIR__);
        $this->plugin_path = plugin_dir_path(__DIR__);
        $this->load_options();
        $this->date_format = get_option('date_format');
        $this->time_format = get_option('time_format');

        add_action('wp', array($this, 'prepare'));
        add_action('wp_enqueue_scripts', array($this, 'enqueue_css_js'), 10);
        add_action('wp_enqueue_scripts', array($this, 'strip_unneeded_assets'), 999);
        add_action('wp_head', array($this, 'print_inline_forum_css'), 5);
        add_action('wp_footer', array($this, 'print_speculation_rules'), 99);
        add_action('template_redirect', array($this, 'maybe_render_partial_response'), 998);
        add_action('template_redirect', array($this, 'send_server_timing_header'), 999);

        // Keep user-count and memberslist object-cache generations synchronized on user mutations.
        add_action('user_register', array($this, 'bump_user_cache_generation'));
        add_action('deleted_user', array($this, 'bump_user_cache_generation'));
        add_action('wpmu_new_user', array($this, 'bump_user_cache_generation'));
        add_action('set_user_role', array($this, 'bump_user_cache_generation'));
        add_action('add_user_role', array($this, 'bump_user_cache_generation'));
        add_action('remove_user_role', array($this, 'bump_user_cache_generation'));
        add_action('profile_update', array($this, 'bump_user_cache_generation'));
        add_action('updated_user_meta', array($this, 'bump_user_cache_on_role_meta'), 10, 3);
        add_action('added_user_meta', array($this, 'bump_user_cache_on_role_meta'), 10, 3);
        add_action('deleted_user_meta', array($this, 'bump_user_cache_on_role_meta'), 10, 3);

        // Add certain classes to body-tag.
        add_filter('body_class', array($this, 'add_body_classes'));

        // Add filters for modifying the title of the page.
        add_filter('wp_title', array($this, 'change_wp_title'), 100, 3);
        add_filter('document_title_parts', array($this, 'change_document_title_parts'), 100);
        add_filter('pre_get_document_title', array($this, 'change_pre_get_document_title'), 100);
        add_filter('document_title_separator', array($this, 'change_document_title_separator'), 100);

        add_filter('oembed_dataparse', array($this, 'prevent_oembed_dataparse'), 10, 3);

        // Deleting an user.
        add_action('delete_user_form', array($this, 'delete_user_form_reassign'), 10, 2);
        add_action('deleted_user', array($this, 'deleted_user_reassign'), 10, 2);

        // Hooks for automatic topic creation.
        add_action('transition_post_status', array($this, 'post_transition_update'), 10, 3);
        add_action('load-post.php', array($this, 'add_topic_meta_box_setup'));
        add_action('load-post-new.php', array($this, 'add_topic_meta_box_setup'));

        new AsgarosForumCompatibility($this);
        new AsgarosForumUserGroups($this);
        new AsgarosForumWidgets($this);

        $this->rewrite     = new AsgarosForumRewrite($this);
        $this->shortcode   = new AsgarosForumShortcodes($this);
        $this->content     = new AsgarosForumContent($this);
        $this->permissions = new AsgarosForumPermissions($this);

        // Lightweight hook proxies so reactions, mentioning, spoilers, online, and appearance stay unloaded on non-forum pages.
        add_action('rest_api_init', array($this, 'register_lazy_rest_routes'));
        add_action('clear_auth_cookie', array($this, 'clear_online_flag_on_logout'));
        if ($this->options['enable_spoilers']) {
            add_shortcode('spoiler', array($this, 'render_spoiler_proxy'));
        }
        if (is_admin()) {
            $this->appearance;
        }
    }

    public function register_lazy_rest_routes() {
        if ($this->options['enable_reactions']) {
            $this->reactions->initialize_routes();
        }
        if ($this->options['enable_mentioning'] && $this->options['enable_mentioning_suggestions']) {
            $this->mentioning->initialize_routes();
        }
        register_rest_route(
            'asgaros-forum/v1',
            '/topic-visit/(?P<topic_id>\d+)',
            array(
                'methods'             => 'POST',
                'callback'            => array($this, 'topic_visit_callback'),
                'permission_callback' => '__return_true',
            )
        );
        // Signed callback from the Rust forum service (see rust/src/notify.rs): runs the
        // same subscription, mention and approval-queue mail as the PHP editor path.
        register_rest_route(
            'asgaros-forum/v1',
            '/rust-notify',
            array(
                'methods'             => 'POST',
                'callback'            => function ($request) {
                    return $this->notifications->rest_rust_notify($request);
                },
                'permission_callback' => array('AsgarosForumNotifications', 'rest_rust_notify_permission'),
            )
        );
    }

    public function is_speculative_request() {
        $af_prefetch = isset($_SERVER['HTTP_X_AF_PREFETCH']) ? trim((string) $_SERVER['HTTP_X_AF_PREFETCH']) : '';
        if ($af_prefetch === '1') {
            return true;
        }
        $sec_purpose = isset($_SERVER['HTTP_SEC_PURPOSE']) ? strtolower((string) $_SERVER['HTTP_SEC_PURPOSE']) : '';
        if ($sec_purpose !== '' && (strpos($sec_purpose, 'prefetch') !== false || strpos($sec_purpose, 'prerender') !== false)) {
            return true;
        }
        $purpose = isset($_SERVER['HTTP_PURPOSE']) ? strtolower((string) $_SERVER['HTTP_PURPOSE']) : '';
        return ($purpose === 'prefetch');
    }

    public function is_partial_request() {
        if (!$this->executePlugin || is_admin() || $this->has_error() || $this->is_editor_view()) {
            return false;
        }
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : '';
        if ($method !== 'GET') {
            return false;
        }
        $has_header = isset($_SERVER['HTTP_X_AF_PARTIAL']) && trim((string) $_SERVER['HTTP_X_AF_PARTIAL']) === '1';
        $has_query  = isset($_GET['af_partial']) && (string) $_GET['af_partial'] === '1';
        if (!$has_header && !$has_query) {
            return false;
        }
        if (!apply_filters('asgarosforum_enable_pjax', true)) {
            return false;
        }
        $allowed_views = array('overview', 'forum', 'topic', 'unread', 'members', 'activity', 'profile', 'history', 'search', 'subscriptions');
        return in_array($this->current_view, $allowed_views, true);
    }

    public function build_partial_payload() {
        $html  = $this->forum();
        $title = html_entity_decode(wp_get_document_title(), ENT_QUOTES, 'UTF-8');

        return array(
            'ok'      => true,
            'view'    => (string) $this->current_view,
            'topicId' => absint($this->current_topic),
            'title'   => $title,
            'html'    => $html,
        );
    }

    public function maybe_render_partial_response() {
        if (!$this->is_partial_request()) {
            return;
        }

        $payload = $this->build_partial_payload();
        $json    = wp_json_encode($payload);

        if (is_string($json) && $json !== '' && is_user_logged_in()) {
            $home_url   = $this->get_link('home', false, false, '', false);
            $home_parts = wp_parse_url($home_url);
            $home_path  = isset($home_parts['path']) ? $home_parts['path'] : '';
            $req_uri    = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
            AsgarosForumEdgeCache::store_partial(
                get_current_user_id(),
                (string) $this->current_view,
                $req_uri,
                $this->is_speculative_request(),
                $json,
                $home_path
            );
        }

        if (!headers_sent()) {
            status_header(200);
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: private, no-store, max-age=0');
            header('Vary: X-AF-Partial, X-AF-Prefetch, Cookie');
            header('X-Robots-Tag: noindex, nofollow');
        }
        $this->send_server_timing_header();
        echo $json;
        exit;
    }

    public function is_editor_view() {
        if (in_array($this->current_view, array('addtopic', 'addpost', 'editpost'), true)) {
            return true;
        }
        if ($this->current_view === 'topic' && !empty($_GET['reply'])) {
            return true;
        }
        if ($this->current_view === 'forum' && !empty($_GET['newtopic'])) {
            return true;
        }
        if (isset($_POST['subject']) || isset($_POST['message'])) {
            return true;
        }
        if (in_array($this->current_view, array('forum', 'topic'), true) && apply_filters('asgarosforum_inline_editor_on_read_views', false, $this->current_view)) {
            return true;
        }
        return false;
    }

    public function use_inline_css() {
        return (bool) apply_filters('asgarosforum_inline_css', true);
    }

    public function use_inline_svg_icons() {
        return (bool) apply_filters('asgarosforum_use_inline_svg_icons', true);
    }

    public function bump_user_cache_generation() {
        AsgarosForumCache::bump('users');
    }

    public function bump_user_cache_on_role_meta($meta_id, $object_id, $meta_key) {
        if ($meta_key === 'asgarosforum_role' || strpos((string) $meta_key, 'capabilities') !== false) {
            AsgarosForumCache::bump('users');
        }
    }

    public function clear_content_caches() {
        $this->topic_counter_cache         = null;
        $this->post_counters_cache         = null;
        $this->forum_post_stats_raw        = null;
        $this->lastpost_forum_cache        = null;
        $this->lastpost_forum_rows_primed  = false;
        $this->get_lastpost_in_forum_cache = array();
        $this->scoped_topic_counters       = array();
        $this->scoped_post_counters        = array();
        $this->scoped_lastpost_ids         = array();
        if (isset($this->lazy_subsystems['unread'])) {
            $this->lazy_subsystems['unread']->clear_request_caches();
        }
        AsgarosForumCache::bump('content');
    }

    public function topic_visit_callback($data) {
        $topic_id = absint($data['topic_id']);
        if ($topic_id <= 0) {
            return new WP_REST_Response(array('status' => false), 400);
        }

        $ctx = $this->db->get_row(
            $this->db->prepare(
                "SELECT t.id, t.approved, t.author_id, f.parent_id AS category_id, f.forum_status
                 FROM {$this->tables->topics} AS t
                 INNER JOIN {$this->tables->forums} AS f ON f.id = t.parent_id
                 WHERE t.id = %d;",
                $topic_id
            )
        );
        if (!$ctx) {
            return new WP_REST_Response(array('status' => false), 404);
        }

        $user_id = get_current_user_id();
        if ($this->options['require_login'] && !$user_id) {
            return new WP_REST_Response(array('status' => false), 403);
        }
        if ($this->options['require_login_posts'] && !$user_id) {
            return new WP_REST_Response(array('status' => false), 403);
        }
        if (!$this->permissions->can_access_category($user_id, $ctx->category_id)
            || !AsgarosForumUserGroups::canUserAccessForumCategory($user_id, $ctx->category_id)
            || !apply_filters('asgarosforum_filter_check_access', true, $ctx->category_id)) {
            return new WP_REST_Response(array('status' => false), 403);
        }
        if (!$this->permissions->isModerator($user_id)) {
            if (!$ctx->approved) {
                return new WP_REST_Response(array('status' => false), 403);
            }
            if ($ctx->forum_status === 'private' && (int) $ctx->author_id !== (int) $user_id) {
                return new WP_REST_Response(array('status' => false), 403);
            }
        }

        if ($this->options['count_topic_views']) {
            $this->db->query($this->db->prepare("UPDATE {$this->tables->topics} SET views = views + 1 WHERE id = %d", $topic_id));
        }

        if ($user_id > 0) {
            $this->unread->prepare_unread_status();
            $this->unread->mark_topic_read_by_id($topic_id);
            AsgarosForumEdgeCache::bump_user($user_id, false);
        }

        return new WP_REST_Response(array('status' => true), 200);
    }

    public function clear_online_flag_on_logout() {
        $uid = get_current_user_id();
        AsgarosForumEdgeCache::revoke_session($uid);
        delete_user_meta($uid, 'asgarosforum_online');
        if ($uid && AsgarosForumCache::enabled()) {
            $map = AsgarosForumCache::get_raw('online_map', $found);
            if ($found && is_array($map) && isset($map[(int) $uid])) {
                unset($map[(int) $uid]);
                AsgarosForumCache::set_raw('online_map', $map, 10 * MINUTE_IN_SECONDS);
            }
        }
    }

    public function render_spoiler_proxy($atts = false, $content = false) {
        return $this->spoilers->render_spoiler($atts, $content);
    }

    //======================================================================
    // FUNCTIONS FOR GETTING AND SETTING OPTIONS.
    //======================================================================

    public function load_options() {
        // Get options and merge them with the default ones.
		$current_options = get_option('asgarosforum_options', array());
        $this->options   = array_merge($this->options_default, $current_options);

        // Ensure default values if some needed inputs got deleted.
        if (empty($this->options['forum_title'])) {
            $this->options['forum_title'] = __('Forum', 'asgaros-forum');
        }

        if (empty($this->options['notification_sender_name'])) {
            $this->options['notification_sender_name'] = get_bloginfo('name');
        }

        if (empty($this->options['notification_sender_mail'])) {
            $this->options['notification_sender_mail'] = get_bloginfo('admin_email');
        }

        if (empty($this->options['receivers_admin_notifications'])) {
            $this->options['receivers_admin_notifications'] = get_bloginfo('admin_email');
        }

        if (empty($this->options['mail_template_new_post_subject'])) {
            $this->options['mail_template_new_post_subject'] = __('New reply: ###TITLE###', 'asgaros-forum');
        }

        if (empty($this->options['mail_template_new_post_message'])) {
			$site_link = '<a href="' . site_url() . '">' . get_bloginfo( 'name' ) . '</a>';
			$message   = sprintf(__('Hello ###USERNAME###,<br><br>There is a new reply in a forum topic you are subscribed to on %s.<br><br>Forum and Topic: ###FORUM###, ###TITLE###<br><br>Author: ###AUTHOR###<br><br>Reply: ###CONTENT### Visit the reply:<br>###LINK###<br><br>If you don\'t wish to receive notification emails, please unsubscribe in Forum Page > Forum Menu > Subscriptions. There you can edit your global subscription option and unsubscribe from individual forums and topics.<br><br>Please don\'t reply to this email.', 'asgaros-forum'), $site_link);

            $this->options['mail_template_new_post_message'] = $message;
        }

        if (empty($this->options['mail_template_new_topic_subject'])) {
            $this->options['mail_template_new_topic_subject'] = __('New topic: ###TITLE###', 'asgaros-forum');
        }

        if (empty($this->options['mail_template_new_topic_message'])) {
			$site_link = '<a href="' . site_url() . '">' . get_bloginfo( 'name' ) . '</a>';
			$message   = sprintf(__('Hello ###USERNAME###,<br><br>There is a new topic in a forum you are subscribed to on %s.<br><br>Forum and Topic: ###FORUM###, ###TITLE###<br><br>Author: ###AUTHOR###<br><br>Content: ###CONTENT### <br>Visit the topic:<br>###LINK###<br><br>You will not receive notifications of any replies to this topic unless you globally subscribe to all "New Topics & Posts", or subscribe to this topic.<br><br>If you don\'t wish to receive these notification emails, please unsubscribe in Forum Page > Forum Menu > Subscriptions. There you can edit your global subscription option and unsubscribe from individual forums and topics.<br><br>Please don\'t reply to this email.', 'asgaros-forum'), $site_link);

			$this->options['mail_template_new_topic_message'] = $message;
        }

        if (empty($this->options['mail_template_mentioned_subject'])) {
            $this->options['mail_template_mentioned_subject'] = __('You have been mentioned!', 'asgaros-forum');
        }

        if (empty($this->options['mail_template_mentioned_message'])) {
            $this->options['mail_template_mentioned_message'] = __('Hello ###USERNAME###,<br><br>You have been mentioned in a forum-post.<br><br>Topic:<br>###TITLE###<br><br>Author:<br>###AUTHOR###<br><br>Text:<br>###CONTENT###<br><br>Link:<br>###LINK###', 'asgaros-forum');
        }

        if (empty($this->options['title_separator'])) {
            $this->options['title_separator'] = '-';
        }
    }

    public function save_options($options) {
        update_option('asgarosforum_options', $options);

        // Reload options after saving them.
        $this->load_options();
        $this->clear_content_caches();
    }

    //======================================================================
    // FUNCTIONS FOR PAGE TITLE.
    //======================================================================

    public function change_wp_title($title, $sep, $seplocation) {
        return $this->get_title($title);
    }

    public function change_document_title_parts($titleParts) {
		$title = empty($titleParts['title']) ? '' : $titleParts['title'];

        $titleParts['title'] = $this->get_title($title);
        return $titleParts;
    }

    public function change_pre_get_document_title($title) {
        // Only modify it when a title is already set.
        if (!empty($title)) {
            $title = $this->get_title($title);
        }

        return $title;
    }

    public function change_document_title_separator($document_title_separator) {
        if ($this->executePlugin) {
            $document_title_separator = $this->get_title_separator();
        }

        return $document_title_separator;
    }

    public function get_title_separator() {
        // The default title-separator is based on the forum-settings.
        $title_separator = $this->options['title_separator'];

        // Allow other plugins to modify the title-separator.
        $title_separator = apply_filters('asgarosforum_title_separator', $title_separator);

        return $title_separator;
    }

    public function get_title($title) {
        if ($this->executePlugin) {
            $metaTitle = $this->getMetaTitle();

            if ($metaTitle) {
				if (empty($title)) {
					$title = $metaTitle;
				} else {
					$title_separator = $this->get_title_separator();
                	$title           = $metaTitle.' '.$title_separator.' '.$title;
				}
            }
        }

        return $title;
    }

    // Gets the pages meta title.
    public function getMetaTitle() {
        // Get the main title by default with disabled default title generation.
        $metaTitle = $this->getMainTitle(false);

        // Apply custom modifications.
        if (!$this->error && $this->current_view) {
            if ($this->current_view === 'forum' && $this->current_forum) {
                $metaTitle = $this->add_current_page_to_title($metaTitle);
            } else if ($this->current_view === 'topic' && $this->current_topic) {
                $metaTitle = $this->add_current_page_to_title($metaTitle);
            }
        }

        return $metaTitle;
    }

    // Adds the current page to a title.
    public function add_current_page_to_title($someString) {
        if ($this->current_page > 0) {
            $currentPage     = $this->current_page + 1;
            $title_separator = $this->get_title_separator();
            $someString     .= ' '.$title_separator.' '.__('Page', 'asgaros-forum').' '.$currentPage;
        }

        return $someString;
    }

    public function prepare() {
        global $post;

        if (is_a($post, 'WP_Post') && $this->shortcode->checkForShortcode($post)) {
            $this->executePlugin       = true;
            $this->options['location'] = $post->ID;
        }

        do_action('asgarosforum_execution_check');

        // Set all base links when executing the forum (get_link() lazily sets links on non-forum pages if needed).
        if ($this->executePlugin) {
            $this->rewrite->set_links();
        }

        if (!$this->executePlugin) {
            return;
        }

        // Parse the URL.
        $this->rewrite->parse_url();

        // Ensure appearance hooks (CSS / wp_head) are attached on forum pages.
        $this->appearance;

        // Update online status.
        $this->online->update_online_status();

        // Only instantiate unread subsystem on views that read or mutate unread state.
        if (empty($this->current_view) || in_array($this->current_view, array('overview', 'forum', 'topic', 'unread', 'markallread'), true)) {
            $this->unread;
        }

        do_action('asgarosforum_prepare');

        switch ($this->current_view) {
            case 'forum':
                $this->setParents($this->current_element, 'forum');
                if ($this->options['enable_rss']) {
                    $this->feed;
                }
                if (!empty($_GET['newtopic'])) {
                    $this->editor;
                    if ($this->options['enable_polls']) {
                        $this->polls;
                    }
                    if ($this->options['enable_mentioning']) {
                        $this->mentioning;
                    }
                }
                break;
            case 'addtopic':
                $this->setParents($this->current_element, 'forum');
                $this->editor;
                if ($this->options['enable_polls']) {
                    $this->polls;
                }
                if ($this->options['enable_mentioning']) {
                    $this->mentioning;
                }
                break;
            case 'movetopic':
                $this->setParents($this->current_element, 'topic');
                break;
            case 'topic':
                $this->setParents($this->current_element, 'topic');
                if ($this->options['enable_rss']) {
                    $this->feed;
                }
                if ($this->options['enable_polls']) {
                    $this->polls;
                }
                if ($this->options['enable_mentioning']) {
                    $this->mentioning;
                }
                if (!empty($_GET['reply'])) {
                    $this->editor;
                }
                break;
            case 'addpost':
                $this->setParents($this->current_element, 'topic');
                $this->editor;
                if ($this->options['enable_mentioning']) {
                    $this->mentioning;
                }
                break;
            case 'editpost':
                $this->setParents($this->current_element, 'post');
                $this->editor;
                if ($this->options['enable_polls']) {
                    $this->polls;
                }
                if ($this->options['enable_mentioning']) {
                    $this->mentioning;
                }
                break;
            case 'markallread':
            case 'unread':
                break;
            case 'subscriptions':
                // Go back to the overview when this functionality is not enabled or the user is not logged-in.
                if (!$this->options['allow_subscriptions'] || !is_user_logged_in()) {
                    $this->current_view = 'overview';
                } else {
                    $this->notifications;
                }
                break;
            case 'search':
                // Go back to the overview when this functionality is not enabled.
                if (!$this->options['enable_search']) {
                    $this->current_view = 'overview';
                } else {
                    $this->search;
                }
                break;
            case 'profile':
            case 'history':
                if (!$this->profile->functionalityEnabled()) {
                    $this->current_view = 'overview';
                }
                break;
            case 'members':
                // Go back to the overview when this functionality is not enabled.
                if (!$this->memberslist->functionality_enabled()) {
                    $this->current_view = 'overview';
                }
                break;
            case 'activity':
                if (!$this->activity->functionality_enabled()) {
                    $this->current_view = 'overview';
                }
                break;
            case 'unapproved':
                // Ensure that the user is at least a moderator.
                if (!$this->permissions->isModerator('current')) {
                    $this->current_view = 'overview';
                } else {
                    $this->approval;
                }
                break;
            case 'reports':
                // Ensure that the user is at least a moderator.
                if (!$this->permissions->isModerator('current')) {
                    $this->current_view = 'overview';
                } else {
                    $this->reports;
                }
                break;
            default:
                $this->current_view = 'overview';
                break;
        }

        if ($this->current_view === 'overview' && $this->permissions->isModerator('current')) {
            $this->reports;
            $this->approval;
        }

        $this->shortcode->handleAttributes();

        // Check access.
        $this->check_access();

        // Override editor settings.
        $this->options_editor = apply_filters('asgarosforum_filter_editor_settings', $this->options_editor);

        // Prevent generation of some head-elements.
        remove_action('wp_head', 'rel_canonical');
        remove_action('wp_head', 'wp_shortlink_wp_head');
        remove_action('wp_head', 'wp_oembed_add_discovery_links');

        if (isset($_POST['submit_action'])) {
            $this->content->do_insertion();
        } else if (isset($_GET['move_topic'])) {
			if (!empty($_REQUEST['_wpnonce'])) {
				if (wp_verify_nonce(sanitize_key($_REQUEST['_wpnonce']), 'asgaros_forum_move_topic')) {
            		$this->moveTopic();
				}
			}
        } else if (isset($_GET['delete_topic'])) {
			if (!empty($_REQUEST['_wpnonce'])) {
				if (wp_verify_nonce(sanitize_key($_REQUEST['_wpnonce']), 'asgaros_forum_delete_topic')) {
					$this->delete_topic($this->current_topic);
				}
			}
        } else if (isset($_GET['remove_post'])) {
			if (!empty($_REQUEST['_wpnonce'])) {
				if (wp_verify_nonce(sanitize_key($_REQUEST['_wpnonce']), 'asgaros_forum_delete_post')) {
					$post_id = (!empty($_GET['post'])) ? absint($_GET['post']) : 0;
            		$this->remove_post($post_id);
				}
			}
        } else if (!empty($_POST['sticky_topic']) || isset($_GET['sticky_topic'])) {
			if (!empty($_REQUEST['_wpnonce'])) {
				if (wp_verify_nonce(sanitize_key($_REQUEST['_wpnonce']), 'asgaros_forum_sticky_topic')) {
					$sticky_mode = 1;

					if (!empty($_POST['sticky_topic'])) {
						$sticky_mode = (int) $_POST['sticky_topic'];
					}

					$this->set_sticky($this->current_topic, $sticky_mode);
				}
			}
        } else if (isset($_GET['unsticky_topic'])) {
			if (!empty($_REQUEST['_wpnonce'])) {
				if (wp_verify_nonce(sanitize_key($_REQUEST['_wpnonce']), 'asgaros_forum_unsticky_topic')) {
            		$this->set_sticky($this->current_topic, 0);
				}
			}
        } else if (isset($_GET['open_topic'])) {
			if (!empty($_REQUEST['_wpnonce'])) {
				if (wp_verify_nonce(sanitize_key($_REQUEST['_wpnonce']), 'asgaros_forum_open_topic')) {
            		$this->change_status('open');
				}
			}
        } else if (isset($_GET['close_topic'])) {
			if (!empty($_REQUEST['_wpnonce'])) {
				if (wp_verify_nonce(sanitize_key($_REQUEST['_wpnonce']), 'asgaros_forum_close_topic')) {
            		$this->change_status('closed');
				}
			}
        } else if (isset($_GET['approve_topic'])) {
			if (!empty($_REQUEST['_wpnonce'])) {
				if (wp_verify_nonce(sanitize_key($_REQUEST['_wpnonce']), 'asgaros_forum_approve_topic')) {
            		$this->approval->approve_topic($this->current_topic);
				}
			}
        } else if (isset($_GET['subscribe_topic'])) {
			if (!empty($_REQUEST['_wpnonce'])) {
				if (wp_verify_nonce(sanitize_key($_REQUEST['_wpnonce']), 'asgaros_forum_subscribe_topic')) {
            		$topic_id = (!empty($_GET['subscribe_topic'])) ? absint($_GET['subscribe_topic']) : 0;
            		$this->notifications->subscribe_topic($topic_id);
				}
			}
        } else if (isset($_GET['unsubscribe_topic'])) {
			if (!empty($_REQUEST['_wpnonce'])) {
				if (wp_verify_nonce(sanitize_key($_REQUEST['_wpnonce']), 'asgaros_forum_unsubscribe_topic')) {
            		$topic_id = (!empty($_GET['unsubscribe_topic'])) ? absint($_GET['unsubscribe_topic']) : 0;
            		$this->notifications->unsubscribe_topic($topic_id);
				}
			}
        } else if (isset($_GET['subscribe_forum'])) {
			if (!empty($_REQUEST['_wpnonce'])) {
				if (wp_verify_nonce(sanitize_key($_REQUEST['_wpnonce']), 'asgaros_forum_subscribe_forum')) {
					$forum_id = (!empty($_GET['subscribe_forum'])) ? absint($_GET['subscribe_forum']) : 0;
					$this->notifications->subscribe_forum($forum_id);
				}
			}
        } else if (isset($_GET['unsubscribe_forum'])) {
			if (!empty($_REQUEST['_wpnonce'])) {
				if (wp_verify_nonce(sanitize_key($_REQUEST['_wpnonce']), 'asgaros_forum_unsubscribe_forum')) {
					$forum_id = (!empty($_GET['unsubscribe_forum'])) ? absint($_GET['unsubscribe_forum']) : 0;
					$this->notifications->unsubscribe_forum($forum_id);
				}
			}
        } else if (isset($_GET['report_add'])) {
			if (!empty($_REQUEST['_wpnonce'])) {
				if (wp_verify_nonce(sanitize_key($_REQUEST['_wpnonce']), 'asgaros_forum_report_add')) {
					$post_id     = (!empty($_GET['post'])) ? absint($_GET['post']) : 0;
					$reporter_id = get_current_user_id();

					$this->reports->add_report($post_id, $reporter_id);
				}
			}
        } else if (!empty($_GET['report_delete']) && is_numeric($_GET['report_delete'])) {
			if (!empty($_REQUEST['_wpnonce'])) {
				if (wp_verify_nonce(sanitize_key($_REQUEST['_wpnonce']), 'asgaros_forum_report_delete')) {
					$this->reports->remove_report(sanitize_key($_GET['report_delete']));
				}
			}
        }

        do_action('asgarosforum_prepare_'.$this->current_view);
    }

    public function check_access() {
        // Check login access.
        if ($this->options['require_login'] && !is_user_logged_in()) {
            $this->error = __('Sorry, only logged-in users can access the forum.', 'asgaros-forum');
            $this->error = apply_filters('asgarosforum_filter_error_message_require_login', $this->error);
            return;
        }

        // Check category access.
        // Can be possibly combined with the can_access_category() function.
        $this->category_access_level = get_term_meta($this->current_category, 'category_access', true);

        if ($this->category_access_level) {
            if ($this->category_access_level === 'loggedin' && !is_user_logged_in()) {
                $this->error = __('Sorry, only logged-in users can access this category.', 'asgaros-forum');
                return;
            }

            if ($this->category_access_level === 'moderator' && !$this->permissions->isModerator('current')) {
                $this->error = __('Sorry, you cannot access this area.', 'asgaros-forum');
                return;
            }
        }

        // Check usergroups access.
        if (!AsgarosForumUserGroups::checkAccess($this->current_category)) {
            $this->error = __('Sorry, you cannot access this area.', 'asgaros-forum');
            return;
        }

        if ($this->current_view === 'topic' || $this->current_view === 'addpost') {
            // Check topic-access.
            if ($this->options['require_login_posts'] && !is_user_logged_in()) {
                $this->error = __('Sorry, only logged-in users can access this topic.', 'asgaros-forum');
                return;
            }

            // Check unapproved-topic access.
            if (!$this->approval->is_topic_approved($this->current_topic) && !$this->permissions->isModerator('current')) {
                $this->rewrite->redirect('overview');
            }
        }

        // Check custom access.
        $custom_access = apply_filters('asgarosforum_filter_check_access', true, $this->current_category);

        if (!$custom_access) {
            $this->error = __('Sorry, you cannot access this area.', 'asgaros-forum');
            return;
        }

        // Add a login-notice if necessary.
        if (!is_user_logged_in() && !$this->options['allow_guest_postings']) {
            $show_login    = $this->showLoginLink();
            $show_register = $this->showRegisterLink();

            $notice = '';

            if ($show_login) {
                $login_link = '<u><a class="'.$show_login['menu_class'].'" href="'.$show_login['menu_url'].'">'.$show_login['menu_link_text'].'</a></u>';

                if ($show_register) {
                    $register_link = '<u><a class="'.$show_register['menu_class'].'" href="'.$show_register['menu_url'].'">'.$show_register['menu_link_text'].'</a></u>';
                    $notice        = sprintf(esc_html__('Please %1$s or %2$s to create posts and topics.', 'asgaros-forum'), $login_link, $register_link);
                } else {
                    $notice = sprintf(esc_html__('Please %s to create posts and topics.', 'asgaros-forum'), $login_link);
                }
            } else {
                $notice = __('You need to log in to create posts and topics.', 'asgaros-forum');
            }

            $notice = apply_filters('asgarosforum_filter_login_message', $notice);

            $this->add_notice($notice);
        }
    }

    public function enqueue_css_js() {
        $has_widgets = is_active_widget(false, false, 'asgarosforumrecentposts_widget', true)
            || is_active_widget(false, false, 'asgarosforumrecenttopics_widget', true)
            || is_active_widget(false, false, 'asgarosforumsearch_widget', true);

        $use_inline_css   = $this->executePlugin && $this->use_inline_css();
        $use_inline_icons = $this->use_inline_svg_icons();

        if ($has_widgets || ($this->executePlugin && !$use_inline_css)) {
            if ($this->options['load_fontawesome']) {
                if ($use_inline_icons) {
                    if (!$use_inline_css) {
                        wp_enqueue_style('af-icons', $this->plugin_url.'skin/icons.css', array(), $this->version);
                    }
                } else {
                    wp_enqueue_style('af-fontawesome', $this->plugin_url.'libs/fontawesome/css/all.min.css', array(), $this->version);
                }
            }

            if ($this->options['load_fontawesome_compat_v4'] && !$use_inline_icons) {
                wp_enqueue_style('af-fontawesome-compat-v4', $this->plugin_url.'libs/fontawesome/css/v4-shims.min.css', array(), $this->version);
            }

            if ($has_widgets) {
                wp_enqueue_style('af-widgets', $this->plugin_url.'skin/widgets.css', array(), $this->version);
            }
        }

        if (!$this->executePlugin) {
            return;
        }

        if (!$use_inline_css) {
            wp_enqueue_style('af-style', $this->plugin_url.'skin/style.css', array(), $this->version);

            if (is_rtl()) {
                wp_enqueue_style('af-rtl', $this->plugin_url.'skin/rtl.css', array(), $this->version);
            }
        }

        // Pure vanilla deferred JS with zero jQuery / Backbone / Underscore / wp-api dependencies.
        wp_enqueue_script(
            'asgarosforum-js',
            $this->plugin_url.'js/script.js',
            array(),
            $this->version,
            array(
                'in_footer' => true,
                'strategy'  => 'defer',
            )
        );

        $home_url       = $this->get_link('home', false, false, '', false);
        $home_canonical = !empty($this->options['location']) ? get_permalink($this->options['location']) : $home_url;
        $home_parts     = wp_parse_url($home_canonical ?: $home_url);
        $home_path      = isset($home_parts['path']) ? $home_parts['path'] : '/';
        $home_query     = isset($home_parts['query']) ? $home_parts['query'] : '';

        $api_settings = array(
            'root'               => esc_url_raw(rest_url()),
            'nonce'              => wp_create_nonce('wp_rest'),
            'topicid'            => absint($this->current_topic),
            'forumHomePath'      => $home_path,
            'forumHomeQuery'     => $home_query,
            'forumHomeCanonical' => esc_url_raw($home_canonical ?: $home_url),
            'enablePjax'         => (bool) apply_filters('asgarosforum_enable_pjax', true),
            'reactionError'      => __('Could not update your reaction. Please try again.', 'asgaros-forum'),
        );
        wp_add_inline_script('asgarosforum-js', 'window.wpApiSettings = '.wp_json_encode($api_settings).';', 'before');

        // Only enqueue TinyMCE spoiler toolbar script on editor views; read-view spoiler toggles live in js/script.js.
        if ($this->options['enable_spoilers'] && $this->is_editor_view()) {
            wp_enqueue_script('asgarosforum-js-spoilers', $this->plugin_url.'js/script-spoilers.js', array('jquery'), $this->version, true);
        }

        do_action('asgarosforum_enqueue_css_js');
    }

    public function strip_unneeded_assets() {
        if (!$this->executePlugin || is_admin()) {
            return;
        }
        if (!apply_filters('asgarosforum_strip_bloat_assets', true)) {
            return;
        }

        // Remove WordPress emoji inline script & stylesheet on forum pages.
        remove_action('wp_head', 'print_emoji_detection_script', 7);
        remove_action('wp_print_styles', 'print_emoji_styles');
        remove_action('wp_enqueue_scripts', 'wp_enqueue_emoji_styles');

        // Dequeue non-forum plugin/carousel bloat while leaving site-wide theme fonts & block styles intact so navigation stays uniform across the site.
        $bloat_styles = apply_filters(
            'asgarosforum_strip_style_handles',
            array(
                'wc-blocks-style',
                'wp-polls',
                'wp-polls-rtl',
                'swiper',
                'bloghash-swiper',
                'mailpoet_public',
            )
        );
        foreach ($bloat_styles as $handle) {
            wp_dequeue_style($handle);
        }

        if (!is_admin_bar_showing() && !$this->is_editor_view()) {
            wp_dequeue_style('dashicons');
        }

        $bloat_scripts = apply_filters(
            'asgarosforum_strip_script_handles',
            array(
                'wp-embed',
                'wp-polls',
                'swiper',
                'bloghash-swiper',
                'flexibility',
                'bloghash-flexibility',
                'imagesloaded',
                'mailpoet_public',
            )
        );
        foreach ($bloat_scripts as $handle) {
            wp_dequeue_script($handle);
        }

        // Drop jquery-migrate when not in an editor view; core jQuery remains available if the theme needs it.
        if (!$this->is_editor_view()) {
            $scripts = wp_scripts();
            if (isset($scripts->registered['jquery']) && !empty($scripts->registered['jquery']->deps)) {
                $scripts->registered['jquery']->deps = array_values(
                    array_diff($scripts->registered['jquery']->deps, array('jquery-migrate'))
                );
            }
        }
    }

    private function minify_css($css) {
        if ($css === '') {
            return '';
        }
        // Strip block comments and collapse line breaks/indentation without altering data:image/svg+xml URLs.
        $css = preg_replace('#/\*.*?\*/#s', '', $css);
        $css = preg_replace('/[\r\n\t]+/', ' ', $css);
        $css = preg_replace('/\s{2,}/', ' ', $css);
        return trim($css);
    }

    public function get_inline_forum_css() {
        static $request_css = null;
        if ($request_css !== null) {
            return $request_css;
        }

        $is_rtl          = is_rtl() ? '1' : '0';
        $use_icons       = ($this->options['load_fontawesome'] && $this->use_inline_svg_icons()) ? '1' : '0';
        $appearance_hash = (string) get_option('asgarosforum_appearance_css_hash', '');
        $cache_key       = 'inline_css:'.$this->version.':'.$is_rtl.':'.$use_icons.':'.$appearance_hash;

        $cached = AsgarosForumCache::get('content', $cache_key, $found);
        if ($found && is_string($cached) && $cached !== '') {
            $request_css = $cached;
            return $request_css;
        }

        $parts = array();
        $style = $this->read_file($this->plugin_path.'skin/style.css');
        if ($style !== false) {
            $parts[] = $style;
        }
        if ($use_icons === '1') {
            $icons = $this->read_file($this->plugin_path.'skin/icons.css');
            if ($icons !== false) {
                $parts[] = $icons;
            }
        }
        if ($is_rtl === '1') {
            $rtl = $this->read_file($this->plugin_path.'skin/rtl.css');
            if ($rtl !== false) {
                $parts[] = $rtl;
            }
        }
        $custom = $this->appearance->get_custom_css_for_inline();
        if (!empty($custom)) {
            $parts[] = $custom;
        }

        $minified = $this->minify_css(implode("\n", $parts));
        if ($minified !== '') {
            AsgarosForumCache::set('content', $cache_key, $minified, 3600);
        }
        $request_css = $minified;
        return $request_css;
    }

    public function print_inline_forum_css() {
        if (!$this->executePlugin || !$this->use_inline_css()) {
            return;
        }
        $css = $this->get_inline_forum_css();
        if ($css !== '') {
            echo '<style id="af-critical-css">'.$css.'</style>'.PHP_EOL;
        }
    }

    public function get_speculation_rules_config() {
        $home_link  = $this->get_link('home', false, false, '', false);
        $parsed     = wp_parse_url($home_link);
        $path       = isset($parsed['path']) ? $parsed['path'] : '/';
        $query      = isset($parsed['query']) ? $parsed['query'] : '';
        $base_match = ($query !== '') ? $path.'?'.$query.'*' : rtrim($path, '/').'/*';

        $exclusions = array(
            array('not' => array('href_matches' => '*_wpnonce=*')),
            array('not' => array('href_matches' => '*delete_topic=*')),
            array('not' => array('href_matches' => '*remove_post=*')),
            array('not' => array('href_matches' => '*move_topic=*')),
            array('not' => array('href_matches' => '*sticky_topic=*')),
            array('not' => array('href_matches' => '*unsticky_topic=*')),
            array('not' => array('href_matches' => '*open_topic=*')),
            array('not' => array('href_matches' => '*close_topic=*')),
            array('not' => array('href_matches' => '*approve_topic=*')),
            array('not' => array('href_matches' => '*subscribe_*')),
            array('not' => array('href_matches' => '*unsubscribe_*')),
            array('not' => array('href_matches' => '*report_*')),
            array('not' => array('href_matches' => '*markallread*')),
            array('not' => array('href_matches' => '*addtopic*')),
            array('not' => array('href_matches' => '*addpost*')),
            array('not' => array('href_matches' => '*editpost*')),
            array('not' => array('href_matches' => '*movetopic*')),
            array('not' => array('href_matches' => '*reply=1*')),
            array('not' => array('href_matches' => '*newtopic=1*')),
            array('not' => array('href_matches' => '*wp-login*')),
            array('not' => array('href_matches' => '*wp-admin*')),
            array('not' => array('href_matches' => '*logout*')),
            array('not' => array('selector_matches' => '[data-no-prerender], [target="_blank"], .forum-editor-button, .forum-editor-quote-button, .delete-forum-post')),
        );

        $where = array(
            'and' => array_merge(
                array(
                    array('href_matches' => $base_match),
                    array('selector_matches' => '#af-wrapper a'),
                ),
                $exclusions
            ),
        );

        return array(
            'prefetch'  => array(
                array(
                    'where'     => $where,
                    'eagerness' => 'moderate',
                ),
            ),
            'prerender' => array(
                array(
                    'where'     => $where,
                    'eagerness' => 'conservative',
                ),
            ),
        );
    }

    public function print_speculation_rules() {
        if ($this->has_error() || is_admin()) {
            return;
        }
        if (!apply_filters('asgarosforum_enable_speculation_rules', true)) {
            return;
        }
        // On non-forum pages, hover-prefetch the forum home link so clicking "Forum" from the main site feels instant.
        if (!$this->executePlugin) {
            if (is_user_logged_in() || !$this->options['require_login']) {
                $home_link = $this->get_link('home', false, false, '', false);
                if (!empty($home_link)) {
                    $non_forum_rules = array(
                        'prefetch' => array(
                            array(
                                'source'    => 'list',
                                'urls'      => array($home_link),
                                'eagerness' => 'moderate',
                            ),
                        ),
                    );
                    echo '<script type="speculationrules">'.wp_json_encode($non_forum_rules, JSON_UNESCAPED_SLASHES).'</script>'.PHP_EOL;
                }
            }
            return;
        }
        if (apply_filters('asgarosforum_enable_pjax', true)) {
            return;
        }
        echo '<script type="speculationrules">'.wp_json_encode($this->get_speculation_rules_config(), JSON_UNESCAPED_SLASHES).'</script>'.PHP_EOL;
    }

    public function send_server_timing_header() {
        if (!$this->executePlugin || is_admin() || headers_sent()) {
            return;
        }
        $dur_ms  = round((microtime(true) - $this->request_start_time) * 1000, 1);
        $queries = max(0, (int) $this->db->num_queries - $this->request_start_queries);
        $cache   = AsgarosForumCache::enabled() ? 'ext' : 'local';
        $spec    = $this->is_speculative_request() ? ';desc="speculative"' : '';
        header(sprintf('Server-Timing: af_boot;dur=%.1f, af_db;desc="%dq", af_cache;desc="%s"%s', $dur_ms, $queries, $cache, $spec), false);
    }

    // Add certain classes to body-tag.
    public function add_body_classes($classes) {
        if ($this->executePlugin) {
            $classes[] = 'asgaros-forum';
            $classes[] = 'asgaros-forum-'.$this->current_view;
        }

        return $classes;
    }

    // Gets the pages main title.
    public function getMainTitle($setDefaultTitle = true) {
        $mainTitle = false;

        if ($setDefaultTitle) {
            $mainTitle = stripslashes($this->options['forum_title']);
        }

        if (!$this->error && $this->current_view) {
            if ($this->current_view === 'forum' && $this->current_forum) {
                $mainTitle = esc_html(stripslashes($this->current_forum_name));
            } else if ($this->current_view === 'topic' && $this->current_topic) {
                $mainTitle = esc_html(stripslashes($this->current_topic_name));
            } else if ($this->current_view === 'editpost') {
                $mainTitle = __('Edit Post', 'asgaros-forum');
            } else if ($this->current_view === 'addpost') {
                $mainTitle = __('Post Reply', 'asgaros-forum').': '.esc_html(stripslashes($this->current_topic_name));
            } else if ($this->current_view === 'addtopic') {
                $mainTitle = __('New Topic', 'asgaros-forum');
            } else if ($this->current_view === 'movetopic') {
                $mainTitle = __('Move Topic', 'asgaros-forum');
            } else if ($this->current_view === 'search') {
                $mainTitle = __('Search', 'asgaros-forum');
            } else if ($this->current_view === 'subscriptions') {
                $mainTitle = __('Subscriptions', 'asgaros-forum');
            } else if ($this->current_view === 'profile') {
                $mainTitle = $this->profile->get_profile_title();
            } else if ($this->current_view === 'history') {
                $mainTitle = $this->profile->get_history_title();
            } else if ($this->current_view === 'members') {
                $mainTitle = __('Members', 'asgaros-forum');
            } else if ($this->current_view === 'activity') {
                $mainTitle = __('Activity', 'asgaros-forum');
            } else if ($this->current_view === 'unread') {
                $mainTitle = __('Unread Topics', 'asgaros-forum');
            } else if ($this->current_view === 'unapproved') {
                $mainTitle = __('Unapproved Topics', 'asgaros-forum');
            } else if ($this->current_view === 'reports') {
                $mainTitle = __('Reports', 'asgaros-forum');
            }
        }

        return $mainTitle;
    }

    // Holds all notices.
    private $notices = array();

    // Adds a new notice to the notices array.
    public function add_notice($notice_message, $notice_link = false, $notice_icon = false) {
        $this->notices[] = array(
            'message' => $notice_message,
            'link'    => $notice_link,
            'icon'    => $notice_icon,
        );
    }

    // Renders a single given notice.
    public function render_notice($notice_message, $notice_link = false, $notice_icon = false, $in_panel = false) {
        if ($in_panel) { echo '<div class="notices-panel">'; }

        echo '<div class="notice">';

        if ($notice_icon) {
            echo '<span class="notice-icon '.esc_attr($notice_icon).'"></span>';
        }

        if ($notice_link) { echo '<a href="'.esc_url($notice_link).'">'; }

        echo wp_kses_post($notice_message);

        if ($notice_link) { echo '</a>'; }

        echo '</div>';

        if ($in_panel) { echo '</div>'; }
    }

    // Renders all existing notices.
    public function render_notices() {
        if (!empty($this->notices)) {
            echo '<div class="notices-panel">';

            foreach ($this->notices as $notice) {
                $this->render_notice($notice['message'], $notice['link'], $notice['icon']);
            }

            echo '</div>';
        }
    }

    public function forum() {
        AsgarosForumCache::prime_generations(array('content', 'users', 'forums'));
        if (is_user_logged_in() && !$this->has_error() && !$this->is_partial_request()) {
            AsgarosForumEdgeCache::prime_session(get_current_user_id());
        }
        ob_start();
        $spec_attr = ($this->is_speculative_request() && $this->current_view === 'topic' && (int) $this->current_topic > 0)
            ? ' data-speculative-topic-id="'.absint($this->current_topic).'"'
            : '';
        echo '<div id="af-wrapper"'.$spec_attr.'>';

        do_action('asgarosforum_content_top');
        do_action('asgarosforum_'.$this->current_view.'_custom_content_top');

        // Show Header Area except for single posts.
        if ($this->current_view !== 'post' && apply_filters('asgarosforum_filter_show_header', true)) {
            $this->showHeader();

            do_action('asgarosforum_content_header');
        }

        $this->error = apply_filters('asgarosforum_filter_error', $this->error);

        if ($this->has_error()) {
            $this->render_error();
        } else if ($this->current_view === 'post') {
            $this->showSinglePost();
        } else {
            $this->render_notices();
            $this->showMainTitleAndDescription();

            switch ($this->current_view) {
                case 'search':
                    $this->search->show_search_results();
                    break;
                case 'subscriptions':
                    $this->notifications->show_subscription_overview();
                    break;
                case 'movetopic':
                    $this->showMoveTopic();
                    break;
                case 'forum':
                    $this->show_forum();
                    break;
                case 'topic':
                    $this->showTopic();
                    break;
                case 'addtopic':
                case 'addpost':
                case 'editpost':
                    $this->editor->showEditor($this->current_view);
                    break;
                case 'profile':
                    $this->profile->show_profile();
                    break;
                case 'history':
                    $this->profile->show_history();
                    break;
                case 'members':
                    $this->memberslist->show_memberslist();
                    break;
                case 'activity':
                    $this->activity->show_activity();
                    break;
                case 'unread':
                    $this->unread->show_unread_topics();
                    break;
                case 'unapproved':
                    $this->approval->show_unapproved_topics();
                    break;
                case 'reports':
                    $this->reports->show_reports();
                    break;
                default:
                    $this->overview();
                    break;
            }

            // Action hook for optional bottom navigation elements.
            echo '<div id="bottom-navigation">';
            if ($this->options['allow_subscriptions'] && is_user_logged_in() && !isset($this->lazy_subsystems['notifications'])) {
                $this->render_bottom_subscription_link($this->current_view);
            }
            do_action('asgarosforum_bottom_navigation', $this->current_view);
            echo '</div>';
        }

        do_action('asgarosforum_content_bottom');
        do_action('asgarosforum_'.$this->current_view.'_custom_content_bottom');

        echo '<div class="clear"></div>';
        echo '</div>';
        return ob_get_clean();
    }

    public function render_bottom_subscription_link($current_view) {
        if ($current_view !== 'topic' && $current_view !== 'forum') {
            return;
        }

        $user_id = get_current_user_id();
        $level   = 1;
        if (!empty(get_user_meta($user_id, 'asgarosforum_subscription_global_topics', true))) {
            $level = 2;
        } else if (!empty(get_user_meta($user_id, 'asgarosforum_subscription_global_posts', true))) {
            $level = 3;
        }

        if ($current_view === 'topic') {
            $topic_id = $this->current_topic;
            if (!$this->approval->is_topic_approved($topic_id)) {
                return;
            }
            echo '<span id="topic-subscription" class="fas fa-envelope"></span>';
            $subs = get_user_meta($user_id, 'asgarosforum_subscription_topic');
            if ($level == 3) {
                $link = $this->get_link('subscriptions');
                $text = __('You are subscribed to <b>all</b> topics.', 'asgaros-forum');
            } else if ($subs && in_array($topic_id, $subs)) {
                $link = $this->get_link('topic', $topic_id, array(
                    'unsubscribe_topic' => $topic_id,
                    '_wpnonce'          => wp_create_nonce('asgaros_forum_unsubscribe_topic'),
                ));
                $text = __('<b>Unsubscribe</b> from this topic.', 'asgaros-forum');
            } else {
                $link = $this->get_link('topic', $topic_id, array(
                    'subscribe_topic' => $topic_id,
                    '_wpnonce'        => wp_create_nonce('asgaros_forum_subscribe_topic'),
                ));
                $text = __('<b>Subscribe</b> to this topic.', 'asgaros-forum');
            }
            echo '<a href="'.esc_url($link).'">'.wp_kses_post($text).'</a>';
        } else {
            $forum_id = $this->current_forum;
            echo '<span id="forum-subscription" class="fas fa-envelope"></span>';
            $subs = get_user_meta($user_id, 'asgarosforum_subscription_forum');
            if ($level > 1) {
                $link = $this->get_link('subscriptions');
                $text = __('You are subscribed to <b>all</b> forums.', 'asgaros-forum');
            } else if ($subs && in_array($forum_id, $subs)) {
                $link = $this->get_link('forum', $forum_id, array(
                    'unsubscribe_forum' => $forum_id,
                    '_wpnonce'          => wp_create_nonce('asgaros_forum_unsubscribe_forum'),
                ));
                $text = __('<b>Unsubscribe</b> from this forum.', 'asgaros-forum');
            } else {
                $link = $this->get_link('forum', $forum_id, array(
                    'subscribe_forum' => $forum_id,
                    '_wpnonce'        => wp_create_nonce('asgaros_forum_subscribe_forum'),
                ));
                $text = __('<b>Subscribe</b> to this forum.', 'asgaros-forum');
            }
            echo '<a href="'.esc_url($link).'">'.wp_kses_post($text).'</a>';
        }
    }

    public function showMainTitleAndDescription() {
        $mainTitle = $this->getMainTitle();

        echo '<h1 class="main-title main-title-'.esc_attr($this->current_view).'">';

        // Show lock symbol for closed topics.
        if ($this->current_view == 'topic' && $this->is_topic_closed($this->current_topic)) {
            echo '<span class="main-title-icon fas fa-lock"></span>';
        }

        echo esc_html($mainTitle);
        echo '</h1>';

        if ($this->current_view === 'forum' && $this->options['show_description_in_forum'] && !empty($this->current_description)) {
            $forum_object = $this->content->get_forum($this->current_forum);

            echo '<div class="main-description">'.esc_html(stripslashes($forum_object->description)).'</div>';
        }
    }

    public function overview() {
        if (!$this->statistics_initialized) {
            $this->statistics_initialized = true;
            new AsgarosForumStatistics($this);
        }
        $categories = $this->content->get_categories();

        require 'views/overview.php';
    }

    public function showSinglePost() {
        $counter      = 0;
        $topicStarter = $this->get_topic_starter($this->current_topic);
        $post         = $this->content->get_post($this->current_post);

        if ($post) {
            if ($this->options['enable_reactions']) {
                $this->reactions->load_reactions_for_posts(array($post->id));
            }
            $uids = array_filter(array((int) $post->author_id, (int) $post->author_edit));
            if (!empty($uids)) {
                cache_users($uids);
                AsgarosForumUserGroups::preload_user_groups($uids);
            }
            $this->mentioning->preload_mentions_for_posts(array($post));
        }

        require 'views/post-element.php';
    }

    public function show_forum() {
        require 'views/forum.php';
    }

    public function render_forum_element($forum) {
		$custom_rendering = apply_filters('asgarosforum_render_custom_forum_element_decision', false, $forum);

		if ($custom_rendering === true) {
			do_action('asgarosforum_render_custom_forum_element', $forum);
		} else {
			// Get counters and format them.
			$count_topics      = $this->get_forum_topic_counter($forum->id);
			$count_topics_i18n = number_format_i18n($count_topics);
			$count_posts       = $this->get_forum_post_counter($forum->id);
			$count_posts_i18n  = number_format_i18n($count_posts);

			// Get the read/unread status of a forum.
			$unread_status = $this->unread->get_status_forum($forum->id, $count_topics);

			echo '<div class="content-element forum" id="forum-'.esc_attr($forum->id).'">';
				$forum_icon = trim(esc_html(stripslashes($forum->icon)));
				$forum_icon = (empty($forum_icon)) ? 'fas fa-comments' : $forum_icon;
                $forum_link = $this->get_link('forum', absint($forum->id));

				echo '<div class="forum-status '.esc_attr($unread_status).'">';
                    echo '<i class="'.esc_attr($forum_icon).'"></i>';
                echo '</div>';
				echo '<div class="forum-name">';
					echo '<a class="forum-title" href="'.esc_url($forum_link).'">';
                        echo esc_html(stripslashes($forum->name));
                    echo '</a>';

					// Show the description of the forum when it is not empty.
					$forum_description = stripslashes($forum->description);
					if (!empty($forum_description)) {
						echo '<small class="forum-description">'.esc_html($forum_description).'</small>';
					}

					// Show forum stats.
					echo '<small class="forum-stats">';
						printf(_n('%s Topic', '%s Topics', absint($count_topics), 'asgaros-forum'), esc_html($count_topics_i18n));
						echo '&nbsp;&middot;&nbsp;';
						printf(_n('%s Post', '%s Posts', absint($count_posts), 'asgaros-forum'), esc_html($count_posts_i18n));
					echo '</small>';

					echo '<small class="forum-lastpost-small">';
						$this->render_lastpost_in_forum($forum->id, true);
					echo '</small>';

					// Show subforums.
					if ($forum->count_subforums > 0) {
						echo '<small class="forum-subforums">';
						echo '<b>'.esc_html__('Subforums', 'asgaros-forum').':</b>&nbsp;';

						$subforums          = $this->get_forums($forum->parent_id, $forum->id);
						$subforumsFirstDone = false;

						foreach ($subforums as $subforum) {
							echo ($subforumsFirstDone) ? '&nbsp;&middot;&nbsp;' : '';
							echo '<a href="'.esc_url($this->get_link('forum', absint($subforum->id))).'">'.esc_html(stripslashes($subforum->name)).'</a>';
							$subforumsFirstDone = true;
						}

						echo '</small>';
					}
				echo '</div>';
				do_action('asgarosforum_custom_forum_column', $forum->id);
				echo '<div class="forum-poster">';
					$this->render_lastpost_in_forum($forum->id);
				echo '</div>';
			echo '</div>';
		}

        do_action('asgarosforum_after_forum');
    }

    public function render_topic_element($topic_object, $topic_type = 'topic-normal', $show_topic_location = false) {
        $lastpost_data = $this->get_lastpost_in_topic($topic_object->id);
        $unread_status = $this->unread->get_status_topic($topic_object->id);
        $topic_title   = esc_html(stripslashes($topic_object->name));

        echo '<div class="content-element topic '.esc_attr($topic_type).'">';
            echo '<div class="topic-status '.esc_attr($unread_status).'"><i class="far fa-comments"></i></div>';
            echo '<div class="topic-name">';
                if ($this->is_topic_sticky($topic_object->id)) {
                    echo '<span class="topic-icon fas fa-thumbtack" title="'.esc_attr__('This topic is pinned', 'asgaros-forum').'"></span>';
                }

                if ($this->is_topic_closed($topic_object->id)) {
                    echo '<span class="topic-icon fas fa-lock" title="'.esc_attr__('This topic is closed', 'asgaros-forum').'"></span>';
                }

                if ($this->polls->has_poll($topic_object->id)) {
                    echo '<span class="topic-icon fas fa-poll-h" title="'.esc_attr__('This topic contains a poll', 'asgaros-forum').'"></span>';
                }

                echo '<a href="'.esc_url($this->get_link('topic', absint($topic_object->id))).'" title="'.esc_attr($topic_title).'">';
                echo esc_html($topic_title);
                echo '</a>';

                echo '<small>';
                echo esc_html__('By', 'asgaros-forum').'&nbsp;'.$this->getUsername($topic_object->author_id);

                // Show the name of the forum in which a topic is located in. This is currently only used for search results.
                if ($show_topic_location) {
                    echo '&nbsp;&middot;&nbsp;';
                    echo esc_html__('In', 'asgaros-forum').'&nbsp;';
                    echo '<a href="'.esc_url($this->rewrite->get_link('forum', absint($topic_object->forum_id))).'">';
                    echo esc_html(stripslashes($topic_object->forum_name));
                    echo '</a>';
                }

                $this->pagination->renderTopicOverviewPagination($topic_object->id, ($topic_object->answers + 1));

                echo '</small>';

                // Show topic stats.
                echo '<small class="topic-stats">';
                    $count_answers_i18n = number_format_i18n($topic_object->answers);
                    printf(_n('%s Reply', '%s Replies', absint($topic_object->answers), 'asgaros-forum'), esc_html($count_answers_i18n));

                    if ($this->options['count_topic_views']) {
                        $count_views_i18n = number_format_i18n($topic_object->views);
                        echo '&nbsp;&middot;&nbsp;';
                        printf(_n('%s View', '%s Views', absint($topic_object->views), 'asgaros-forum'), esc_html($count_views_i18n));
                    }
                echo '</small>';

                // Show lastpost info.
                echo '<small class="topic-lastpost-small">';
                    $this->render_lastpost_in_topic($topic_object->id, true);
                echo '</small>';
            echo '</div>';
            do_action('asgarosforum_custom_topic_column', $topic_object->id);
            echo '<div class="topic-poster">';
				$this->render_lastpost_in_topic($topic_object->id);
			echo '</div>';
        echo '</div>';

        do_action('asgarosforum_after_topic');
    }

    // Renders all subforums inside of a category/forum combination.
    public function render_subforums($category_id, $forum_id) {
        $subforums = $this->get_forums($category_id, $forum_id);

        if (!empty($subforums)) {
            $sub_ids = array();
            foreach ($subforums as $sf) {
                $sub_ids[] = (int) $sf->id;
            }
            $this->prime_forum_stats_for_ids($sub_ids);
            $this->unread->prime_forum_unread_status($sub_ids);
            $this->prime_forum_lastposts($sub_ids);

            echo '<div class="title-element">';
                echo esc_html__('Subforums', 'asgaros-forum');
                echo '<span class="last-post-headline">'.esc_html__('Last post', 'asgaros-forum').'</span>';
            echo '</div>';

            echo '<div class="content-container">';
                foreach ($subforums as $forum) {
                    $this->render_forum_element($forum);
                }
            echo '</div>';
        }
    }

    private $current_topic_slug = null;
    private $topic_starter_cache = array();

    public function showTopic() {
        // Create a unique slug for this topic if necessary (reuse slug fetched in setParents when available).
        if ($this->current_topic_slug === null || $this->current_topic_slug === '') {
            $topic = $this->content->get_topic($this->current_topic);

            if ($topic && empty($topic->slug)) {
                $slug = $this->rewrite->create_unique_slug($topic->name, $this->tables->topics, 'topic');
                $this->db->update($this->tables->topics, array('slug' => $slug), array('id' => $topic->id), array('%s'), array('%d'));
                $this->current_topic_slug = $slug;
                $this->rewrite->prime_slug_cache('topic', array($topic->id => $slug));
            } else if ($topic) {
                $this->current_topic_slug = $topic->slug;
                $this->rewrite->prime_slug_cache('topic', array($topic->id => $topic->slug));
            }
        }

        // Get posts of topic.
        $posts = $this->get_posts();

        if ($posts) {
            $this->incrementTopicViews();
            $this->polls->render_poll($this->current_topic);
            $this->render_sticky_panel();

            echo '<div class="pages-and-menu">';
                $paginationRendering = $this->pagination->renderPagination($this->tables->posts, $this->current_topic);
                echo $paginationRendering;
                echo $this->show_topic_menu();
                echo '<div class="clear"></div>';
            echo '</div>';

            // Batch-prime reactions (for ONLY the current page's posts), authors, usergroups, and @mentions.
            $post_ids = array();
            $user_ids = array();
            foreach ($posts as $p) {
                $post_ids[] = (int) $p->id;
                if (!empty($p->author_id)) {
                    $user_ids[(int) $p->author_id] = (int) $p->author_id;
                }
                if (!empty($p->author_edit)) {
                    $user_ids[(int) $p->author_edit] = (int) $p->author_edit;
                }
            }

            if ($this->options['enable_reactions']) {
                $this->reactions->load_reactions_for_posts($post_ids);
            }
            if (!empty($user_ids)) {
                $uid_list = array_values($user_ids);
                cache_users($uid_list);
                AsgarosForumUserGroups::preload_user_groups($uid_list);
            }
            $this->mentioning->preload_mentions_for_posts($posts);

            // Hoist loop-invariant values for post-element.php.
            $allowed_html           = wp_kses_allowed_html('post');
            $allowed_html['iframe'] = array(
                'width'           => array(),
                'height'          => array(),
                'src'             => array(),
                'frameborder'     => array(),
                'allowfullscreen' => array(),
            );
            $post_avatar_size = $this->options['enable_avatars'] ? apply_filters('asgarosforum_filter_avatar_size', 64) : 64;

            $counter             = 0;
            $topicStarter        = $this->get_topic_starter($this->current_topic);
            $post_username_cache = array();
            $post_sig_html_cache = array();
            $is_topic_approved   = $this->approval->is_topic_approved($this->current_topic);
            foreach ($posts as $post) {
                require 'views/post-element.php';
            }
            $this->editor->showEditor('addpost', true);

            echo '<div class="pages-and-menu">';
                echo $paginationRendering;
                echo $this->show_topic_menu(false);
                echo '<div class="clear"></div>';
            echo '</div>';
        } else {
            echo '<div class="pages-and-menu">';
                // Render delete-button for empty topics.
				$current_user_id = get_current_user_id();

				if ($this->permissions->can_delete_topic($current_user_id, $this->current_topic)) {
					$delete_topic_link = $this->get_link('topic', $this->current_topic, array(
						'delete_topic' => 1,
						'_wpnonce'     => wp_create_nonce('asgaros_forum_delete_topic'),
					));

					echo '<div class="forum-menu">';
					echo '<a class="button button-red" href="'.esc_url($delete_topic_link).'" onclick="return confirm(\''.esc_attr__('Are you sure you want to remove this?', 'asgaros-forum').'\');">';
						echo '<span class="menu-icon fas fa-trash-alt"></span>';
						echo esc_html__('Delete', 'asgaros-forum');
					echo '</a>';
					echo '</div>';
				}

                echo '<div class="clear"></div>';
            echo '</div>';

            // Show notice that this topic has no posts.
            $this->render_notice(__('Sorry, but there are no posts.', 'asgaros-forum'));
        }
    }

    public function incrementTopicViews() {
        if ($this->is_speculative_request()) {
            return;
        }
        if ($this->options['count_topic_views']) {
            $this->db->query($this->db->prepare("UPDATE {$this->tables->topics} SET views = views + 1 WHERE id = %d", $this->current_topic));
        }
    }

    public function showMoveTopic() {
        if ($this->permissions->isModerator('current')) {
            echo '<form method="post" action="'.esc_url($this->get_link('movetopic', absint($this->current_topic), array(
				'move_topic' => 1,
				'_wpnonce'   => wp_create_nonce('asgaros_forum_move_topic'),
			))).'">';
            echo '<div class="title-element">'.sprintf(__('Move "<strong>%s</strong>" to new forum:', 'asgaros-forum'), esc_html(stripslashes($this->current_topic_name))).'</div>';
            echo '<div class="content-container">';
            echo '<br><select name="newForumID">';

            $categories = $this->content->get_categories();

            if ($categories) {
                foreach ($categories as $category) {
                    $forums = $this->get_forums($category->term_id, 0);

                    if ($forums) {
                        foreach ($forums as $forum) {
                            echo '<option value="'.esc_attr($forum->id).'"'.($forum->id == $this->current_forum ? ' selected="selected"' : '').'>'.esc_html($forum->name).'</option>';

                            if ($forum->count_subforums > 0) {
                                $subforums = $this->get_forums($category->term_id, $forum->id);

                                foreach ($subforums as $subforum) {
                                    echo '<option value="'.esc_attr($subforum->id).'"'.($subforum->id == $this->current_forum ? ' selected="selected"' : '').'>&mdash; '.esc_html($subforum->name).'</option>';
                                }
                            }
                        }
                    }
                }
            }

            echo '</select><br><input class="button button-normal" type="submit" value="'.esc_attr__('Move', 'asgaros-forum').'"><br><br></div></form>';
        } else {
            $this->render_notice(__('You are not allowed to move topics.', 'asgaros-forum'));
        }
    }

    public function get_category_name($category_id) {
        $category = get_term($category_id, 'asgarosforum-category');

        if ($category) {
            return $category->name;
        } else {
            return false;
        }
    }

    public $topic_counter_cache = null;
    public function get_topic_counts() {
        // If the cache is not set yet, create it.
        if ($this->topic_counter_cache === null) {
			// Initialize array.
			$this->topic_counter_cache = array();

            // Get all topic-counters of each forum first.
            $topic_counters = AsgarosForumCache::get('content', 'topic_counts_raw', $tc_found);
            if (!$tc_found || !is_array($topic_counters)) {
                $topic_counters = $this->db->get_results("SELECT parent_id AS forum_id, COUNT(*) AS topic_counter FROM {$this->tables->topics} WHERE approved = 1 GROUP BY parent_id;");
                if (!is_array($topic_counters)) {
                    $topic_counters = array();
                }
                AsgarosForumCache::set('content', 'topic_counts_raw', $topic_counters, 300);
            }
			$topic_counters = apply_filters('asgarosforum_overwrite_topic_counter_cache', $topic_counters);

            // Assign topic-counter for each forum.
            if (!empty($topic_counters)) {
                foreach ($topic_counters as $counter) {
                    $this->topic_counter_cache[$counter->forum_id] = $counter->topic_counter;
                }
            }

            // Now get all subforums.
            $subforums = $this->content->get_all_subforums();

            // Re-assign topic-counter for each forum based on the topic-counters in its subforums.
            if (!empty($subforums)) {
                foreach ($subforums as $subforum) {
                    // Continue if the subforum has no topics.
                    if (!isset($this->topic_counter_cache[$subforum->id])) {
                        continue;
                    }

                    // Re-assign value when the parent-forum has no topics.
                    if (!isset($this->topic_counter_cache[$subforum->parent_forum])) {
                        $this->topic_counter_cache[$subforum->parent_forum] = $this->topic_counter_cache[$subforum->id];
                        continue;
                    }

                    // Otherwise add subforum-topics to the counter of the parent forum.
                    $this->topic_counter_cache[$subforum->parent_forum] = ($this->topic_counter_cache[$subforum->parent_forum] + $this->topic_counter_cache[$subforum->id]);
                }
            }
        }

        return $this->topic_counter_cache;
    }

    private $scoped_topic_counters = array();
    private $scoped_post_counters  = array();
    private $scoped_lastpost_ids   = array();

    // Scoped stats loader for views like render_subforums() that only need 1-N specific forums instead of scanning all forums.
    public function prime_forum_stats_for_ids(array $forum_ids) {
        if ($this->topic_counter_cache !== null || $this->post_counters_cache !== null || $this->lastpost_forum_cache !== null) {
            return;
        }
        if (has_filter('asgarosforum_overwrite_topic_counter_cache')
            || has_filter('asgarosforum_overwrite_post_counter_cache')
            || has_filter('asgarosforum_overwrite_lastpost_forum_cache')) {
            return;
        }

        $this->ensure_forums_loaded();
        $all_target = array();
        $queue      = array();
        foreach ($forum_ids as $fid) {
            $fid = (int) $fid;
            if ($fid > 0 && !isset($all_target[$fid])) {
                $all_target[$fid] = $fid;
                $queue[]          = $fid;
            }
        }
        // Include any nested subforums so rolled-up counts match get_topic_counts()/get_post_counters().
        while (!empty($queue)) {
            $cur = array_pop($queue);
            if (!empty($this->subforums_by_parent[$cur])) {
                foreach ($this->subforums_by_parent[$cur] as $child) {
                    $cid = (int) $child->id;
                    if (!isset($all_target[$cid])) {
                        $all_target[$cid] = $cid;
                        $queue[]          = $cid;
                    }
                }
            }
        }
        if (empty($all_target)) {
            return;
        }

        $ids_sql = implode(',', $all_target);
        $raw_topics = $this->db->get_results(
            "SELECT parent_id AS forum_id, COUNT(*) AS topic_counter
             FROM {$this->tables->topics}
             WHERE parent_id IN ({$ids_sql}) AND approved = 1
             GROUP BY parent_id;"
        );
        $raw_posts = $this->db->get_results(
            "SELECT t.parent_id AS forum_id, COUNT(*) AS post_counter, MAX(p.id) AS last_post_id
             FROM {$this->tables->posts} AS p
             INNER JOIN {$this->tables->topics} AS t ON p.parent_id = t.id
             WHERE p.forum_id IN ({$ids_sql}) AND t.approved = 1
             GROUP BY t.parent_id;"
        );

        foreach ($all_target as $fid) {
            $this->scoped_topic_counters[$fid] = 0;
            $this->scoped_post_counters[$fid]  = 0;
            $this->scoped_lastpost_ids[$fid]   = 0;
        }
        if (!empty($raw_topics)) {
            foreach ($raw_topics as $row) {
                $this->scoped_topic_counters[(int) $row->forum_id] = (int) $row->topic_counter;
            }
        }
        if (!empty($raw_posts)) {
            foreach ($raw_posts as $row) {
                $fid                               = (int) $row->forum_id;
                $this->scoped_post_counters[$fid]  = (int) $row->post_counter;
                $this->scoped_lastpost_ids[$fid]   = (int) $row->last_post_id;
            }
        }

        // Roll up nested subforums into their parent within the target set.
        foreach ($this->all_subforums_list as $subforum) {
            $sid = (int) $subforum->id;
            $pid = (int) $subforum->parent_forum;
            if (isset($all_target[$sid]) && isset($all_target[$pid])) {
                $this->scoped_topic_counters[$pid] += $this->scoped_topic_counters[$sid];
                $this->scoped_post_counters[$pid]  += $this->scoped_post_counters[$sid];
                if ($this->scoped_lastpost_ids[$sid] > $this->scoped_lastpost_ids[$pid]) {
                    $this->scoped_lastpost_ids[$pid] = $this->scoped_lastpost_ids[$sid];
                }
            }
        }
    }

    public function get_forum_topic_counter($forum_id) {
        $fid = (int) $forum_id;
        if ($this->topic_counter_cache === null && array_key_exists($fid, $this->scoped_topic_counters)) {
            return (int) $this->scoped_topic_counters[$fid];
        }

        $counters = $this->get_topic_counts();

        if (isset($counters[$forum_id])) {
            return (int) $counters[$forum_id];
        } else {
            return 0;
        }
    }

    private $all_forums_cache     = null;
    private $forums_by_key_cache  = array();
    private $subforums_by_parent  = array();
    private $forums_by_id_cache   = array();
    private $all_subforums_list   = array();

    public function clear_forums_cache() {
        $this->all_forums_cache    = null;
        $this->forums_by_key_cache = array();
        $this->subforums_by_parent = array();
        $this->forums_by_id_cache  = array();
        $this->all_subforums_list  = array();
    }

    private function ensure_forums_loaded() {
        if ($this->all_forums_cache !== null) {
            return;
        }

        $rows = AsgarosForumCache::get('content', 'all_forums', $forums_found);
        if (!$forums_found || !is_array($rows)) {
            $rows = $this->db->get_results("SELECT * FROM {$this->tables->forums} ORDER BY sort ASC;");
            $rows = is_array($rows) ? $rows : array();
            AsgarosForumCache::set('content', 'all_forums', $rows, 300);
        }
        $this->all_forums_cache    = $rows;
        $this->forums_by_key_cache = array();
        $this->subforums_by_parent = array();
        $this->forums_by_id_cache  = array();
        $this->all_subforums_list  = array();

        $sub_counts = array();
        $slug_map   = array();

        foreach ($this->all_forums_cache as $f) {
            $fid = (int) $f->id;
            $pf  = (int) $f->parent_forum;
            if ($pf !== 0) {
                $sub_counts[$pf]              = isset($sub_counts[$pf]) ? ($sub_counts[$pf] + 1) : 1;
                $this->subforums_by_parent[$pf][] = $f;
                $this->all_subforums_list[]   = $f;
            }
            if (!empty($f->slug)) {
                $slug_map[$fid] = $f->slug;
            }
            $this->forums_by_id_cache[$fid] = $f;
        }

        foreach ($this->all_forums_cache as $f) {
            $f->count_subforums = isset($sub_counts[(int) $f->id]) ? $sub_counts[(int) $f->id] : 0;
            $key                = ((int) $f->parent_id).':'.((int) $f->parent_forum);
            $this->forums_by_key_cache[$key][] = $f;
        }

        if (!empty($slug_map)) {
            $this->rewrite->prime_slug_cache('forum', $slug_map);
        }
    }

    public function get_all_subforums_cached() {
        $this->ensure_forums_loaded();
        return $this->all_subforums_list;
    }

    public function get_all_forums_cached() {
        $this->ensure_forums_loaded();
        return $this->all_forums_cache;
    }

    private $forum_post_stats_raw = null;
    private function get_forum_post_stats_raw() {
        if ($this->forum_post_stats_raw === null) {
            $res = AsgarosForumCache::remember('content', 'forum_post_stats_raw', 300, function () {
                $rows = $this->db->get_results(
                    "SELECT t.parent_id AS forum_id, COUNT(*) AS post_counter, MAX(p.id) AS last_post_id
                     FROM {$this->tables->posts} AS p
                     INNER JOIN {$this->tables->topics} AS t ON p.parent_id = t.id
                     WHERE t.approved = 1
                     GROUP BY t.parent_id;"
                );
                return is_array($rows) ? $rows : array();
            });
            $this->forum_post_stats_raw = is_array($res) ? $res : array();
        }
        return $this->forum_post_stats_raw;
    }

    public $post_counters_cache = null;
    public function get_post_counters() {
        // If the cache is not set yet, create it.
        if ($this->post_counters_cache === null) {
			// Initialize array.
			$this->post_counters_cache = array();

            // Reuse combined forum post statistics query instead of scanning posts x topics twice.
            $raw           = $this->get_forum_post_stats_raw();
            $post_counters = array();
            foreach ($raw as $row) {
                $item               = new stdClass();
                $item->forum_id     = $row->forum_id;
                $item->post_counter = $row->post_counter;
                $post_counters[]    = $item;
            }
			$post_counters = apply_filters('asgarosforum_overwrite_post_counter_cache', $post_counters);

            // Assign post-counter for each forum.
            if (!empty($post_counters)) {
                foreach ($post_counters as $counter) {
                    $this->post_counters_cache[$counter->forum_id] = $counter->post_counter;
                }
            }

            // Now get all subforums.
            $subforums = $this->content->get_all_subforums();

            // Re-assign post-counter for each forum based on the post-counters in its subforums.
            if (!empty($subforums)) {
                foreach ($subforums as $subforum) {
                    // Continue if the subforum has no posts.
                    if (!isset($this->post_counters_cache[$subforum->id])) {
                        continue;
                    }

                    // Re-assign value when the parent-forum has no posts.
                    if (!isset($this->post_counters_cache[$subforum->parent_forum])) {
                        $this->post_counters_cache[$subforum->parent_forum] = $this->post_counters_cache[$subforum->id];
                        continue;
                    }

                    // Otherwise add subforum-posts to the counter of the parent forum.
                    $this->post_counters_cache[$subforum->parent_forum] = ($this->post_counters_cache[$subforum->parent_forum] + $this->post_counters_cache[$subforum->id]);
                }
            }
        }

        return $this->post_counters_cache;
    }

    public function get_forum_post_counter($forum_id) {
        $fid = (int) $forum_id;
        if ($this->post_counters_cache === null && array_key_exists($fid, $this->scoped_post_counters)) {
            return (int) $this->scoped_post_counters[$fid];
        }

        $counters = $this->get_post_counters();

        if (isset($counters[$forum_id])) {
            return (int) $counters[$forum_id];
        } else {
            return 0;
        }
    }

    public function get_forums($id = false, $parent_forum = 0, $output_type = OBJECT) {
        if ($id) {
            if ($output_type === OBJECT) {
                $this->ensure_forums_loaded();
                $key = ((int) $id).':'.((int) $parent_forum);
                return isset($this->forums_by_key_cache[$key]) ? $this->forums_by_key_cache[$key] : array();
            }
            $query_count_subforums = "SELECT COUNT(*) FROM {$this->tables->forums} WHERE parent_forum = f.id";
            return $this->db->get_results($this->db->prepare("SELECT f.*, ({$query_count_subforums}) AS count_subforums FROM {$this->tables->forums} AS f WHERE f.parent_id = %d AND f.parent_forum = %d ORDER BY f.sort ASC;", $id, $parent_forum), $output_type);
        }
    }

	public function get_subforums($forum_id, $output_type = OBJECT) {
        if ($output_type === OBJECT) {
            $this->ensure_forums_loaded();
            $fid = (int) $forum_id;
            return isset($this->subforums_by_parent[$fid]) ? $this->subforums_by_parent[$fid] : array();
        }
        return $this->db->get_results($this->db->prepare("SELECT * FROM {$this->tables->forums} WHERE parent_forum = %d ORDER BY sort ASC;", $forum_id), $output_type);
    }

    public function getSpecificForums($ids) {
        $results = $this->db->get_results("SELECT id, parent_id AS category_id, name FROM {$this->tables->forums} WHERE id IN (".implode(',', $ids).') ORDER BY id ASC;');
        return $results;
    }

    public function getSpecificTopics($ids) {
        $results = $this->db->get_results("SELECT t.id, f.parent_id AS category_id, t.name FROM {$this->tables->topics} AS t LEFT JOIN {$this->tables->forums} AS f ON (f.id = t.parent_id) WHERE t.id IN (".implode(',', $ids).') ORDER BY t.id ASC;');
        return $results;
    }

    public function get_posts() {
        $start = $this->current_page * $this->options['posts_per_page'];
        $end   = $this->options['posts_per_page'];

        $order   = apply_filters('asgarosforum_filter_get_posts_order', 'p1.id ASC');
        $results = $this->db->get_results($this->db->prepare("SELECT p1.id, p1.text, p1.date, p1.date_edit, p1.author_id, p1.author_edit, p1.uploads FROM {$this->tables->posts} AS p1 WHERE p1.parent_id = %d ORDER BY {$order} LIMIT %d, %d;", $this->current_topic, $start, $end));

        // Batch-fetch author post counts in 1 grouped query instead of a per-row correlated subquery.
        if (!empty($results)) {
            $author_ids = array();
            foreach ($results as $row) {
                $aid              = (int) $row->author_id;
                $author_ids[$aid] = $aid;
            }
            $counts = array();
            if (!empty($author_ids)) {
                $count_rows = $this->db->get_results("SELECT author_id, COUNT(*) AS cnt FROM {$this->tables->posts} WHERE author_id IN (".implode(',', $author_ids).') GROUP BY author_id;');
                if (!empty($count_rows)) {
                    foreach ($count_rows as $cr) {
                        $counts[(int) $cr->author_id] = (int) $cr->cnt;
                    }
                }
            }
            foreach ($results as $row) {
                $aid               = (int) $row->author_id;
                $row->author_posts = isset($counts[$aid]) ? $counts[$aid] : 0;
            }
        }

        $results = apply_filters('asgarosforum_filter_get_posts', $results);
        return $results;
    }

    private $is_first_post_cache = array();
    public function prime_first_posts(array $topic_ids) {
        $missing = array();
        foreach ($topic_ids as $tid) {
            $tid = (int) $tid;
            if ($tid > 0 && empty($this->is_first_post_cache[$tid])) {
                $missing[$tid] = $tid;
            }
        }
        if (empty($missing)) {
            return;
        }
        $rows = $this->db->get_results("SELECT parent_id, MIN(id) AS first_id FROM {$this->tables->posts} WHERE parent_id IN (".implode(',', $missing).') GROUP BY parent_id;');
        if (!empty($rows)) {
            foreach ($rows as $row) {
                $this->is_first_post_cache[(int) $row->parent_id] = $row->first_id;
            }
        }
    }
    public function is_first_post($post_id, $topic_id = false) {
        // When we dont know the topic-id, we need to figure it out.
        if (!$topic_id) {
            // Check if there exists an current-topic-id.
            if ($this->current_topic) {
                $topic_id = $this->current_topic;
            }
        }

        if (empty($this->is_first_post_cache[$topic_id])) {
            $this->is_first_post_cache[$topic_id] = $this->db->get_var("SELECT id FROM {$this->tables->posts} WHERE parent_id = {$topic_id} ORDER BY id ASC LIMIT 1;");
        }

        if ($post_id == $this->is_first_post_cache[$topic_id]) {
            return true;
        } else {
            return false;
        }
    }

    public function cut_string($originalString, $length = 33, $at_next_space = false) {
        $string_length = 0;

        // Get string-length first.
        if (function_exists('mb_strlen')) {
            $string_length = mb_strlen($originalString, 'UTF-8');
        } else {
            $string_length = strlen($originalString);
        }

        // Only cut string if it is longer than defined.
        if ($string_length > $length) {
            // Try to find position of next space if necessary.
            if ($at_next_space) {
                $space_position = false;

                // Get position of space.
                if (function_exists('mb_strpos')) {
                    $space_position = mb_strpos($originalString, ' ', $length, 'UTF-8');
                } else {
                    $space_position = strpos($originalString, ' ', $length);
                }

                if ($space_position) {
                    $length = $space_position;
                } else {
                    return $originalString;
                }
            }

            // Return substring.
            if (function_exists('mb_substr')) {
                return mb_substr($originalString, 0, $length, 'UTF-8').' &#8230;';
            } else {
                return substr($originalString, 0, $length).' &#8230;';
            }
        }

        return $originalString;
    }

    private $plain_username_cache = array();

    public function prime_plain_usernames(array $user_ids) {
        $missing = array();
        foreach ($user_ids as $uid) {
            $uid = (int) $uid;
            if ($uid > 0 && !isset($this->plain_username_cache[$uid])) {
                $cached = wp_cache_get($uid, 'users');
                if ($cached && isset($cached->display_name)) {
                    $this->plain_username_cache[$uid] = $cached->display_name;
                } else {
                    $missing[$uid] = $uid;
                }
            }
        }

        if (empty($missing)) {
            return;
        }

        global $wpdb;
        $rows = $wpdb->get_results("SELECT ID, display_name FROM {$wpdb->users} WHERE ID IN (".implode(',', $missing).');');
        foreach ($missing as $uid) {
            $this->plain_username_cache[$uid] = false;
        }
        if (!empty($rows)) {
            foreach ($rows as $r) {
                $this->plain_username_cache[(int) $r->ID] = $r->display_name;
            }
        }
    }

    // Batch-prime WP users + usermeta in 2 queries so WP_User::__construct() never triggers N+1 meta lookups.
    public function prime_users_light(array $user_ids) {
        $ids = array();
        foreach ($user_ids as $uid) {
            $uid = (int) $uid;
            if ($uid > 0) {
                $ids[$uid] = $uid;
            }
        }
        if (empty($ids)) {
            return;
        }
        $id_list = array_values($ids);
        cache_users($id_list);
        $slug_map = array();
        foreach ($id_list as $uid) {
            $cached = wp_cache_get($uid, 'users');
            if ($cached) {
                if (isset($cached->display_name)) {
                    $this->plain_username_cache[$uid] = $cached->display_name;
                }
                if (!empty($cached->user_nicename)) {
                    $slug_map[$uid] = $cached->user_nicename;
                }
            }
        }
        if (!empty($slug_map)) {
            $this->rewrite->prime_slug_cache('profile', $slug_map);
        }
    }

    // TODO: Clean up the complete username logic ...
    public function get_plain_username($user_id) {
        $uid = (int) $user_id;
        if ($uid) {
            if (array_key_exists($uid, $this->plain_username_cache)) {
                return ($this->plain_username_cache[$uid] !== false) ? $this->plain_username_cache[$uid] : __('Deleted user', 'asgaros-forum');
            }

            $user = get_userdata($uid);

            if ($user) {
                $this->plain_username_cache[$uid] = $user->display_name;
                return $user->display_name;
            } else {
                $this->plain_username_cache[$uid] = false;
                return __('Deleted user', 'asgaros-forum');
            }
        } else {
            return __('Guest', 'asgaros-forum');
        }
    }

    private $light_user_cache  = array();
    private $avatar_html_cache = array();

    private function can_use_light_avatars() {
        return !has_filter('pre_get_avatar_data')
            && !has_filter('get_avatar_data')
            && !has_filter('pre_get_avatar')
            && !has_filter('get_avatar')
            && !has_filter('get_avatar_url');
    }

    public function render_user_avatar($user_id, $size = 40) {
        $uid = (int) $user_id;
        $key = $uid.':'.((int) $size);
        if (isset($this->avatar_html_cache[$key])) {
            return $this->avatar_html_cache[$key];
        }

        $target = $user_id;
        if ($uid > 0 && isset($this->light_user_cache[$uid]) && is_object($this->light_user_cache[$uid]) && !empty($this->light_user_cache[$uid]->user_email) && $this->can_use_light_avatars()) {
            $target = $this->light_user_cache[$uid]->user_email;
        }

        $html = get_avatar($target, $size, '', '', array('force_display' => true));
        $this->avatar_html_cache[$key] = $html;
        return $html;
    }

    // Lightweight batch loader for username/avatar links: fetches only (ID, display_name, user_nicename, user_email)
    // and optional role meta, avoiding loading all wp_usermeta rows on list/overview views.
    public function prime_username_users(array $user_ids) {
        if (has_filter('asgarosforum_filter_username')
            || has_filter('asgarosforum_filter_profile_link')
            || ($this->options['enable_avatars'] && !$this->can_use_light_avatars())) {
            $this->prime_users_light($user_ids);
            return;
        }

        $missing = array();
        $all_ids = array();
        foreach ($user_ids as $uid) {
            $uid = (int) $uid;
            if ($uid <= 0) {
                continue;
            }
            $all_ids[$uid] = $uid;
            if (!array_key_exists($uid, $this->light_user_cache)) {
                $cached = wp_cache_get($uid, 'users');
                if ($cached && isset($cached->display_name)) {
                    $this->light_user_cache[$uid]    = $cached;
                    $this->plain_username_cache[$uid] = $cached->display_name;
                    if (!empty($cached->user_nicename)) {
                        $this->rewrite->prime_slug_cache('profile', array($uid => $cached->user_nicename));
                    }
                } else {
                    $missing[$uid] = $uid;
                }
            }
        }

        if (!empty($missing)) {
            global $wpdb;
            $sorted_missing = array_values($missing);
            sort($sorted_missing, SORT_NUMERIC);
            $u_cache_key = 'lusers_'.md5(implode(',', $sorted_missing));
            $rows        = AsgarosForumCache::get('users', $u_cache_key, $u_found);
            if (!$u_found || !is_array($rows)) {
                $rows = $wpdb->get_results("SELECT ID, display_name, user_nicename, user_email FROM {$wpdb->users} WHERE ID IN (".implode(',', $sorted_missing).');');
                AsgarosForumCache::set('users', $u_cache_key, is_array($rows) ? $rows : array(), 300);
            }
            foreach ($sorted_missing as $uid) {
                $this->light_user_cache[$uid]     = false;
                $this->plain_username_cache[$uid] = false;
            }
            $slug_map = array();
            if (!empty($rows)) {
                foreach ($rows as $r) {
                    $uid                              = (int) $r->ID;
                    $this->light_user_cache[$uid]     = $r;
                    $this->plain_username_cache[$uid] = $r->display_name;
                    if (!empty($r->user_nicename)) {
                        $slug_map[$uid] = $r->user_nicename;
                    }
                }
            }
            if (!empty($slug_map)) {
                $this->rewrite->prime_slug_cache('profile', $slug_map);
            }
        }

        if (!empty($all_ids) && $this->options['highlight_admin']) {
            $this->permissions->preload_roles(array_values($all_ids));
        }
    }

    /**
     * Returns and caches a username.
     */
    public $cacheGetUsername = array();
    public function getUsername($user_id) {
        if ($user_id) {
            if (empty($this->cacheGetUsername[$user_id])) {
                $uid = (int) $user_id;
                if (array_key_exists($uid, $this->light_user_cache)
                    && !has_filter('asgarosforum_filter_username')
                    && !has_filter('asgarosforum_filter_profile_link')) {
                    $user = $this->light_user_cache[$uid];
                } else {
                    $user = get_userdata($user_id);
                }

                if ($user) {
                    $this->cacheGetUsername[$user_id] = $this->renderUsername($user);
                } else {
                    $this->cacheGetUsername[$user_id] = __('Deleted user', 'asgaros-forum');
                }
            }

            return $this->cacheGetUsername[$user_id];
        } else {
            return __('Guest', 'asgaros-forum');
        }
    }

    /**
     * Renders a username.
     */
    public function renderUsername($user, $custom_name = false) {
        // Add filter to change username
        $user_name = has_filter('asgarosforum_filter_username')
            ? apply_filters('asgarosforum_filter_username', $user->display_name, $user)
            : $user->display_name;

        if ($custom_name) {
            $user_name = $custom_name;
        }

        // Generate profile link without forcing autoload of AsgarosForumProfile when no custom filter is attached.
        if (!has_filter('asgarosforum_filter_profile_link')) {
            $profile_link = false;
            if ($this->options['enable_profiles'] && !(!is_user_logged_in() && $this->options['hide_profiles_from_guests'])) {
                $profile_link = $this->get_link('profile', $user->ID, false, '', false);
            }
        } else {
            $profile_link = $this->profile->getProfileLink($user);
        }

		if ($profile_link === false) {
			$profile_link = '#';
		}

		// Highlight the usernames of administrators/moderators.
		$username_highlight = 'highlight-default';

		if ($this->options['highlight_admin']) {
            if ($this->permissions->isAdministrator($user->ID)) {
                $username_highlight = 'highlight-admin';
            } else if ($this->permissions->isModerator($user->ID)) {
                $username_highlight = 'highlight-moderator';
            }
        }

		// Generate output.
        $renderedUserName = '<a class="profile-link '.$username_highlight.'" href="'.$profile_link.'">'.$user_name.'</a>';

        return $renderedUserName;
    }

    private $lastpost_forum_cache = null;
    private $lastpost_forum_rows_primed = false;
    public function lastpost_forum_cache() {
        if ($this->lastpost_forum_cache === null) {
			// Initialize array.
			$this->lastpost_forum_cache = array();

            // Reuse combined forum post statistics query instead of scanning posts x topics twice.
            $lastpost_elements = $this->get_forum_post_stats_raw();

            // Assign lastpost-ids for each forum.
            if (!empty($lastpost_elements)) {
                foreach ($lastpost_elements as $element) {
                    $this->lastpost_forum_cache[$element->forum_id] = $element->last_post_id;
                }
            }

			$this->lastpost_forum_cache = apply_filters('asgarosforum_overwrite_lastpost_forum_cache', $this->lastpost_forum_cache);

            // Now get all subforums.
            $subforums = $this->content->get_all_subforums();

            // Re-assign lastpost-ids for each forum based on the lastposts in its subforums.
            if (!empty($subforums)) {
                foreach ($subforums as $subforum) {
                    // Continue if the subforum has no posts.
                    if (!isset($this->lastpost_forum_cache[$subforum->id])) {
                        continue;
                    }

                    // Re-assign value when the parent-forum has no posts.
                    if (!isset($this->lastpost_forum_cache[$subforum->parent_forum])) {
                        $this->lastpost_forum_cache[$subforum->parent_forum] = $this->lastpost_forum_cache[$subforum->id];
                    }

                    // Otherwise re-assign value when a subforum has a more recent post.
                    if ($this->lastpost_forum_cache[$subforum->id] > $this->lastpost_forum_cache[$subforum->parent_forum]) {
                        $this->lastpost_forum_cache[$subforum->parent_forum] = $this->lastpost_forum_cache[$subforum->id];
                    }
                }
            }
        }
    }

    private $get_lastpost_in_forum_cache = array();

    public function prime_forum_lastposts(array $forum_ids) {
        if (empty($forum_ids)) {
            return;
        }

        // Use scoped lastpost IDs when already primed for all requested forums, avoiding full-table scan.
        $use_scoped = ($this->lastpost_forum_cache === null);
        if ($use_scoped) {
            foreach ($forum_ids as $fid) {
                if (!array_key_exists((int) $fid, $this->scoped_lastpost_ids)) {
                    $use_scoped = false;
                    break;
                }
            }
        }

        if (!$use_scoped) {
            $this->lastpost_forum_cache();
        }
        $lastpost_source = $use_scoped ? $this->scoped_lastpost_ids : $this->lastpost_forum_cache;

        $post_ids    = array();
        $target_fids = array();
        foreach ($forum_ids as $fid) {
            $fid = (int) $fid;
            if (!isset($this->get_lastpost_in_forum_cache[$fid])) {
                $target_fids[] = $fid;
                if (isset($lastpost_source[$fid]) && (int) $lastpost_source[$fid] > 0) {
                    $pid            = (int) $lastpost_source[$fid];
                    $post_ids[$pid] = $pid;
                }
            }
        }

        if (empty($target_fids)) {
            return;
        }

        $rows_by_pid = array();
        if (!empty($post_ids)) {
            $sorted_pids = array_values($post_ids);
            sort($sorted_pids, SORT_NUMERIC);
            $rows_cache_key = 'lastpost_rows_'.md5(implode(',', $sorted_pids));
            $rows           = AsgarosForumCache::get('content', $rows_cache_key, $rows_found);
            if (!$rows_found || !is_array($rows)) {
                $rows = $this->db->get_results(
                    "SELECT p.id, p.date, p.parent_id, p.author_id, t.name, t.slug
                     FROM {$this->tables->posts} AS p
                     INNER JOIN {$this->tables->topics} AS t ON t.id = p.parent_id
                     WHERE p.id IN (".implode(',', $sorted_pids).');'
                );
                AsgarosForumCache::set('content', $rows_cache_key, is_array($rows) ? $rows : array(), 300);
            }

            $topic_slugs = array();
            $author_ids  = array();
            $pos_pairs   = array();
            if (!empty($rows)) {
                foreach ($rows as $r) {
                    $rows_by_pid[(int) $r->id] = $r;
                    if (!empty($r->slug)) {
                        $topic_slugs[(int) $r->parent_id] = $r->slug;
                    }
                    if (!empty($r->author_id)) {
                        $author_ids[(int) $r->author_id] = (int) $r->author_id;
                    }
                    $pos_pairs[(int) $r->id] = (int) $r->parent_id;
                }
            }

            if (!empty($topic_slugs)) {
                $this->rewrite->prime_slug_cache('topic', $topic_slugs);
            }
            if (!empty($author_ids)) {
                $this->prime_username_users(array_values($author_ids));
            }
            if (!empty($pos_pairs)) {
                $this->rewrite->prime_lastpost_pages($pos_pairs);
            }
        }

        foreach ($target_fids as $fid) {
            $pid = isset($lastpost_source[$fid]) ? (int) $lastpost_source[$fid] : 0;
            $this->get_lastpost_in_forum_cache[$fid] = ($pid > 0 && isset($rows_by_pid[$pid])) ? $rows_by_pid[$pid] : false;
        }
    }

    public function get_lastpost_in_forum($forum_id) {
        $fid = (int) $forum_id;
        if (!isset($this->get_lastpost_in_forum_cache[$fid])) {
            $this->lastpost_forum_cache();

            if (!$this->lastpost_forum_rows_primed && $this->current_view === 'overview') {
                $this->lastpost_forum_rows_primed = true;
                $this->prime_forum_lastposts(array_keys($this->lastpost_forum_cache));
            }

            if (!isset($this->get_lastpost_in_forum_cache[$fid])) {
                $this->prime_forum_lastposts(array($fid));
            }
        }

        return $this->get_lastpost_in_forum_cache[$fid];
    }

    public function render_lastpost_in_forum($forum_id, $compact = false) {
        $lastpost = $this->get_lastpost_in_forum($forum_id);

        if ($lastpost === false) {
            echo '<small class="no-topics">'.esc_html__('No topics yet!', 'asgaros-forum').'</small>';
        } else {
            $post_link = $this->rewrite->get_post_link($lastpost->id, $lastpost->parent_id);

            if ($compact === true) {
                echo esc_html__('Last post:', 'asgaros-forum');
                echo '&nbsp;';
                echo '<a href="'.esc_url($post_link).'">'.esc_html($this->cut_string(stripslashes($lastpost->name), 34)).'</a>';
                echo '&nbsp;&middot;&nbsp;';
                echo '<a href="'.esc_url($post_link).'">'.esc_html($this->get_activity_timestamp($lastpost->date)).'</a>';
                echo '&nbsp;&middot;&nbsp;';
                echo $this->getUsername($lastpost->author_id);
            } else {
                // Avatar
                if ($this->options['enable_avatars']) {
                    echo '<div class="forum-poster-avatar">'.$this->render_user_avatar($lastpost->author_id, 40).'</div>';
                }

                // Summary
                echo '<div class="forum-poster-summary">';
                echo '<a href="'.esc_url($post_link).'">'.esc_html($this->cut_string(stripslashes($lastpost->name), 25)).'</a><br>';
                echo '<small>';
                echo '<a href="'.esc_url($post_link).'">'.esc_html($this->get_activity_timestamp($lastpost->date)).'</a>';
                echo '<span>&nbsp;&middot;&nbsp;</span>';
                echo $this->getUsername($lastpost->author_id);
                echo '</small>';
                echo '</div>';
            }
        }
    }

    public function prime_topic_list_caches(array $topics) {
        if (empty($topics)) {
            return;
        }

        $topic_ids       = array();
        $topic_slugs     = array();
        $author_ids      = array();
        $known_last_pids = array();
        $missing_tids    = array();
        $answers_by_tid  = array();
        $posts_per_page  = max(1, (int) $this->options['posts_per_page']);

        foreach ($topics as $t) {
            $tid         = (int) $t->id;
            $topic_ids[] = $tid;
            $this->prime_topic_state($tid, isset($t->sticky) ? $t->sticky : 0, isset($t->closed) ? $t->closed : 0);
            if (!empty($t->slug)) {
                $topic_slugs[$tid] = $t->slug;
            }
            if (!empty($t->author_id)) {
                $author_ids[(int) $t->author_id] = (int) $t->author_id;
            }
            if (isset($t->answers)) {
                $answers_by_tid[$tid] = (int) $t->answers;
            }
            if (empty($this->cache['get_lastpost_in_topic'][$tid])) {
                if (!empty($t->last_post_id)) {
                    $known_last_pids[(int) $t->last_post_id] = $tid;
                } else {
                    $missing_tids[$tid] = $tid;
                }
            }
        }

        if (!empty($topic_slugs)) {
            $this->rewrite->prime_slug_cache('topic', $topic_slugs);
        } else {
            $this->rewrite->prime_slugs_from_db('topic', $topic_ids);
        }

        // Batch-fetch lastpost rows for all topics on this page in 1 query.
        if (!empty($known_last_pids)) {
            $rows = $this->db->get_results(
                "SELECT id, date, author_id, parent_id FROM {$this->tables->posts} WHERE id IN (".implode(',', array_keys($known_last_pids)).');'
            );
            if (!empty($rows)) {
                foreach ($rows as $row) {
                    $tid = (int) $row->parent_id;
                    $this->cache['get_lastpost_in_topic'][$tid] = $row;
                    if (!empty($row->author_id)) {
                        $author_ids[(int) $row->author_id] = (int) $row->author_id;
                    }
                    if (isset($answers_by_tid[$tid])) {
                        $this->rewrite->set_post_page_cache($row->id, ceil(($answers_by_tid[$tid] + 1) / $posts_per_page));
                    }
                }
            }
        }

        if (!empty($missing_tids)) {
            $rows = $this->db->get_results(
                "SELECT p.id, p.date, p.author_id, p.parent_id
                 FROM {$this->tables->posts} AS p
                 INNER JOIN (
                     SELECT parent_id, MAX(id) AS max_id
                     FROM {$this->tables->posts}
                     WHERE parent_id IN (".implode(',', $missing_tids).")
                     GROUP BY parent_id
                 ) AS m ON p.id = m.max_id;"
            );
            if (!empty($rows)) {
                foreach ($rows as $row) {
                    $tid = (int) $row->parent_id;
                    $this->cache['get_lastpost_in_topic'][$tid] = $row;
                    if (!empty($row->author_id)) {
                        $author_ids[(int) $row->author_id] = (int) $row->author_id;
                    }
                    if (isset($answers_by_tid[$tid])) {
                        $this->rewrite->set_post_page_cache($row->id, ceil(($answers_by_tid[$tid] + 1) / $posts_per_page));
                    }
                }
            }
        }

        $this->polls->prime_has_poll($topic_ids);

        if (!empty($author_ids)) {
            $this->prime_username_users(array_values($author_ids));
        }
    }

    public function get_lastpost_in_topic($topic_id) {
        if (empty($this->cache['get_lastpost_in_topic'][$topic_id])) {
            $this->cache['get_lastpost_in_topic'][$topic_id] = $this->db->get_row($this->db->prepare("SELECT id, date, author_id, parent_id FROM {$this->tables->posts} WHERE parent_id = %d ORDER BY id DESC LIMIT 1;", $topic_id));
        }

        return $this->cache['get_lastpost_in_topic'][$topic_id];
    }

    public function render_lastpost_in_topic($topic_id, $compact = false) {
        $lastpost = $this->get_lastpost_in_topic($topic_id);

        // Ensure that a lastpost exists. This is a required check in case a topic is empty due to problems during post-creation.
        if (!empty($lastpost)) {
            $post_link = $this->rewrite->get_post_link($lastpost->id, $lastpost->parent_id);

            if ($compact === true) {
                echo esc_html__('Last post:', 'asgaros-forum');
                echo '&nbsp;';
                echo '<a href="'.esc_url($post_link).'">'.esc_html($this->get_activity_timestamp($lastpost->date)).'</a>';
                echo '&nbsp;&middot;&nbsp;';
                echo $this->getUsername($lastpost->author_id);
            } else {
                // Avatar
                if ($this->options['enable_avatars']) {
                    echo '<div class="topic-poster-avatar">'.$this->render_user_avatar($lastpost->author_id, 40).'</div>';
                }

                // Summary
                echo '<div class="forum-poster-summary">';
                echo '<a href="'.esc_url($post_link).'">'.esc_html($this->get_activity_timestamp($lastpost->date)).'</a><br>';
                echo '<small>';
                echo $this->getUsername($lastpost->author_id);
                echo '</small>';
                echo '</div>';
            }
        }
    }

    public function get_topic_starter($topic_id) {
        $tid = (int) $topic_id;
        if (!isset($this->topic_starter_cache[$tid])) {
            $this->topic_starter_cache[$tid] = $this->db->get_var($this->db->prepare("SELECT author_id FROM {$this->tables->topics} WHERE id = %d;", $tid));
        }
        return $this->topic_starter_cache[$tid];
    }

    public function format_date($date, $full = true) {
        if ($full) {
            return date_i18n($this->date_format.', '.$this->time_format, strtotime($date));
        } else {
            return date_i18n($this->date_format, strtotime($date));
        }
    }

    public function current_time() {
        return current_time('Y-m-d H:i:s');
    }

    // Returns the timestamp of an activity based on the settings (relative or actual timestamp).
    public function get_activity_timestamp($timestamp, $force = false) {
        $timestamp_mode = ($force === false) ? $this->options['activity_timestamp_format'] : $force;

        switch ($timestamp_mode) {
            case 'relative':
                return sprintf(__('%s ago', 'asgaros-forum'), human_time_diff(strtotime($timestamp), current_time('timestamp')));
            case 'actual':
                return $this->format_date($timestamp, true);
        }
    }

    public function get_post_author($post_id) {
        return $this->db->get_var($this->db->prepare("SELECT author_id FROM {$this->tables->posts} WHERE id = %d;", $post_id));
    }

    public function get_post_date($post_id) {
        return $this->db->get_var($this->db->prepare("SELECT `date` FROM {$this->tables->posts} WHERE id = %d;", $post_id));
    }

    // Returns the topics created by a user.
    public function countTopicsByUser($user_id) {
        return $this->db->get_var("SELECT COUNT(*) FROM {$this->tables->topics} WHERE author_id = {$user_id};");
    }

    private $user_post_count_cache = array();
    public function clear_user_post_count_cache($user_id = 0) {
        if ($user_id) {
            unset($this->user_post_count_cache[(int) $user_id]);
        } else {
            $this->user_post_count_cache = array();
        }
    }

    public function countPostsByUser($userID) {
        $uid = (int) $userID;
        if (!isset($this->user_post_count_cache[$uid])) {
            $this->user_post_count_cache[$uid] = $this->db->get_var($this->db->prepare("SELECT COUNT(*) FROM {$this->tables->posts} WHERE author_id = %d;", $uid));
        }
        return $this->user_post_count_cache[$uid];
    }

    public function render_sticky_panel() {
        // Cancel if the current user is not at least a moderator.
        if (!$this->permissions->isModerator('current')) {
            return;
        }

        echo '<div id="sticky-panel">';
            echo '<div class="title-element title-element-dark">';
                echo '<span class="title-element-icon fas fa-thumbtack"></span>';
                echo esc_html__('Select Sticky Mode:', 'asgaros-forum');
            echo '</div>';
            echo '<div class="content-container">';
                echo '<form method="post" action="'.esc_url($this->get_link('topic', absint($this->current_topic), array('_wpnonce' => wp_create_nonce('asgaros_forum_sticky_topic')))).'">';
                    echo '<div class="action-panel">';
                        echo '<label class="action-panel-option">';
                            echo '<input type="radio" name="sticky_topic" value="1">';
                            echo '<span class="action-panel-title">';
                                echo '<span class="action-panel-icon fas fa-thumbtack"></span>';
                                echo esc_html__('Sticky', 'asgaros-forum');
                            echo '</span>';
                            echo '<span class="action-panel-description">';
                                esc_html_e('The topic will be pinned to the current forum.', 'asgaros-forum');
                            echo '</span>';
                        echo '</label>';
                        echo '<label class="action-panel-option">';
                            echo '<input type="radio" name="sticky_topic" value="2">';
                            echo '<span class="action-panel-title">';
                                echo '<span class="action-panel-icon fas fa-globe-europe"></span>';
                                echo esc_html__('Global Sticky', 'asgaros-forum');
                            echo '</span>';
                            echo '<span class="action-panel-description">';
                                esc_html_e('The topic will be pinned to all forums.', 'asgaros-forum');
                            echo '</span>';
                        echo '</label>';
                    echo '</div>';
                echo '</form>';
            echo '</div>';
        echo '</div>';
    }

    // Generate forum menu.
    public function showForumMenu() {
        $menu = '';

        if ($this->forumIsOpen()) {
            if ((is_user_logged_in() && !$this->permissions->isBanned('current')) || (!is_user_logged_in() && $this->options['allow_guest_postings'])) {
                // New topic button opens the inline editor on the forum page on demand.
                $newtopic_params = array('newtopic' => 1);
                if ($this->current_page > 0) {
                    $newtopic_params['part'] = $this->current_page + 1;
                }
                $menu     .= '<div class="forum-menu">';
                $menu     .= '<a class="button button-normal forum-editor-button" href="'.$this->get_link('forum', $this->current_forum, $newtopic_params, '#forum-editor-form').'">';
                    $menu .= '<span class="menu-icon fas fa-plus-square"></span>';
                    $menu .= __('New Topic', 'asgaros-forum');
                $menu     .= '</a>';
                $menu     .= '</div>';
            }
        }

        $menu = apply_filters('asgarosforum_filter_forum_menu', $menu);

        return $menu;
    }

    // Generate topic menu.
    public function show_topic_menu($show_all_buttons = true) {
        $menu = '';

        $current_user_id = get_current_user_id();

		if ($this->permissions->can_delete_topic($current_user_id, $this->current_topic) && $show_all_buttons) {
            // Delete button.
            $delete_topic_link = $this->get_link('topic', $this->current_topic, array(
				'delete_topic' => 1,
				'_wpnonce'     => wp_create_nonce('asgaros_forum_delete_topic'),
			));

            $menu     .= '<a class="button button-red" href="'.$delete_topic_link.'" onclick="return confirm(\''.__('Are you sure you want to remove this?', 'asgaros-forum').'\');">';
                $menu .= '<span class="menu-icon fas fa-trash-alt"></span>';
                $menu .= __('Delete', 'asgaros-forum');
            $menu     .= '</a>';
        }

        // Show reply and certain moderation-buttons only for approved topics.
        if ($this->approval->is_topic_approved($this->current_topic)) {
            if ($show_all_buttons) {
                if ($this->permissions->isModerator('current')) {
                    // Move button.
                    $menu     .= '<a class="button button-neutral" href="'.$this->get_link('movetopic', $this->current_topic).'">';
                        $menu .= '<span class="menu-icon fas fa-random"></span>';
                        $menu .= __('Move', 'asgaros-forum');
                    $menu     .= '</a>';

					if ($this->permissions->can_pin_topic($current_user_id, $this->current_topic)) {
						if ($this->is_topic_sticky($this->current_topic)) {
							// Undo sticky button.
							$menu     .= '<a class="button button-neutral topic-button-unsticky" href="'.$this->get_link('topic', $this->current_topic, array(
								'unsticky_topic' => 1,
								'_wpnonce'       => wp_create_nonce('asgaros_forum_unsticky_topic'),
							)).'">';
								$menu .= '<span class="menu-icon fas fa-thumbtack"></span>';
								$menu .= __('Unsticky', 'asgaros-forum');
							$menu     .= '</a>';
						} else {
							// Sticky button.
							$menu     .= '<a class="button button-neutral topic-button-sticky" href="'.$this->get_link('topic', $this->current_topic, array(
								'sticky_topic' => 1,
								'_wpnonce'     => wp_create_nonce('asgaros_forum_sticky_topic'),
							)).'">';
								$menu .= '<span class="menu-icon fas fa-thumbtack"></span>';
								$menu .= __('Sticky', 'asgaros-forum');
							$menu     .= '</a>';
						}
					}
                }

                if ($this->is_topic_closed($this->current_topic)) {
                    // Open button.
                    if ($this->permissions->can_open_topic($current_user_id, $this->current_topic)) {
                        $menu     .= '<a class="button button-neutral" href="'.$this->get_link('topic', $this->current_topic, array(
							'open_topic' => 1,
							'_wpnonce'   => wp_create_nonce('asgaros_forum_open_topic'),
						)).'">';
                            $menu .= '<span class="menu-icon fas fa-unlock"></span>';
                            $menu .= __('Open', 'asgaros-forum');
                        $menu     .= '</a>';
                    }
                } else if ($this->permissions->can_close_topic($current_user_id, $this->current_topic)) {
                    // Close button.
                    $menu     .= '<a class="button button-neutral" href="'.$this->get_link('topic', $this->current_topic, array(
                        'close_topic' => 1,
                        '_wpnonce'    => wp_create_nonce('asgaros_forum_close_topic'),
                    )).'">';
                        $menu .= '<span class="menu-icon fas fa-lock"></span>';
                        $menu .= __('Close', 'asgaros-forum');
                    $menu     .= '</a>';
                }
            }

			if ($this->permissions->can_create_post($current_user_id)) {
                // Reply button opens the inline editor directly below the topic posts on demand.
                $reply_params = array('reply' => 1);
                if ($this->current_page > 0) {
                    $reply_params['part'] = $this->current_page + 1;
                }
                $menu     .= '<a class="button button-normal forum-editor-button" href="'.$this->get_link('topic', $this->current_topic, $reply_params, '#forum-editor-form').'">';
                    $menu .= '<span class="menu-icon fas fa-comment-dots"></span>';
                    $menu .= __('Reply', 'asgaros-forum');
                $menu     .= '</a>';
            }
        } else if ($this->permissions->isModerator('current') && $show_all_buttons) {
            // Approve button.
            if (!$this->approval->is_topic_approved($this->current_topic)) {
                $menu     .= '<a class="button button-green" href="'.$this->get_link('topic', $this->current_topic, array(
                    'approve_topic' => 1,
                    '_wpnonce'      => wp_create_nonce('asgaros_forum_approve_topic'),
                )).'">';
                    $menu .= '<span class="menu-icon fas fa-check"></span>';
                    $menu .= __('Approve', 'asgaros-forum');
                $menu     .= '</a>';
            }
        }

        $menu = (!empty($menu)) ? '<div class="forum-menu">'.$menu.'</div>' : $menu;
        $menu = apply_filters('asgarosforum_filter_topic_menu', $menu);

        return $menu;
    }

    private $delete_post_nonce_cache = null;
    // Generate post menu.
    public function show_post_menu($post_id, $author_id, $counter, $post_date) {
        $menu = '';

        // Only show post-menu when the topic is approved.
        if ($this->approval->is_topic_approved($this->current_topic)) {
            if (is_user_logged_in()) {
                $current_user_id = get_current_user_id();

                if ($this->permissions->can_delete_post($current_user_id, $post_id, $author_id, $post_date) && ($counter > 1 || $this->current_page >= 1)) {
                    if ($this->delete_post_nonce_cache === null) {
                        $this->delete_post_nonce_cache = wp_create_nonce('asgaros_forum_delete_post');
                    }
                    // Delete button.
                    $delete_post_link = $this->get_link('topic', $this->current_topic, array(
						'post'        => $post_id,
						'remove_post' => 1,
						'_wpnonce'    => $this->delete_post_nonce_cache,
					));

                    $menu     .= '<a class="delete-forum-post" onclick="return confirm(\''.__('Are you sure you want to remove this?', 'asgaros-forum').'\');" href="'.$delete_post_link.'">';
                        $menu .= '<span class="menu-icon fas fa-trash-alt"></span>';
                        $menu .= __('Delete', 'asgaros-forum');
                    $menu     .= '</a>';
                }

                if ($this->permissions->can_edit_post($current_user_id, $post_id, $author_id, $post_date)) {
                    // Edit button.
                    $menu     .= '<a href="'.$this->get_link('editpost', $post_id, array('part' => ($this->current_page + 1))).'">';
                        $menu .= '<span class="menu-icon fas fa-pencil-alt"></span>';
                        $menu .= __('Edit', 'asgaros-forum');
                    $menu     .= '</a>';
                }
            }

            if ($this->permissions->isModerator('current') || (!$this->is_topic_closed($this->current_topic) && ((is_user_logged_in() && !$this->permissions->isBanned('current')) || (!is_user_logged_in() && $this->options['allow_guest_postings'])))) {
                // Quote button opens the inline editor on this topic pre-filled with the quoted post.
                $quote_params = array('reply' => 1, 'quote' => $post_id);
                if ($this->current_page > 0) {
                    $quote_params['part'] = $this->current_page + 1;
                }
                $menu     .= '<a class="forum-editor-quote-button" data-value-id="'.$post_id.'" href="'.$this->get_link('topic', $this->current_topic, $quote_params, '#forum-editor-form').'">';
                    $menu .= '<span class="menu-icon fas fa-quote-left"></span>';
                    $menu .= __('Quote', 'asgaros-forum');
                $menu     .= '</a>';
            }
        }

        // Show report button.
        $menu .= $this->reports->render_report_button($post_id, $this->current_topic);

        $menu = (!empty($menu)) ? '<div class="forum-post-menu">'.$menu.'</div>' : $menu;
        $menu = apply_filters('asgarosforum_filter_post_menu', $menu);

        return $menu;
    }

    public function showHeader() {
        echo '<div id="forum-header">';
            echo '<div id="forum-navigation-mobile">';
                echo '<a>';
                    echo '<span class="fas fa-bars"></span>';
                    echo esc_html__('Menu', 'asgaros-forum');
                echo '</a>';
            echo '</div>';

            echo '<span class="screen-reader-text">'.esc_html__('Forum Navigation', 'asgaros-forum').'</span>';

            echo '<div id="forum-navigation">';
                /**
                 * $menu_entries = array(
                 *     array(
                 *         'menu_class'         => 'HTML Class'
                 *         'menu_link_text'     => 'Link Text',
                 *         'menu_url'           => '/url',
                 *         'menu_login_status'  => '0', (0 = all, 1 = only logged in, 2 = only logged out)
                 *         'menu_new_tab'       => true (true = open in new tab, false = open in same tab)
                 *     )
                 * );
                 */

                $menu_entries         = array();
                $menu_entries['home'] = $this->homeLink();

                // Build standard header menu links directly without eagerly autoloading view-specific subsystems.
                $profile_entry = null;
                if ($this->options['enable_profiles'] && is_user_logged_in()) {
                    $current_user_obj = wp_get_current_user();
                    if (has_filter('asgarosforum_filter_profile_link')) {
                        $profile_url = $this->profile->getProfileLink($current_user_obj);
                    } else {
                        $profile_url = $this->get_link('profile', $current_user_obj->ID, false, '', false);
                    }
                    $profile_entry = array(
                        'menu_class'        => 'profile-link',
                        'menu_link_text'    => esc_html__('Profile', 'asgaros-forum'),
                        'menu_url'          => $profile_url,
                        'menu_login_status' => 1,
                        'menu_new_tab'      => false,
                    );
                }
                $menu_entries['profile'] = $profile_entry;

                $members_entry = null;
                if ($this->options['enable_memberslist']) {
                    $members_link  = apply_filters('asgarosforum_filter_members_link', $this->get_link('members'));
                    $members_entry = array(
                        'menu_class'        => 'members-link',
                        'menu_link_text'    => esc_html__('Members', 'asgaros-forum'),
                        'menu_url'          => $members_link,
                        'menu_login_status' => $this->options['memberslist_loggedin_only'] ? 1 : 0,
                        'menu_new_tab'      => false,
                    );
                }
                $menu_entries['memberslist'] = $members_entry;

                $subscription_entry = null;
                if ($this->options['allow_subscriptions']) {
                    $subscription_entry = array(
                        'menu_class'        => 'subscriptions-link',
                        'menu_link_text'    => esc_html__('Subscriptions', 'asgaros-forum'),
                        'menu_url'          => $this->get_link('subscriptions'),
                        'menu_login_status' => 1,
                        'menu_new_tab'      => false,
                    );
                }
                $menu_entries['subscription'] = $subscription_entry;

                $activity_entry = null;
                if ($this->options['enable_activity']) {
                    $activity_entry = array(
                        'menu_class'        => 'activity-link',
                        'menu_link_text'    => esc_html__('Activity', 'asgaros-forum'),
                        'menu_url'          => $this->get_link('activity'),
                        'menu_login_status' => 0,
                        'menu_new_tab'      => false,
                    );
                }
                $menu_entries['activity'] = $activity_entry;

                $menu_entries['login']    = $this->showLoginLink();
                $menu_entries['register'] = $this->showRegisterLink();
                $menu_entries['logout']   = $this->showLogoutLink();

                // Apply filter to menu entries
                $menu_entries = apply_filters('asgarosforum_filter_header_menu', $menu_entries);

                $this->drawMenuEntries($menu_entries);
                do_action('asgarosforum_custom_header_menu');
            echo '</div>';

            if ($this->options['enable_search'] && $this->current_view !== 'search') {
                if (isset($this->lazy_subsystems['search'])) {
                    $this->search->show_search_input();
                } else {
                    $search_url = $this->get_link('search', false, false, '', false);
                    $kw         = (isset($_GET['keywords']) && is_string($_GET['keywords'])) ? sanitize_text_field(wp_unslash($_GET['keywords'])) : '';
                    echo '<div id="forum-search">';
                    echo '<form method="get" action="'.esc_url($search_url).'">';
                    wp_parse_str((string) wp_parse_url($search_url, PHP_URL_QUERY), $search_query);
                    foreach (array('view', 'p', 'page_id') as $qfield) {
                        if (isset($search_query[$qfield])) {
                            echo '<input name="'.esc_attr($qfield).'" type="hidden" value="'.esc_attr($search_query[$qfield]).'">';
                        }
                    }
                    echo '<button class="search-icon" type="submit" aria-label="'.esc_attr__('Search forum', 'asgaros-forum').'"><span class="fas fa-search" aria-hidden="true"></span></button>';
                    echo '<input name="keywords" type="search" maxlength="200" aria-label="'.esc_attr__('Keywords', 'asgaros-forum').'" placeholder="'.esc_attr__('Search …', 'asgaros-forum').'" value="'.esc_attr($kw).'">';
                    echo '</form>';
                    echo '<a href="'.esc_url($search_url).'">'.esc_html__('Filters', 'asgaros-forum').'</a>';
                    echo '</div>';
                }
            }

            echo '<div class="clear"></div>';
        echo '</div>';

        $this->breadcrumbs->show_breadcrumbs();
    }

    public function drawMenuEntries($menu_entries) {
        // Ensure that menu-entries are not empty.
        if (empty($menu_entries) || !is_array($menu_entries)) { return;
        }

        foreach ($menu_entries as $menu_entry) {
            // Check menu entry.
            if (empty($menu_entry)) { continue;
            }
            if (!isset($menu_entry['menu_new_tab'])) { $menu_entry['menu_new_tab'] = false;
            }
            if (!isset($menu_entry['menu_url'])) { $menu_entry['menu_url'] = '/';
            }
            if (!isset($menu_entry['menu_login_status'])) { $menu_entry['menu_login_status'] = 0;
            }
            if (!isset($menu_entry['menu_link_text'])) { $menu_entry['menu_link_text'] = __('Link Text Missing', 'asgaros-forum');
            }

            // Check login status.
            $login_status      = is_user_logged_in();
            $menu_login_status = $menu_entry['menu_login_status'];

            if ($menu_login_status == 1 && ! $login_status) {
                continue;
            } else if ($menu_login_status == 2 && $login_status) {
                continue;
            }

            // Check if menu-URL is a slug.
            $menu_url = $menu_entry['menu_url'];

            if ($menu_url[0] == '/') {
                $menu_url = get_home_url().$menu_url;
            }

            // Check menu class.
            $menu_class = (isset($menu_entry['menu_class'])) ? $menu_entry['menu_class'] : 'default-link';

            // Check if link has to open in a new tab.
            $new_tab = ($menu_entry['menu_new_tab']) ? '_blank' : '_self';

            echo '<a class="'.esc_attr($menu_class).'" href="'.esc_url($menu_url).'" target="'.esc_attr($new_tab).'">'.esc_html($menu_entry['menu_link_text']).'</a>';
        }
    }

    public function homeLink() {
        $home_url = $this->get_link('home');

        return array(
            'menu_class'        => 'home-link',
            'menu_link_text'    => esc_html__('Forum', 'asgaros-forum'),
            'menu_url'          => $home_url,
            'menu_login_status' => 0,
            'menu_new_tab'      => false,
        );
    }

    public function showLogoutLink() {
        if ($this->options['show_logout_button']) {
            $logout_url = wp_logout_url($this->get_link('current', false, false, '', false));

            return array(
                'menu_class'        => 'logout-link',
                'menu_link_text'    => esc_html__('Logout', 'asgaros-forum'),
                'menu_url'          => $logout_url,
                'menu_login_status' => 1,
                'menu_new_tab'      => false,
            );
        }
    }

    public function showLoginLink() {
        if ($this->options['show_login_button']) {
            $login_url = wp_login_url($this->get_link('current', false, false, '', false));

            if (!empty($this->options['custom_url_login'])) {
                $login_url = $this->options['custom_url_login'];
            }

            return array(
                'menu_class'        => 'login-link',
                'menu_link_text'    => esc_html__('Login', 'asgaros-forum'),
                'menu_url'          => $login_url,
                'menu_login_status' => 2,
                'menu_new_tab'      => false,
            );
        }
    }

    public function showRegisterLink() {
        if ( $this->options['show_register_button']) {
            $register_url = wp_registration_url();

            if (!empty($this->options['custom_url_register'])) {
                $register_url = $this->options['custom_url_register'];
            }

            return array(
                'menu_class'        => 'register-link',
                'menu_link_text'    => esc_html__('Register', 'asgaros-forum'),
                'menu_url'          => $register_url,
                'menu_login_status' => 2,
                'menu_new_tab'      => false,
            );
        }
    }

    public function delete_topic($topic_id, $admin_action = false, $permission_check = true) {
        // Cancel when no topic is given.
        if (!$topic_id) {
            return false;
        }

        // Cancel when topic does not exist.
        if (!$this->content->topic_exists($topic_id)) {
            return false;
        }

        // Cancel if user cannot delete topic.
        if ($permission_check) {
            $user_id = get_current_user_id();

            if (!$this->permissions->can_delete_topic($user_id, $topic_id)) {
                return false;
            }
        }

        // Continue ...
        do_action('asgarosforum_before_delete_topic', $topic_id);

        // Delete posts (batch when no per-post delete hooks are registered).
        if (!has_action('asgarosforum_before_delete_post') && !has_action('asgarosforum_after_delete_post')) {
            $post_rows = $this->db->get_results($this->db->prepare("SELECT id, uploads FROM {$this->tables->posts} WHERE parent_id = %d;", $topic_id));
            if (!empty($post_rows)) {
                $post_ids = array();
                foreach ($post_rows as $pr) {
                    $pid        = (int) $pr->id;
                    $post_ids[] = $pid;
                    if (!empty($pr->uploads)) {
                        $this->uploads->delete_post_files($pid);
                    }
                }
                $ids_sql = implode(',', $post_ids);
                $this->db->query("DELETE FROM {$this->tables->reports} WHERE post_id IN ({$ids_sql});");
                $this->db->query("DELETE FROM {$this->tables->reactions} WHERE post_id IN ({$ids_sql});");
                $this->db->delete($this->tables->posts, array('parent_id' => $topic_id), array('%d'));
            }
        } else {
            $posts = $this->db->get_col($this->db->prepare("SELECT id FROM {$this->tables->posts} WHERE parent_id = %d;", $topic_id));
            foreach ($posts as $post) {
                $this->remove_post($post, false);
            }
        }

        // Ensure poll cleanup hook is attached when polls are enabled.
        if ($this->options['enable_polls']) {
            $this->polls;
        }

        // Delete topic.
        $this->db->delete($this->tables->topics, array('id' => $topic_id), array('%d'));
        $this->notifications->remove_all_topic_subscriptions($topic_id);
        $this->content->clear_first_post_cache($topic_id);
        $this->clear_user_post_count_cache();
        $this->clear_content_caches();
        unset($this->cache['get_lastpost_in_topic'][$topic_id]);

        do_action('asgarosforum_after_delete_topic', $topic_id);

        if (!$admin_action) {
            wp_safe_redirect(html_entity_decode($this->get_link('forum', $this->current_forum)));
            exit;
        }
    }

    public function moveTopic() {
		// Ensure forum-ID is set.
		if (empty($_POST['newForumID'])) {
			return;
		}

        $new_forum_id = sanitize_key($_POST['newForumID']);

        if ($this->permissions->isModerator('current') && $new_forum_id && $this->content->forum_exists($new_forum_id)) {
            $this->db->update($this->tables->topics, array('parent_id' => $new_forum_id), array('id' => $this->current_topic), array('%d'), array('%d'));
            $this->db->update($this->tables->posts, array('forum_id' => $new_forum_id), array('parent_id' => $this->current_topic), array('%d'), array('%d'));
            $this->clear_content_caches();
            wp_safe_redirect(html_entity_decode($this->get_link('topic', $this->current_topic)));
            exit;
        }
    }

    public function remove_post($post_id, $permission_check = true) {
        // Cancel if no post is given.
        if (!$post_id) {
            return false;
        }

        // Cancel if post does not exist.
        if (!$this->content->post_exists($post_id)) {
            return false;
        }

        // Cancel if user cannot delete post.
        if ($permission_check) {
            $user_id = get_current_user_id();

            if (!$this->permissions->can_delete_post($user_id, $post_id)) {
                return false;
            }
        }

        // Delete post.
        do_action('asgarosforum_before_delete_post', $post_id);
        $this->uploads->delete_post_files($post_id);
        $this->reports->remove_report($post_id, false);
        $this->reactions->remove_all_reactions($post_id);
        $this->db->delete($this->tables->posts, array('id' => $post_id), array('%d'));
        $this->clear_user_post_count_cache();
        $this->clear_content_caches();
        do_action('asgarosforum_after_delete_post', $post_id);
    }

    public function change_status($property) {
        $user_id = get_current_user_id();

        if ($property == 'closed') {
            if (!$this->permissions->can_close_topic($user_id, $this->current_topic)) {
                return false;
            }

            $this->db->update($this->tables->topics, array('closed' => 1), array('id' => $this->current_topic), array('%d'), array('%d'));
            $this->clear_content_caches();
        } else if ($property == 'open') {
            if (!$this->permissions->can_open_topic($user_id, $this->current_topic)) {
                return false;
            }

            $this->db->update($this->tables->topics, array('closed' => 0), array('id' => $this->current_topic), array('%d'), array('%d'));
            $this->clear_content_caches();
        }
    }

    public function set_sticky($topic_id, $sticky_mode) {
		// Ensure that the user is able to pin topics.
		if (!$this->permissions->can_pin_topic(get_current_user_id(), $this->current_topic)) {
			return;
		}

        // Ensure that only correct values can get set.
        switch ($sticky_mode) {
            case 0:
            case 1:
            case 2:
                $this->db->update($this->tables->topics, array('sticky' => $sticky_mode), array('id' => $topic_id), array('%d'), array('%d'));
                $this->clear_content_caches();
                break;
        }
    }

    private $is_topic_sticky_cache = array();
    private $is_topic_closed_cache = array();

    public function prime_topic_state($topic_id, $sticky, $closed) {
        $tid = (int) $topic_id;
        if ($tid > 0) {
            $this->is_topic_sticky_cache[$tid] = ((int) $sticky > 0);
            $this->is_topic_closed_cache[$tid] = ((int) $closed === 1);
        }
    }

    public function is_topic_sticky($topic_id) {
        $tid = (int) $topic_id;
        if (!isset($this->is_topic_sticky_cache[$tid])) {
            $status                            = $this->db->get_var($this->db->prepare("SELECT sticky FROM {$this->tables->topics} WHERE id = %d;", $tid));
            $this->is_topic_sticky_cache[$tid] = ((int) $status > 0);
        }

        return $this->is_topic_sticky_cache[$tid];
    }

    public function is_topic_closed($topic_id) {
        $tid = (int) $topic_id;
        if (!isset($this->is_topic_closed_cache[$tid])) {
            $status                            = $this->db->get_var($this->db->prepare("SELECT closed FROM {$this->tables->topics} WHERE id = %d;", $tid));
            $this->is_topic_closed_cache[$tid] = ((int) $status === 1);
        }

        return $this->is_topic_closed_cache[$tid];
    }

    private $forum_status_cache = array();
    // Returns TRUE if the forum is opened or the user has at least moderator rights.
    public function forumIsOpen() {
        if (!$this->permissions->isModerator('current')) {
            $fid = (int) $this->current_forum;
            if (!isset($this->forum_status_cache[$fid])) {
                if (isset($this->forums_by_id_cache[$fid])) {
                    $this->forum_status_cache[$fid] = $this->forums_by_id_cache[$fid]->forum_status;
                } else {
                    $this->forum_status_cache[$fid] = $this->db->get_var($this->db->prepare("SELECT forum_status FROM {$this->tables->forums} WHERE id = %d;", $fid));
                }
            }

            if ($this->forum_status_cache[$fid] == 'closed') {
                return false;
            }
        }

        return true;
    }

    // Builds and returns a requested link.
    public function get_link($type, $elementID = false, $additionalParameters = false, $appendix = '', $escapeURL = true) {
        return $this->rewrite->get_link($type, $elementID, $additionalParameters, $appendix, $escapeURL);
    }

    // Checks if an element exists and sets all parent IDs based on the given id and its content type.
    public function setParents($id, $contentType) {
        // Set possible error messages.
        $error          = array();
        $error['post']  = __('Sorry, this post does not exist.', 'asgaros-forum');
        $error['topic'] = __('Sorry, this topic does not exist.', 'asgaros-forum');
        $error['forum'] = __('Sorry, this forum does not exist.', 'asgaros-forum');

        if ($id) {
            $query   = '';
            $results = false;

            // Build the query (also fetch metadata to prime downstream caches in 1 round-trip).
            switch ($contentType) {
                case 'post':
                    $query = $this->db->prepare(
                        "SELECT f.parent_id AS current_category, f.id AS current_forum, f.name AS current_forum_name, f.slug AS current_forum_slug, f.forum_status AS current_forum_status, f.parent_forum AS parent_forum, pf.name AS parent_forum_name, pf.slug AS parent_forum_slug, t.id AS current_topic, t.name AS current_topic_name, t.slug AS current_topic_slug, t.author_id AS current_topic_author, t.sticky AS current_topic_sticky, t.closed AS current_topic_closed, t.approved AS current_topic_approved, p.id AS current_post, SUBSTR(p.text, 1, 500) AS current_description FROM {$this->tables->forums} AS f LEFT JOIN {$this->tables->forums} AS pf ON (pf.id = f.parent_forum) LEFT JOIN {$this->tables->topics} AS t ON (f.id = t.parent_id) LEFT JOIN {$this->tables->posts} AS p ON (t.id = p.parent_id) WHERE p.id = %d;",
                        $id
                    );
                    break;
                case 'topic':
                    $query = $this->db->prepare(
                        "SELECT f.parent_id AS current_category, f.id AS current_forum, f.name AS current_forum_name, f.slug AS current_forum_slug, f.forum_status AS current_forum_status, f.parent_forum AS parent_forum, pf.name AS parent_forum_name, pf.slug AS parent_forum_slug, t.id AS current_topic, t.name AS current_topic_name, t.slug AS current_topic_slug, t.author_id AS current_topic_author, t.sticky AS current_topic_sticky, t.closed AS current_topic_closed, t.approved AS current_topic_approved, (SELECT SUBSTR(td.text, 1, 500) FROM {$this->tables->posts} AS td WHERE td.parent_id = t.id ORDER BY td.id ASC LIMIT 1) AS current_description FROM {$this->tables->forums} AS f LEFT JOIN {$this->tables->forums} AS pf ON (pf.id = f.parent_forum) LEFT JOIN {$this->tables->topics} AS t ON (f.id = t.parent_id) WHERE t.id = %d;",
                        $id
                    );
                    break;
                case 'forum':
                    $query = $this->db->prepare(
                        "SELECT f.parent_id AS current_category, f.id AS current_forum, f.name AS current_forum_name, f.slug AS current_forum_slug, f.forum_status AS current_forum_status, f.parent_forum AS parent_forum, pf.name AS parent_forum_name, pf.slug AS parent_forum_slug, f.description AS current_description FROM {$this->tables->forums} AS f LEFT JOIN {$this->tables->forums} AS pf ON (pf.id = f.parent_forum) WHERE f.id = %d;",
                        $id
                    );
                    break;
            }

            $results = $this->db->get_row($query);

            // When the element exists, set parents and exit function.
            if ($results) {
                if ($contentType === 'post' || $contentType === 'topic' || $contentType === 'forum') {
                    // Generate description.
                    $description               = $results->current_description;
                    $description               = wp_strip_all_tags($description);
                    $description               = esc_html($description);
                    $description               = str_replace(array("\r", "\n"), '', $description);
                    $this->current_description = $this->cut_string($description, 155, true);

                    $this->current_category   = $results->current_category;
                    $this->parent_forum       = $results->parent_forum;
                    $this->parent_forum_name  = $results->parent_forum_name;
                    $this->current_forum      = $results->current_forum;
                    $this->current_forum_name = $results->current_forum_name;

                    if (isset($results->current_forum_status)) {
                        $this->forum_status_cache[(int) $results->current_forum] = $results->current_forum_status;
                    }
                    $forum_slugs = array();
                    if (!empty($results->current_forum_slug)) {
                        $forum_slugs[(int) $results->current_forum] = $results->current_forum_slug;
                    }
                    if (!empty($results->parent_forum) && !empty($results->parent_forum_slug)) {
                        $forum_slugs[(int) $results->parent_forum] = $results->parent_forum_slug;
                    }
                    if (!empty($forum_slugs)) {
                        $this->rewrite->prime_slug_cache('forum', $forum_slugs);
                    }
                }

                $this->current_topic      = ($contentType === 'post' || $contentType === 'topic') ? $results->current_topic : false;
                $this->current_topic_name = ($contentType === 'post' || $contentType === 'topic') ? $results->current_topic_name : false;
                $this->current_post       = ($contentType === 'post') ? $results->current_post : false;

                if ($this->current_topic) {
                    $tid = (int) $this->current_topic;
                    $this->current_topic_slug        = isset($results->current_topic_slug) ? $results->current_topic_slug : '';
                    $this->topic_starter_cache[$tid] = $results->current_topic_author;
                    $this->prime_topic_state($tid, $results->current_topic_sticky, $results->current_topic_closed);
                    $this->approval->prime_topic_approved($tid, $results->current_topic_approved);
                    if (!empty($this->current_topic_slug)) {
                        $this->rewrite->prime_slug_cache('topic', array($tid => $this->current_topic_slug));
                    }
                }

                $this->parents_set = true;
                return;
            }
        }

        // Assign error message, because when this location is reached, no parents has been set.
        $this->error = $error[$contentType];
    }

    // Returns the amount of users.
    public function count_users() {
        $cached = AsgarosForumCache::get('users', 'count_users', $found);
        if ($found && is_numeric($cached)) {
            return (string) (int) $cached;
        }
        $count = $this->db->get_var("SELECT COUNT(u.ID) FROM {$this->db->users} u");
        AsgarosForumCache::set('users', 'count_users', (int) $count, 600);
        return $count;
    }

    // Prevents oembed dataparsing for links which points to the own forum.
    public function prevent_oembed_dataparse($returnString, $data, $url) {
        $url_check = strpos($url, $this->rewrite->get_link('home'));

        if ($url_check !== false) {
            return $url;
        }

        return $returnString;
    }

    public function create_file($path, $content) {
        // Create binding for the file first.
        $binding = @fopen($path, 'wb');

        // Check if the binding could get created.
        if ($binding) {
            // Write the content to the file.
            $writing = @fwrite($binding, $content);

            // Close the file.
            fclose($binding);

            // Clear stat cache so we can set the correct permissions.
            clearstatcache();

            // Get information about the file.
            $file_stats = @stat(dirname($path));

            // Update the permissions of the file.
            $file_permissions = $file_stats['mode'] & 0007777;
    		$file_permissions = $file_permissions & 0000666;
    		@chmod($path, $file_permissions);

            // Clear stat cache again so PHP is aware of the new permissions.
            clearstatcache();

            return true;
        }

        return false;
    }

    public function read_file($path) {
        // Create binding for the file first.
    	$binding = @fopen($path, 'r');

        // Check if the binding could get created.
    	if ($binding) {
            // Ensure that the file is not empty.
    		$file_size = @filesize($path);

    		if (isset($file_size) && $file_size > 0) {
                // Read the complete file.
    			$file_data = fread($binding, $file_size);

                // Close the file.
    			fclose($binding);

                // Return the file data.
    			return $file_data;
    		}
    	}

        return false;
    }

    public function delete_file($path) {
        if (file_exists($path)) {
            wp_delete_file($path);
        }
    }

    public function delete_user_form_reassign($current_user, $userids) {
        // Remove own ID from users which should get deleted.
        $userids = array_diff($userids, array($current_user->ID));

        // Cancel if there are no users to delete.
        if (empty($userids)) {
            return;
        }

        // Check if users have posts or topics.
        $users_have_content = false;

		if ($this->db->get_var("SELECT ID FROM {$this->tables->posts} WHERE author_id IN(".implode(',', $userids).') LIMIT 1;')) {
			$users_have_content = true;
		}

        if ($this->db->get_var("SELECT ID FROM {$this->tables->topics} WHERE author_id IN(".implode(',', $userids).') LIMIT 1;')) {
			$users_have_content = true;
		}

        // Cancel if users have no posts.
        if ($users_have_content === false) {
            return;
        }

        // Show reassign-options.
        echo '<h2>'.esc_html__('Forum', 'asgaros-forum').'</h2>';

        echo '<fieldset>';
        echo '<p><legend>';

        // Count users to delete.
		$go_delete = count($userids);

        if ($go_delete === 1) {
            echo esc_html__('What should be done with forum posts owned by this user?', 'asgaros-forum');
        } else {
            echo esc_html__('What should be done with forum posts owned by these users?', 'asgaros-forum');
        }
        echo '</legend></p>';

	    echo '<ul style="list-style: none;">';

		// No reassign
		echo '<li><input type="radio" id="forum_reassign0" name="forum_reassign" value="no" checked="checked">';
        echo '<label for="forum_reassign0">'.esc_html__('Do not reassign forum posts.', 'asgaros-forum').'</label></li>';

		// Reassign
		echo '<li><input type="radio" id="forum_reassign1" name="forum_reassign" value="yes">';
		echo '<label for="forum_reassign1">'.esc_html__('Reassign all forum posts to:', 'asgaros-forum').'</label>&nbsp;';
        wp_dropdown_users(array(
			'name'    => 'forum_reassign_user',
			'exclude' => $userids,
		));
		echo '</li>';

		// Delete
		echo '<li><input type="radio" id="forum_reassign2" name="forum_reassign" value="delete">';
        echo '<label for="forum_reassign2">'.esc_html__('Delete all forum posts and topics owned by this user.', 'asgaros-forum').'</label></li>';

		echo '</ul></fieldset>';
    }

    public function deleted_user_reassign($id, $reassign) {
        // Ensure that correct values are passed.
        if (empty($_POST['forum_reassign'])) {
            return;
        }

		if (!in_array($_POST['forum_reassign'], array('no', 'yes', 'delete'))) {
			return;
		}

		// Reassign forum posts and topics.
        if ($_POST['forum_reassign'] == 'yes') {
            if (empty($_POST['forum_reassign_user'])) {
				return;
			}

			$author_id = sanitize_key($_POST['forum_reassign_user']);
			$this->db->update($this->tables->posts, array('author_id' => $author_id), array('author_id' => $id), array('%d'), array('%d'));
			$this->db->update($this->tables->topics, array('author_id' => $author_id), array('author_id' => $id), array('%d'), array('%d'));
            $this->clear_content_caches();
        }

		// Delete forum posts and topics.
		if ($_POST['forum_reassign'] == 'delete') {
			// First delete topics ...
			$topics = $this->db->get_col("SELECT id FROM {$this->tables->topics} WHERE author_id = {$id};");

			if (!empty($topics)) {
				foreach ($topics as $topic) {
					$this->delete_topic($topic, true, false);
				}
			}

			// Then delete posts ...
			$posts = $this->db->get_col("SELECT id FROM {$this->tables->posts} WHERE author_id = {$id};");

			if (!empty($posts)) {
				foreach ($posts as $post) {
					$this->remove_post($post, false);
				}
			}
        }
    }

    // Extract the first URL of an image from a given string.
    public function extract_image_url($content) {
    	$images = array();

        // Check if content is given.
        if ($content) {
            // Try to find images.
            preg_match_all('#https?://[^\s\'\"<>]+\.(?:jpg|jpeg|png|gif)#isu', $content, $found, PREG_SET_ORDER);

            if (empty($found)) {
                preg_match_all('#//[^\s\'\"<>]+\.(?:jpg|jpeg|png|gif)#isu', $content, $found, PREG_SET_ORDER);
            }

            if (empty($found)) {
                preg_match_all('#https?://[^\s\'\"<>]+#isu', $content, $found, PREG_SET_ORDER);
            }

            if (empty($found)) {
                preg_match_all('#//[^\s\'\"<>]+#isu', $content, $found, PREG_SET_ORDER);
            }

            // If images found, check extensions.
            if (!empty($found)) {
                foreach ($found as $match) {
                    $extension = pathinfo($match[0], PATHINFO_EXTENSION);

                    if ($extension) {
                        $check     = false;
                        $extension = strtolower($extension);

                    	if ($extension == 'jpg' || $extension == 'jpeg' || $extension == 'png' || $extension == 'gif') {
                    		$check = true;
                    	}

                        if ($check) {
                            $images[] = $match[0];
                            break;
                        }
                    }
                }
            }
        }

    	if (empty($images)) {
            return false;
        } else {
            return $images[0];
        }
    }

    private $signature_cache = array();
    // Tries to get the signature for a given user.
    public function get_signature($user_id) {
        // Ensure signatures are enabled.
        if (!$this->options['allow_signatures']) {
            return false;
        }

        $uid = (int) $user_id;
        if (array_key_exists($uid, $this->signature_cache)) {
            return $this->signature_cache[$uid];
        }

        // Ensure that the user has the permission to use a signature.
        if (!$this->permissions->can_use_signature($uid)) {
            $this->signature_cache[$uid] = false;
            return false;
        }

        // Try to get signature.
        $signature = get_user_meta($uid, 'asgarosforum_signature', true);

        // Prepare signature based on settings.
        if ($this->options['signatures_html_allowed']) {
            $signature = strip_tags($signature, $this->options['signatures_html_tags']);
        } else {
            $signature = esc_html(wp_strip_all_tags($signature));
        }

        // Trim it.
        $signature = trim($signature);

        // Allow filtering the signature.
        $signature = apply_filters('asgarosforum_signature', $signature);

        // Ensure signature is not empty.
        if (empty($signature)) {
            $this->signature_cache[$uid] = false;
            return false;
        }

        $this->signature_cache[$uid] = $signature;
        return $signature;
    }

    public function render_reputation_badges($number) {
        if ($this->options['enable_reputation']) {
            echo '<span class="reputation-badges">';

            if ($number < $this->options['reputation_level_1_posts']) {
                echo '<i class="far fa-star-half"></i>';
            } else {
                echo '<i class="fas fa-star"></i>';

                // Add an additional star for every remaining level.
                for ($i = 2; $i <= 5; $i++) {
                    if ($number >= $this->options['reputation_level_'.$i.'_posts']) {
                        echo '<i class="fas fa-star"></i>';
                    } else {
                        break;
                    }
                }
            }

            echo '</span>';
        }
    }

    /*******************************************/
    /* Functions for automatic topic creation. */
    /*******************************************/

    public function post_transition_update($new_status, $old_status, $post) {
        // Ensure that the required option is activated.
        if ($this->options['create_blog_topics_id'] == 0) {
            return;
        }

        if ($post->post_type == 'post' && $new_status == 'publish' && $old_status != 'publish') {
            $forum_id = $this->options['create_blog_topics_id'];

            $this->create_blog_topic($forum_id, $post);
        }
    }

    public function create_blog_topic($forum_id, $post_object) {
        if ($this->content->forum_exists($forum_id)) {
			// Prepare title and content
            $post_title   = apply_filters('asgarosforum_filter_automatic_topic_title', $post_object->post_title, $post_object);
            $post_content = apply_filters('asgarosforum_filter_automatic_topic_content', $post_object->post_content, $post_object);

			// Create the new topic
            $ids = $this->content->insert_topic($forum_id, $post_title, $post_content, $post_object->post_author);

			if ($this->approval->is_topic_approved($ids->topic_id)) {
				// Send notifications about new topic.
				$this->notifications->notify_about_new_topic($ids->topic_id);
			} else {
				// Notify siteowner about new unapproved topic.
				$this->approval->notify_about_new_unapproved_topic($ids->topic_id);
			}
        }
    }

    public function add_topic_meta_box_setup() {
        add_action('add_meta_boxes', array($this, 'add_topic_meta_box'), 10, 2);
        add_action('save_post', array($this, 'process_topic_meta_box'), 10, 2);
    }

    public function add_topic_meta_box($post_type, $post) {
        if (!current_user_can('publish_post', $post->ID)) {
            return;
        }

        $post_types = apply_filters('asgarosforum_filter_meta_post_type', array('post', 'page'));

        add_meta_box(
            'asgaros-forum-topic-meta-box',
            __('Create Forum Topic', 'asgaros-forum'),
            array($this, 'add_topic_meta_box_content'),
            $post_types,
            'side',
            'low'
        );
    }

    public function add_topic_meta_box_content($post) {
        echo '<select name="add_topic_in_forum" id="add_topic_in_forum">';
        echo '<option value="0"></option>';

        // Generate list of available forums.
        $categories = $this->content->get_categories(false);

        if ($categories) {
            foreach ($categories as $category) {
                $forums = $this->get_forums($category->term_id, 0);

                if ($forums) {
                    foreach ($forums as $forum) {
                        echo '<option value="'.esc_attr($forum->id).'">'.esc_html($forum->name).'</option>';

                        if ($forum->count_subforums > 0) {
                            $subforums = $this->get_forums($category->term_id, $forum->id);

                            foreach ($subforums as $subforum) {
                                echo '<option value="'.esc_attr($subforum->id).'">--- '.esc_html($subforum->name).'</option>';
                            }
                        }
                    }
                }
            }
        }

        echo '</select>';
        echo '<br>';
        echo '<label for="add_topic_in_forum">'.esc_html__('A topic is created in the selected forum when you save this document.', 'asgaros-forum').'</label>';
    }

    public function process_topic_meta_box($post_id, $post) {
        if (!current_user_can('publish_post', $post_id)) {
            return;
        }

		$forum_id = !empty($_POST['add_topic_in_forum']) ? sanitize_key($_POST['add_topic_in_forum']) : 0;

        if ($forum_id > 0) {
            $this->create_blog_topic($forum_id, $post);
        }
    }

	public function has_error() {
		if (!empty($this->error)) {
			return true;
		}

		return false;
	}

	public function render_error() {
		echo '<div class="error">';
		echo wp_kses_post($this->error);
		echo '</div>';
	}
}
