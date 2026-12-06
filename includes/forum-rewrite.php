<?php

if (!defined('ABSPATH')) {
    exit;
}

class AsgarosForumRewrite {
    private $asgarosforum  = null;
    public $use_permalinks = false;
    private $links         = array();
    public $slug_cache     = array();
    private $view_mapping  = array();
    private $trailing_slash = null;
    private $rewrite_rules_checked = false;

    public function __construct($asgarosForumObject) {
		$this->asgarosforum = $asgarosForumObject;

        // Build view-mapping.
        $this->build_view_mapping();

        // Check if permalinks are enabled.
        if ($this->asgarosforum->options['enable_seo_urls'] && get_option('permalink_structure')) {
            $this->use_permalinks = true;

            add_filter('rewrite_rules_array', array($this, 'add_rewrite_rules_array'));
            add_filter('redirect_canonical', array($this, 'disable_front_page_redirect'), 10, 2);
        }
	}

    private function build_view_mapping() {
        $this->view_mapping['activity']      = $this->asgarosforum->options['view_name_activity'];
        $this->view_mapping['subscriptions'] = $this->asgarosforum->options['view_name_subscriptions'];
        $this->view_mapping['search']        = $this->asgarosforum->options['view_name_search'];
        $this->view_mapping['forum']         = $this->asgarosforum->options['view_name_forum'];
        $this->view_mapping['topic']         = $this->asgarosforum->options['view_name_topic'];
        $this->view_mapping['addtopic']      = $this->asgarosforum->options['view_name_addtopic'];
        $this->view_mapping['movetopic']     = $this->asgarosforum->options['view_name_movetopic'];
        $this->view_mapping['addpost']       = $this->asgarosforum->options['view_name_addpost'];
        $this->view_mapping['editpost']      = $this->asgarosforum->options['view_name_editpost'];
        $this->view_mapping['markallread']   = $this->asgarosforum->options['view_name_markallread'];
        $this->view_mapping['members']       = $this->asgarosforum->options['view_name_members'];
        $this->view_mapping['profile']       = $this->asgarosforum->options['view_name_profile'];
        $this->view_mapping['history']       = $this->asgarosforum->options['view_name_history'];
        $this->view_mapping['unread']        = $this->asgarosforum->options['view_name_unread'];
        $this->view_mapping['unapproved']    = $this->asgarosforum->options['view_name_unapproved'];
        $this->view_mapping['reports']       = $this->asgarosforum->options['view_name_reports'];
    }

    // Ensures that all rewrite rules exist.
    private function ensure_rewrite_rules() {
        if ($this->use_permalinks && !$this->rewrite_rules_checked && ($this->asgarosforum->executePlugin || is_admin())) {
            $this->rewrite_rules_checked = true;
            // Get the rewrite rule pattern.
            $pattern = $this->generate_rewrite_rule_pattern($this->asgarosforum->options['location']);

            $rules = get_option('rewrite_rules');

            if (!isset($rules[$pattern])) {
                flush_rewrite_rules(false);
            }
        }
    }

    // TODO: Use this function for all redirects.
    public function redirect($location) {
        if ($location === 'overview') {
            $location = $this->get_link('home');
        }

        wp_safe_redirect($location);
        exit;
    }

    // Generate all necessary rewrite rules.
    public function add_rewrite_rules_array($rules) {
        // Get all pages with a shortcode first.
        $page_ids = $this->asgarosforum->db->get_col('SELECT ID FROM '.$this->asgarosforum->db->prefix.'posts WHERE post_type = "page" AND (post_content LIKE "%[forum%" OR post_content LIKE "%[Forum%") AND post_status <> "trash";');

        if (!empty($page_ids)) {
            foreach ($page_ids as $page_id) {
                // Get the rewrite rule pattern.
                $pattern = $this->generate_rewrite_rule_pattern($page_id);

                // Set target url.
                $target_url = 'index.php?page_id='.$page_id;

                // Add rule to array when it does not exists.
                if (!in_array($target_url, $rules)) {
                    $rules = array_merge(array($pattern => $target_url), $rules);
                }
            }
        }

        return $rules;
    }

