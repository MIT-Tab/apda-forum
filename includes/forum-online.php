<?php

if (!defined('ABSPATH')) {
    exit;
}

class AsgarosForumOnline {
    private $asgarosforum          = null;
    private $current_user_id       = null;
    private $current_time_stamp    = null;
    public $functionality_enabled  = false;
    private $interval_update       = false;
    private $interval_online       = false;
    private $online_users          = array();
    private $online_users_map      = array();
    private $online_guests         = array();
    private $online_guests_changed = false;

    public function __construct($asgarosForumObject) {
		$this->asgarosforum        = $asgarosForumObject;
        $this->interval_update     = (1 * MINUTE_IN_SECONDS);
        $this->interval_online     = (10 * MINUTE_IN_SECONDS);
        $this->functionality_enabled = $this->asgarosforum->options['show_who_is_online'];

        if (!did_action('init')) {
            add_action('init', array($this, 'initialize'));
        }
        add_action('clear_auth_cookie', array($this, 'delete_user_time_stamp'));
    }

    public function initialize() {
        $this->functionality_enabled = $this->asgarosforum->options['show_who_is_online'];
    }

    public function update_online_status() {
        if ($this->functionality_enabled) {
            // Set some initial data.
            $this->current_user_id    = get_current_user_id();
            $this->current_time_stamp = $this->asgarosforum->current_time();

            // Load list of online users.
            $this->load_online_users();

            // Do not mutate online timestamps, guest cookies, or options during speculative prefetch/prerender.
            if (method_exists($this->asgarosforum, 'is_speculative_request') && $this->asgarosforum->is_speculative_request()) {
                return;
            }

            $now_ts = strtotime($this->current_time_stamp);

            if ($this->current_user_id) {
                // Clean guest-counter data for logged-in user.
                if (isset($_COOKIE['asgarosforum_unique_id'])) {
                    $unique_id = sanitize_key($_COOKIE['asgarosforum_unique_id']);

                    // Delete cookie first.
                    unset($_COOKIE['asgarosforum_unique_id']);
                    setcookie('asgarosforum_unique_id', '', time() - 3600, COOKIEPATH, COOKIE_DOMAIN);

                    // Remove him from online-guests list.
                    if (isset($this->online_guests[$unique_id])) {
                        unset($this->online_guests[$unique_id]);
                        $this->online_guests_changed = true;
                    }
                }

                // Check if the online-flag exists. If not, set it.
                $user_online_flag = get_user_meta($this->current_user_id, 'asgarosforum_online', true);

                if (!$user_online_flag) {
                    update_user_meta($this->current_user_id, 'asgarosforum_online', true);
                }

                // Get the timestamp of the current user.
                $user_time_stamp = get_user_meta($this->current_user_id, 'asgarosforum_online_timestamp', true);
                $updated_ts      = false;

                // If there is no timestamp for that user or the update interval passed, create/update it.
                if (!$user_time_stamp || (($now_ts - strtotime($user_time_stamp)) > $this->interval_update)) {
                    update_user_meta($this->current_user_id, 'asgarosforum_online_timestamp', $this->current_time_stamp);
                    $updated_ts = true;
                }

                $uid = (int) $this->current_user_id;
                // Add the user to the online list when he is not already included.
                if (!isset($this->online_users_map[$uid])) {
                    $this->online_users[]         = $uid;
                    $this->online_users_map[$uid] = true;
                    $updated_ts                   = true;
                }

                if ($updated_ts && AsgarosForumCache::enabled()) {
                    $this->touch_cached_online_user($uid, $now_ts);
                }
            } else {
                $unique_id = uniqid();

                // For guests we need a cookie with a unique id first to ensure that we do not count him multiple times.
                if (!isset($_COOKIE['asgarosforum_unique_id'])) {
                    setcookie('asgarosforum_unique_id', $unique_id, 2147483647, COOKIEPATH, COOKIE_DOMAIN);
                } else {
                    $unique_id = sanitize_key($_COOKIE['asgarosforum_unique_id']);
                }

                // Add the user to the online list when he is not already included.
                if (!isset($this->online_guests[$unique_id]) || (($now_ts - strtotime($this->online_guests[$unique_id])) > $this->interval_update)) {
                    $this->online_guests[$unique_id] = $this->current_time_stamp;
                    $this->online_guests_changed     = true;
                }
            }

            // Clean up existing guests-entries.
            foreach ($this->online_guests as $key => $value) {
                if (($now_ts - strtotime($value)) > $this->interval_online) {
                    unset($this->online_guests[$key]);
                    $this->online_guests_changed = true;
                }
            }

            // Save guest-timestamps back into database without autoload bloat.
            if ($this->online_guests_changed) {
                update_option('asgarosforum_guests_timestamps', $this->online_guests, false);
            }
        }
    }