    // Generates a rewrite rule pattern based on the given page id.
    private function generate_rewrite_rule_pattern($page_id) {
        // Retrieve relative base url. We need to use the internal _get_page_link function because
        // otherwise the generated links would not be correct when the forum is located on a static front page.
        $home_url = trailingslashit(home_url());
        $perm_url = trailingslashit(_get_page_link($page_id));
        $base_url = str_replace($home_url, '', $perm_url);
        $base_url = untrailingslashit($base_url);

        // Generate the pattern.
        $pattern = $base_url.'((?:/|$).*)$';

        return $pattern;
    }

    // Disable canonical redirect for the static front page when the forum is located on it. Otherwise the rewrite rules would not work.
    public function disable_front_page_redirect($requested_url, $do_redirect) {
        global $post;

        // Ensure that the post object is set.
        if (isset($post)) {
            if (get_option('show_on_front') === 'page') {
                $front_page_id = get_option('page_on_front');

                if ($front_page_id == $post->ID && $front_page_id == $this->asgarosforum->options['location']) {
                    $requested_url = false;
                }
            }
        }

        return $requested_url;
    }

    // Tries to parse the url and set the corresponding values.
    public function parse_url() {
        // Set the current view.
        if (!empty($_GET['view'])) {
            $view = sanitize_key($_GET['view']);
            $key  = array_search($view, $this->view_mapping);

            if ($key == false) {
                $this->asgarosforum->current_view = $view;
            } else {
                $this->asgarosforum->current_view = $key;
            }
        }

        // Set the current element id.
        if (!empty($_GET['id'])) {
            $this->asgarosforum->current_element = absint($_GET['id']);
        }

        // Set the current page.
        if (isset($_GET['part']) && absint($_GET['part']) > 0) {
            $this->asgarosforum->current_page = (absint($_GET['part']) - 1);
        }

        // Fallback for old view-name.
        if ($this->asgarosforum->current_view == 'thread') {
            $this->asgarosforum->current_view = 'topic';
        }

        // Try to set current elements based on permalinks.
        if ($this->use_permalinks) {
            // Do a 301 redirect if necessary.
            $this->maybe_301_redirect();

            // Create base urls.
            $home_url    = $this->get_link('home');
            $current_url = $this->get_link('current');

            // Remove the home url from the beginning of the current url.
            $parsed_url = preg_replace('#^/?'.preg_quote($home_url).'#isu', '', $current_url, 1);

            // Remove parameters from the current url.
            $parsed_url = preg_replace('#/?\?.*$#isu', '', $parsed_url);

            // Trim url and split parameters.
            $parsed_url = trim($parsed_url, '/');
            $parsed_url = explode('/', $parsed_url);

            // Set the current view.
            if (!empty($parsed_url[0])) {
                $key = array_search (esc_html($parsed_url[0]), $this->view_mapping);

                if ($key == false) {
                    $this->asgarosforum->current_view = esc_html($parsed_url[0]);
                } else {
                    $this->asgarosforum->current_view = $key;
                }
            }

            // Set the current element id.
            if (!empty($parsed_url[1])) {
                // If we have a numeric value, its already an id.
                if (is_numeric($parsed_url[1])) {
                    $this->asgarosforum->current_element = absint($parsed_url[1]);

                    // But this does not hold for usernames because they can be numeric as well.
                    if ($this->asgarosforum->current_view == 'profile' || $this->asgarosforum->current_view == 'history') {
                        // Only make the conversion when slugs are used for profile-URLs.
                        if ($this->asgarosforum->options['seo_url_mode_profile'] === 'slug') {
                            $this->asgarosforum->current_element = $this->convert_slug_to_id($parsed_url[1], $this->asgarosforum->current_view);
                        }
                    }
                } else {
                    $this->asgarosforum->current_element = $this->convert_slug_to_id($parsed_url[1], $this->asgarosforum->current_view);
                }
            }
        }
    }

    // Do a 301 redirect if necessary.
    public function maybe_301_redirect() {
        // When permalinks are enabled and view/id are already set, an old URL was used.
        // In this case we have to do a 301 redirect to point to the updated location.
        // This is necessary to prevent multiple links pointing to the same content in
        // search engines.
        if ($this->asgarosforum->current_view) {
            $view = $this->asgarosforum->current_view;
            $parameters = $view === 'search' ? $this->asgarosforum->search->get_query_args() : false;
            $redirect_link = $this->get_link($view, $this->asgarosforum->current_element, $parameters, '', false);

            if ($this->asgarosforum->current_page) {
                $redirect_link = add_query_arg(array('part' => ($this->asgarosforum->current_page + 1)), $redirect_link);
            }

            $redirect_link = html_entity_decode($redirect_link);

            wp_safe_redirect($redirect_link, 301);
            exit;
        }
    }

    // Builds and returns a requested link.
    public function get_link($type, $element_id = false, $additional_parameters = false, $appendix = '', $escape_url = true) {
        // Make function available while using the REST-API.
	    if (empty($this->links)) {
            $this->set_links();
        }

	    // Only generate a link when that type is available.
        if (isset($this->links[$type])) {
            // Initialize the base-link.
            $link = $this->links[$type];

            // Set an ID if available.
            if ($element_id) {
                if ($this->use_permalinks) {
                    if (is_numeric($element_id)) {
                        $element_id = $this->convert_id_to_slug($element_id, $type);
                    }

                    $link = $link.$element_id;

                    // Append trailing slash to URL.
                    if ($this->trailing_slash === null) {
                        $this->trailing_slash = apply_filters('asgarosforum_seo_trailing_slash', '/');
                    }
                    $link = $link.$this->trailing_slash;
                } else {
                    $link = add_query_arg('id', $element_id, $link);
                }
            }

            // Set additional parameters if available, otherwise let the link unchanged.
            $link = ($additional_parameters) ? add_query_arg($additional_parameters, $link) : $link;

            // Return (escaped) URL with optional appendix at the end if set.
            if ($escape_url) {
                return esc_url($link.$appendix);
            } else {
                return $link.$appendix;
            }
        } else {
            return false;
        }
    }

    private $cache_get_post_link_ids = array();
    private $cache_post_page         = array();

    public function set_post_page_cache($post_id, $post_page) {
        $post_id = (int) $post_id;
        if ($post_id > 0) {
            $this->cache_post_page[$post_id] = max(1, (int) $post_page);
        }
    }

    public function prime_lastpost_pages(array $post_to_topic_map) {
        if (empty($post_to_topic_map)) {
            return;
        }

        $pending_by_topic = array();
        foreach ($post_to_topic_map as $post_id => $topic_id) {
            $post_id  = (int) $post_id;
            $topic_id = (int) $topic_id;
            if ($post_id > 0 && $topic_id > 0 && !isset($this->cache_post_page[$post_id])) {
                $pending_by_topic[$topic_id][] = $post_id;
            }
        }

        if (empty($pending_by_topic)) {
            return;
        }

        $posts_per_page = max(1, (int) $this->asgarosforum->options['posts_per_page']);
        $topic_ids      = array_keys($pending_by_topic);
        sort($topic_ids, SORT_NUMERIC);
        $counts_key = 'lastpost_cnt_'.md5(implode(',', $topic_ids));
        $rows       = AsgarosForumCache::get('content', $counts_key, $counts_found);
        if (!$counts_found || !is_array($rows)) {
            $topic_ids_sql = implode(',', $topic_ids);
            $rows          = $this->asgarosforum->db->get_results(
                "SELECT parent_id, COUNT(*) AS cnt FROM {$this->asgarosforum->tables->posts} WHERE parent_id IN ({$topic_ids_sql}) GROUP BY parent_id;"
            );
            AsgarosForumCache::set('content', $counts_key, is_array($rows) ? $rows : array(), 300);
        }

        if (!empty($rows)) {
            foreach ($rows as $row) {
                $tid  = (int) $row->parent_id;
                $page = max(1, (int) ceil(((int) $row->cnt) / $posts_per_page));
                if (!empty($pending_by_topic[$tid])) {
                    foreach ($pending_by_topic[$tid] as $pid) {
                        $this->cache_post_page[$pid] = $page;
                    }
                }
            }
        }
    }