    private function touch_cached_online_user($uid, $now_ts) {
        $map = AsgarosForumCache::get_raw('online_map', $found);
        if (!$found || !is_array($map)) {
            $map = array();
            foreach ($this->online_users as $existing_uid) {
                $map[(int) $existing_uid] = $now_ts;
            }
        }
        $cutoff = $now_ts - $this->interval_online;
        foreach ($map as $k => $ts) {
            if ((int) $ts < $cutoff) {
                unset($map[$k]);
            }
        }
        $map[(int) $uid] = (int) $now_ts;
        AsgarosForumCache::set_raw('online_map', $map, $this->interval_online);
    }

    public function load_online_users() {
        $now_ts = strtotime($this->current_time_stamp);
        $cutoff = $now_ts - $this->interval_online;

        if (AsgarosForumCache::enabled()) {
            $cached_map = AsgarosForumCache::get_raw('online_map', $found);
            if ($found && is_array($cached_map)) {
                $active  = array();
                $pruned  = false;
                foreach ($cached_map as $uid => $ts) {
                    if ((int) $ts >= $cutoff) {
                        $active[(int) $uid] = (int) $ts;
                    } else {
                        $pruned = true;
                    }
                }
                if ($pruned) {
                    AsgarosForumCache::set_raw('online_map', $active, $this->interval_online);
                }
                $this->online_users     = array_keys($active);
                $this->online_users_map = array_fill_keys($this->online_users, true);

                $this->online_guests = get_option('asgarosforum_guests_timestamps', array());
                if (!is_array($this->online_guests)) {
                    $this->online_guests = array();
                }
                return;
            }
        }

        $minimum_check_time = date_i18n('Y-m-d H:i:s', $cutoff);

        // Fetch only currently online user IDs in a single SQL join instead of materializing all historical users.
        $sql = $this->asgarosforum->db->prepare(
            "SELECT t.user_id, MAX(t.meta_value) AS last_ts
             FROM {$this->asgarosforum->db->usermeta} AS t
             INNER JOIN {$this->asgarosforum->db->usermeta} AS f
               ON f.user_id = t.user_id AND f.meta_key = 'asgarosforum_online'
             INNER JOIN {$this->asgarosforum->db->users} AS u
               ON u.ID = t.user_id
             WHERE t.meta_key = 'asgarosforum_online_timestamp'
               AND t.meta_value >= %s
             GROUP BY t.user_id;",
            $minimum_check_time
        );

        $rows       = $this->asgarosforum->db->get_results($sql);
        $active_map = array();
        if (!empty($rows)) {
            foreach ($rows as $row) {
                $uid              = (int) $row->user_id;
                $ts               = strtotime($row->last_ts);
                $active_map[$uid] = $ts ? (int) $ts : (int) $now_ts;
            }
        }
        $this->online_users     = array_keys($active_map);
        $this->online_users_map = array_fill_keys($this->online_users, true);

        if (AsgarosForumCache::enabled()) {
            AsgarosForumCache::set_raw('online_map', $active_map, $this->interval_online);
        }

        // Get list of online guests.
        $this->online_guests = get_option('asgarosforum_guests_timestamps', array());
        if (!is_array($this->online_guests)) {
            $this->online_guests = array();
        }
    }

    public function render_statistics_element() {
        if ($this->functionality_enabled) {
            $counter = count($this->online_users) + count($this->online_guests);
            AsgarosForumStatistics::renderStatisticsElement(__('Online', 'asgaros-forum'), $counter, 'far fa-lightbulb');
        }
    }