    public function prime_post_positions(array $post_to_topic_map) {
        if (empty($post_to_topic_map)) {
            return;
        }

        $by_topic = array();
        foreach ($post_to_topic_map as $post_id => $topic_id) {
            $post_id  = (int) $post_id;
            $topic_id = (int) $topic_id;
            if ($post_id > 0 && $topic_id > 0 && !isset($this->cache_post_page[$post_id])) {
                $by_topic[$topic_id][$post_id] = $post_id;
            }
        }

        if (empty($by_topic)) {
            return;
        }

        $posts_per_page = max(1, (int) $this->asgarosforum->options['posts_per_page']);
        $topic_ids_sql  = implode(',', array_keys($by_topic));

        // Fast 1-query pass: get total posts per topic via index-only scan on KEY parent_id_id.
        // Any topic with <= posts_per_page total posts is guaranteed to have all its posts on page 1!
        $totals = $this->asgarosforum->db->get_results(
            "SELECT parent_id, COUNT(*) AS cnt FROM {$this->asgarosforum->tables->posts} WHERE parent_id IN ({$topic_ids_sql}) GROUP BY parent_id;"
        );

        $multi_page_topics = array();
        if (!empty($totals)) {
            foreach ($totals as $row) {
                $tid = (int) $row->parent_id;
                $cnt = (int) $row->cnt;
                if ($cnt <= $posts_per_page) {
                    foreach ($by_topic[$tid] as $pid) {
                        $this->cache_post_page[$pid] = 1;
                    }
                } else {
                    $multi_page_topics[$tid] = $by_topic[$tid];
                }
            }
        }

        // Only compute exact id <= pid positions for the few multi-page topics!
        if (!empty($multi_page_topics)) {
            $single_pairs = array();
            $multi_pairs  = array();
            foreach ($multi_page_topics as $tid => $pids) {
                if (count($pids) === 1) {
                    $single_pairs[$tid] = reset($pids);
                } else {
                    foreach ($pids as $pid) {
                        $multi_pairs[$pid] = $tid;
                    }
                }
            }

            if (!empty($single_pairs)) {
                foreach (array_chunk($single_pairs, 25, true) as $chunk) {
                    $conds = array();
                    foreach ($chunk as $tid => $pid) {
                        $conds[] = "(parent_id = {$tid} AND id <= {$pid})";
                    }
                    $rows = $this->asgarosforum->db->get_results(
                        "SELECT parent_id, COUNT(*) AS pos FROM {$this->asgarosforum->tables->posts} WHERE ".implode(' OR ', $conds).' GROUP BY parent_id;'
                    );
                    if (!empty($rows)) {
                        foreach ($rows as $row) {
                            $tid = (int) $row->parent_id;
                            if (isset($chunk[$tid])) {
                                $pid                         = $chunk[$tid];
                                $this->cache_post_page[$pid] = max(1, (int) ceil(((int) $row->pos) / $posts_per_page));
                            }
                        }
                    }
                }
            }

            foreach ($multi_pairs as $pid => $tid) {
                $pos                         = (int) $this->asgarosforum->db->get_var(
                    $this->asgarosforum->db->prepare(
                        "SELECT COUNT(*) FROM {$this->asgarosforum->tables->posts} WHERE parent_id = %d AND id <= %d;",
                        $tid,
                        $pid
                    )
                );
                $this->cache_post_page[$pid] = max(1, (int) ceil($pos / $posts_per_page));
            }
        }
    }

    public function get_post_link($post_id, $topic_id = false, $post_page = false, $additional_parameters = array()) {
        $post_id = (int) $post_id;

        // Get the topic ID when we dont know it yet.
        if (!$topic_id) {
            $topic_id = (int) $this->asgarosforum->db->get_var($this->asgarosforum->db->prepare("SELECT parent_id FROM {$this->asgarosforum->tables->posts} WHERE id = %d;", $post_id));
        } else {
            $topic_id = (int) $topic_id;
        }

        // Get the page of the post as well when we dont know it.
        if (!$post_page) {
            if (isset($this->cache_post_page[$post_id])) {
                $post_page = $this->cache_post_page[$post_id];
            } else {
                $posts_per_page = max(1, (int) $this->asgarosforum->options['posts_per_page']);
                $post_position  = (int) $this->asgarosforum->db->get_var(
                    $this->asgarosforum->db->prepare(
                        "SELECT COUNT(*) FROM {$this->asgarosforum->tables->posts} WHERE parent_id = %d AND id <= %d;",
                        $topic_id,
                        $post_id
                    )
                );
                $post_page                       = max(1, (int) ceil($post_position / $posts_per_page));
                $this->cache_post_page[$post_id] = $post_page;
            }
        }

        $additional_parameters['part'] = $post_page;

        // Ensure that the page-parameter is only set when we are not at the first page.
        if ($additional_parameters['part'] <= 1) {
            unset($additional_parameters['part']);
        }

        // Now create the link.
        $post_link = $this->get_link('topic', $topic_id, $additional_parameters, '#postid-'.$post_id);

        return $post_link;
    }