    public function render_online_information() {
        if ($this->functionality_enabled) {
            $has_online_users        = !empty($this->online_users);
            $use_light               = !has_filter('asgarosforum_filter_username') && !has_filter('asgarosforum_filter_profile_link');
            $currently_online_users  = false;
            $currently_online_guests = (!empty($this->online_guests)) ? $this->online_guests : false;

            if ($has_online_users && $this->asgarosforum->options['statistics_show_online_usernames']) {
                if ($use_light) {
                    $this->asgarosforum->prime_username_users($this->online_users);
                } else {
                    $currently_online_users = get_users(array('include' => $this->online_users, 'count_total' => false));
                    if (!empty($currently_online_users)) {
                        $slugs = array();
                        foreach ($currently_online_users as $u) {
                            $slugs[$u->ID] = $u->user_nicename;
                        }
                        $this->asgarosforum->rewrite->prime_slug_cache('profile', $slugs);
                    }
                }
            }

            echo '<div id="statistics-online-users">';

            if ($this->asgarosforum->options['show_newest_member']) {
                $newest_user = false;
                if ($use_light) {
                    $newest_user = AsgarosForumCache::get('users', 'newest_member', $newest_found);
                    if (!$newest_found) {
                        $newest_user = $this->asgarosforum->db->get_row("SELECT ID, display_name, user_nicename FROM {$this->asgarosforum->db->users} ORDER BY ID DESC LIMIT 1;");
                        AsgarosForumCache::set('users', 'newest_member', $newest_user ? $newest_user : false, 600);
                    }
                    if ($newest_user) {
                        $this->asgarosforum->rewrite->prime_slug_cache('profile', array((int) $newest_user->ID => $newest_user->user_nicename));
                        if ($this->asgarosforum->options['highlight_admin']) {
                            $this->asgarosforum->permissions->preload_roles(array((int) $newest_user->ID));
                        }
                    }
                } else {
                    $newest_member = get_users(array(
						'orderby'     => 'ID',
						'order'       => 'DESC',
						'number'      => 1,
						'count_total' => false,
					));
                    if (!empty($newest_member)) {
                        $newest_user = $newest_member[0];
                        $this->asgarosforum->rewrite->prime_slug_cache('profile', array($newest_user->ID => $newest_user->user_nicename));
                    }
                }

                if ($newest_user) {
                    echo '<span class="online-users-icon fas fa-user"></span>';
                    echo esc_html__('Newest Member:', 'asgaros-forum').'&nbsp;<i>'.$this->asgarosforum->renderUsername($newest_user).'</i>';
                    echo '&nbsp;&middot;&nbsp;';
                }
            }

            echo '<span class="online-users-icon fas fa-users"></span>';

            if ($has_online_users || $currently_online_guests) {
                echo esc_html__('Currently Online:', 'asgaros-forum').'&nbsp;<i>';

                $loop_counter = 0;

                if ($has_online_users) {
					// Show the names of online users.
					if ($this->asgarosforum->options['statistics_show_online_usernames']) {
                        if ($use_light) {
                            foreach ($this->online_users as $online_uid) {
                                $rendered = $this->asgarosforum->getUsername($online_uid);
                                if (!$rendered) {
                                    continue;
                                }
                                ++$loop_counter;

                                if ($loop_counter > 1) {
                                    echo ', ';
                                }

                                echo $rendered;
                            }
                        } else if (!empty($currently_online_users)) {
                            foreach ($currently_online_users as $online_user) {
                                ++$loop_counter;

                                if ($loop_counter > 1) {
                                    echo ', ';
                                }

                                echo $this->asgarosforum->renderUsername($online_user);
                            }
                        }
					} else {
						++$loop_counter;

						$users_counter        = count($this->online_users);
						$users_counter_output = sprintf(_n('%s User', '%s Users', $users_counter, 'asgaros-forum'), number_format_i18n($users_counter));
						echo esc_html($users_counter_output);
					}
                }

                if ($currently_online_guests) {
                    ++$loop_counter;

                    if ($loop_counter > 1) {
                        echo ', ';
                    }

                    $guests_counter        = count($currently_online_guests);
                    $guests_counter_output = sprintf(_n('%s Guest', '%s Guests', $guests_counter, 'asgaros-forum'), number_format_i18n($guests_counter));
                    echo esc_html($guests_counter_output);
                }

                echo '</i>';
            } else {
                echo '<i>'.esc_html__('Currently nobody is online.', 'asgaros-forum').'</i>';
            }

            echo '</div>';
        }
    }

    public function is_user_online($user_id) {
        return ($this->functionality_enabled && isset($this->online_users_map[(int) $user_id]));
    }

    public function last_seen($user_id) {
        if ($this->is_user_online($user_id)) {
            return __('Currently online', 'asgaros-forum');
        } else {
            $user_time_stamp = get_user_meta($user_id, 'asgarosforum_online_timestamp', true);

            // Use registration date when there is no timestamp yet.
            if (!$user_time_stamp) {
                $user_data       = get_userdata($user_id);
                $user_time_stamp = $user_data->user_registered;
            }

            return sprintf(__('Seen %s ago', 'asgaros-forum'), human_time_diff(strtotime($user_time_stamp), current_time('timestamp')));
        }
    }

    public function delete_user_time_stamp() {
        $uid = get_current_user_id();
        delete_user_meta($uid, 'asgarosforum_online');
        if ($uid && AsgarosForumCache::enabled()) {
            $map = AsgarosForumCache::get_raw('online_map', $found);
            if ($found && is_array($map) && isset($map[(int) $uid])) {
                unset($map[(int) $uid]);
                AsgarosForumCache::set_raw('online_map', $map, $this->interval_online);
            }
        }
    }
}