    public function set_links() {
        global $wp;

        $this->ensure_rewrite_rules();

        // Set forum home and current link first. We need to use the internal _get_page_link function because
        // otherwise the generated links would not be correct when the forum is located on a static front page.
        $this->links['home'] = untrailingslashit(_get_page_link($this->asgarosforum->options['location']));

        // Build current link.
        $protocol = isset($_SERVER['SERVER_PROTOCOL']) ? strtolower($_SERVER['SERVER_PROTOCOL']) : 'http/1.1';
        $slash    = strpos($protocol, '/');
        $protocol = ($slash !== false) ? substr($protocol, 0, $slash) : 'http';

        if (is_ssl()) {
            $protocol .= 's';
        }

        $this->links['current'] = $protocol.'://'.$_SERVER['HTTP_HOST'].$_SERVER['REQUEST_URI'];

        // Set additional links based on global permalink-settings.
        if ($this->use_permalinks) {
            foreach ($this->view_mapping as $key => $value) {
                $this->links[$key] = $this->links['home'].'/'.$value.'/';
            }
        } else {
            foreach ($this->view_mapping as $key => $value) {
                $this->links[$key] = add_query_arg(array('view' => $value), $this->links['home']);
            }
        }
    }

    public function create_unique_slug($name, $location, $type) {
        // Suggest a new slug for the element.
        $slug = sanitize_title($name);
        $slug = (is_numeric($slug)) ? $type.'-'.$slug : $slug;

        // Query only potentially colliding slugs instead of loading the entire table.
        $like     = $this->asgarosforum->db->esc_like($slug).'-%';
        $matches  = $this->asgarosforum->db->get_col(
            $this->asgarosforum->db->prepare(
                "SELECT slug FROM {$location} WHERE slug = %s OR slug LIKE %s;",
                $slug,
                $like
            )
        );
        $existing = array();
        if (!empty($matches)) {
            $existing = array_flip($matches);
        }
        if (!empty($this->slug_cache[$type])) {
            foreach ($this->slug_cache[$type] as $cached_slug) {
                $existing[$cached_slug] = true;
            }
        }

        // Modify the suggested slug when it already exists.
        if (isset($existing[$slug])) {
            $max = 1;
            while (isset($existing[$slug.'-'.(++$max)]));
            $slug .= '-'.$max;
        }

        // Save newly generated slug in cache.
        $this->slug_cache[$type][] = $slug;

        return $slug;
    }

    public function prime_slug_cache($type, array $id_to_slug_map) {
        if ($type === 'movetopic') {
            $type = 'topic';
        } else if ($type === 'history') {
            $type = 'profile';
        }

        foreach ($id_to_slug_map as $id => $slug) {
            $id = (int) $id;
            if ($id > 0 && !empty($slug)) {
                $this->convert_id_to_slug_cache[$type.'-'.$id] = $slug;
            }
        }
    }

    public function prime_slugs_from_db($type, array $ids) {
        if (!$this->use_permalinks || empty($ids)) {
            return;
        }

        if ($type === 'movetopic') {
            $type = 'topic';
        } else if ($type === 'history') {
            $type = 'profile';
        }

        if (($type === 'topic' || $type === 'forum') && $this->asgarosforum->options['seo_url_mode_content'] === 'id') {
            return;
        }

        $missing = array();
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0 && empty($this->convert_id_to_slug_cache[$type.'-'.$id])) {
                $missing[$id] = $id;
            }
        }

        if (empty($missing)) {
            return;
        }

        $table = ($type === 'topic') ? $this->asgarosforum->tables->topics : (($type === 'forum') ? $this->asgarosforum->tables->forums : false);
        if (!$table) {
            return;
        }

        $rows = $this->asgarosforum->db->get_results("SELECT id, slug FROM {$table} WHERE id IN (".implode(',', $missing).');');
        foreach ($missing as $id) {
            $this->convert_id_to_slug_cache[$type.'-'.$id] = $id;
        }
        if (!empty($rows)) {
            foreach ($rows as $row) {
                if (!empty($row->slug)) {
                    $this->convert_id_to_slug_cache[$type.'-'.$row->id] = $row->slug;
                }
            }
        }
    }

    // Converts a slug to an id.
    private $convert_slug_to_id_cache = array();
    public function convert_slug_to_id($slug, $type) {
        // Rename certain types to prevent duplicate queries.
        switch ($type) {
            case 'movetopic':
                $type = 'topic';
                break;
            case 'history':
                $type = 'profile';
                break;
        }

        // Check cache first.
        if (empty($this->convert_slug_to_id_cache[$type.'-'.$slug])) {
            // Set false as a default value in case it does not belong to an element.
            $this->convert_slug_to_id_cache[$type.'-'.$slug] = false;

            // Now try to determine an id.
            switch ($type) {
                case 'topic':
                    $result = $this->asgarosforum->db->get_var($this->asgarosforum->db->prepare("SELECT id FROM {$this->asgarosforum->tables->topics} WHERE slug = %s;", $slug));

                    if ($result) {
                        $this->convert_slug_to_id_cache[$type.'-'.$slug]   = $result;
                        $this->convert_id_to_slug_cache[$type.'-'.$result] = $slug;
                    }

                    break;
                case 'forum':
                    $result = $this->asgarosforum->db->get_var($this->asgarosforum->db->prepare("SELECT id FROM {$this->asgarosforum->tables->forums} WHERE slug = %s;", $slug));

                    if ($result) {
                        $this->convert_slug_to_id_cache[$type.'-'.$slug]   = $result;
                        $this->convert_id_to_slug_cache[$type.'-'.$result] = $slug;
                    }

                    break;
                case 'profile':
                    $result = get_user_by('slug', $slug);

                    if ($result) {
                        $this->convert_slug_to_id_cache[$type.'-'.$slug]       = $result->ID;
                        $this->convert_id_to_slug_cache[$type.'-'.$result->ID] = $result->user_nicename;
                    }

                    break;
            }
        }

        return $this->convert_slug_to_id_cache[$type.'-'.$slug];
    }

    // Converts an id to a slug.
    private $convert_id_to_slug_cache = array();
    public function convert_id_to_slug($id, $type) {
        // Rename certain types to prevent duplicate queries.
        switch ($type) {
            case 'movetopic':
                $type = 'topic';
                break;
            case 'history':
                $type = 'profile';
                break;
        }

        // Check cache first.
        if (empty($this->convert_id_to_slug_cache[$type.'-'.$id])) {
            // Set the id as a default value in case we cant find a slug.
            $this->convert_id_to_slug_cache[$type.'-'.$id] = $id;

            // Now try to determine a slug.
            switch ($type) {
                case 'topic':
                    // Cancel if IDs should be used for content-URLs.
                    if ($this->asgarosforum->options['seo_url_mode_content'] === 'id') {
                        break;
                    }

                    $result = $this->asgarosforum->db->get_var('SELECT slug FROM '.$this->asgarosforum->tables->topics.' WHERE id = '.$id.';');

                    if ($result) {
                        $this->convert_id_to_slug_cache[$type.'-'.$id] = $result;
                    }

                    break;
                case 'forum':
                    // Cancel if IDs should be used for content-URLs.
                    if ($this->asgarosforum->options['seo_url_mode_content'] === 'id') {
                        break;
                    }

                    $result = $this->asgarosforum->db->get_var('SELECT slug FROM '.$this->asgarosforum->tables->forums.' WHERE id = '.$id.';');

                    if ($result) {
                        $this->convert_id_to_slug_cache[$type.'-'.$id] = $result;
                    }

                    break;
                case 'profile':
                    // Cancel if IDs should be used for profile-URLs.
                    if ($this->asgarosforum->options['seo_url_mode_profile'] === 'id') {
                        break;
                    }

                    $result = get_user_by('id', $id);

                    if ($result) {
                        $this->convert_id_to_slug_cache[$type.'-'.$id] = $result->user_nicename;
                    }

                    break;
            }
        }

        return $this->convert_id_to_slug_cache[$type.'-'.$id];
    }
}
