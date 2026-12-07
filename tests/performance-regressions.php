<?php
if (!defined('ABSPATH')) {
    exit;
}

global $wpdb, $asgarosforum;

// 1. Verify lazy subsystem access, REST route proxy, and spoiler shortcode proxy.
forum_assert(isset($asgarosforum->reactions) && isset($asgarosforum->mentioning) && isset($asgarosforum->unread) && isset($asgarosforum->polls), 'Lazy subsystems must report true for isset()');
$spoiler_html = do_shortcode('[spoiler title="Perf Check"]Hidden detail[/spoiler]');
forum_assert(strpos($spoiler_html, 'Hidden detail') !== false && strpos($spoiler_html, 'Perf Check') !== false, 'Spoiler shortcode proxy must render spoiler markup');

// 2. Verify create_unique_slug() collision handling.
$cat_term = wp_insert_term('Perf Regression Category', 'asgarosforum-category');
forum_assert(!is_wp_error($cat_term), 'Failed creating test category');
$perf_cat_id = (int) $cat_term['term_id'];
update_term_meta($perf_cat_id, 'category_access', 'everyone');
update_term_meta($perf_cat_id, 'order', 99);

$parent_forum_id = (int) $asgarosforum->content->insert_forum($perf_cat_id, 'Perf Parent Forum', 'Parent', 0, 'fas fa-comments', 1, 'normal');
$sub_forum_id    = (int) $asgarosforum->content->insert_forum($perf_cat_id, 'Perf Subforum', 'Child', $parent_forum_id, 'fas fa-comments', 2, 'normal');
forum_assert($parent_forum_id > 0 && $sub_forum_id > 0, 'Forums should be inserted and cache cleared');
forum_assert(count($asgarosforum->get_subforums($parent_forum_id)) === 1, 'Subforum cache must reflect newly inserted subforum');

$slug1 = $asgarosforum->rewrite->create_unique_slug('Collision Topic', $asgarosforum->tables->topics, 'topic');
$t1    = $asgarosforum->content->insert_topic($parent_forum_id, 'Collision Topic', 'Opening post 1', 1);
$t2    = $asgarosforum->content->insert_topic($parent_forum_id, 'Collision Topic', 'Opening post 2', 1);
$t3    = $asgarosforum->content->insert_topic($parent_forum_id, 'Collision Topic', 'Opening post 3', 1);
$slugs = $wpdb->get_col($wpdb->prepare("SELECT slug FROM {$asgarosforum->tables->topics} WHERE id IN (%d, %d, %d) ORDER BY id ASC;", $t1->topic_id, $t2->topic_id, $t3->topic_id));
forum_assert(count(array_unique($slugs)) === 3, 'Duplicate topic titles must receive distinct unique slugs');
forum_assert($slug1 === 'collision-topic' && strpos($slugs[2], 'collision-topic-') === 0, 'Unique slug suffixing must increment cleanly');

// 3. Verify prime_post_positions(), prime_lastpost_pages(), and get_post_link() across single & multi-page topics.
$orig_ppp = $asgarosforum->options['posts_per_page'];
$asgarosforum->options['posts_per_page'] = 10;
$multi_topic = $asgarosforum->content->insert_topic($parent_forum_id, 'Multi Page Perf Topic', 'Post 1', 1);
$multi_pids  = array((int) $multi_topic->post_id);
for ($i = 2; $i <= 25; $i++) {
    $multi_pids[] = (int) $asgarosforum->content->insert_post($multi_topic->topic_id, $parent_forum_id, 'Reply #'.$i, 1);
}
$single_topic = $asgarosforum->content->insert_topic($sub_forum_id, 'Single Page Subforum Topic', 'Subforum post 1', 1);
$single_p2    = (int) $asgarosforum->content->insert_post($single_topic->topic_id, $sub_forum_id, 'Subforum reply 2', 1);

$asgarosforum->rewrite->prime_post_positions(array(
    $multi_pids[0]  => $multi_topic->topic_id,
    $multi_pids[9]  => $multi_topic->topic_id,
    $multi_pids[10] => $multi_topic->topic_id,
    $multi_pids[20] => $multi_topic->topic_id,
    $single_p2      => $single_topic->topic_id,
));

$link_p1  = $asgarosforum->rewrite->get_post_link($multi_pids[0], $multi_topic->topic_id);
$link_p10 = $asgarosforum->rewrite->get_post_link($multi_pids[9], $multi_topic->topic_id);
$link_p11 = $asgarosforum->rewrite->get_post_link($multi_pids[10], $multi_topic->topic_id);
$link_p21 = $asgarosforum->rewrite->get_post_link($multi_pids[20], $multi_topic->topic_id);
$link_sp2 = $asgarosforum->rewrite->get_post_link($single_p2, $single_topic->topic_id);

forum_assert(strpos($link_p1, 'part=') === false, 'Post 1 must be on page 1 (no part param)');
forum_assert(strpos($link_p10, 'part=') === false, 'Post 10 (with ppp=10) must be on page 1');
forum_assert(strpos($link_p11, 'part=2') !== false, 'Post 11 (with ppp=10) must be on page 2');
forum_assert(strpos($link_p21, 'part=3') !== false, 'Post 21 (with ppp=10) must be on page 3');
forum_assert(strpos($link_sp2, 'part=') === false, 'Single-page topic post must be on page 1');
$asgarosforum->options['posts_per_page'] = $orig_ppp;

// 4. Verify permissions role cache invalidation and get_role_counts().
$u_mod = wp_create_user('perf_mod_user', 'password', 'perf_mod@example.test');
$u_ban = wp_create_user('perf_ban_user', 'password', 'perf_ban@example.test');
forum_assert(!$asgarosforum->permissions->isModerator($u_mod), 'Fresh user should not be moderator');
update_user_meta($u_mod, 'asgarosforum_role', 'moderator');
forum_assert($asgarosforum->permissions->isModerator($u_mod), 'Role cache must invalidate immediately on update_user_meta');
update_user_meta($u_ban, 'asgarosforum_role', 'banned');
forum_assert($asgarosforum->permissions->isBanned($u_ban), 'Banned role cache must invalidate immediately');
$role_counts = $asgarosforum->permissions->get_role_counts();
forum_assert($role_counts['moderator'] >= 1 && $role_counts['banned'] >= 1 && $role_counts['administrator'] >= 1, 'get_role_counts() must accurately count each role');

// 5. Verify AsgarosForumUserGroups caching, preloading, and invalidation.
$ug_cat = wp_insert_term('Perf UG Cat', 'asgarosforum-usergroup');
$ug_1   = wp_insert_term('Perf Group Alpha', 'asgarosforum-usergroup', array('parent' => $ug_cat['term_id']));
forum_assert(!is_wp_error($ug_1), 'Failed creating test usergroup');
forum_assert(empty(AsgarosForumUserGroups::getUserGroupsOfUser($u_mod)), 'User starts with no usergroups');
wp_set_object_terms($u_mod, array((int) $ug_1['term_id']), 'asgarosforum-usergroup');
$u_groups = AsgarosForumUserGroups::getUserGroupsOfUser($u_mod);
forum_assert(count($u_groups) === 1 && (int) $u_groups[0]->term_id === (int) $ug_1['term_id'], 'Usergroups cache must invalidate on wp_set_object_terms');
AsgarosForumUserGroups::preload_user_groups(array($u_mod, $u_ban));
forum_assert(empty(AsgarosForumUserGroups::getUserGroupsOfUser($u_ban)), 'Preloaded empty usergroup membership must return empty array');
$ug_counts = AsgarosForumUserGroups::countUsersOfAllUserGroups();
forum_assert(isset($ug_counts[(int) $ug_1['term_id']]) && (int) $ug_counts[(int) $ug_1['term_id']] === 1, 'countUsersOfAllUserGroups() must return exact count');

// 6. Verify online user detection (active vs stale vs logged out).
$now_mysql = $asgarosforum->current_time();
$old_mysql = date('Y-m-d H:i:s', strtotime($now_mysql) - 3600);
update_user_meta($u_mod, 'asgarosforum_online', true);
update_user_meta($u_mod, 'asgarosforum_online_timestamp', $now_mysql);
update_user_meta($u_ban, 'asgarosforum_online', true);
update_user_meta($u_ban, 'asgarosforum_online_timestamp', $old_mysql);
$asgarosforum->online->functionality_enabled = true;
$asgarosforum->online->update_online_status();
forum_assert($asgarosforum->online->is_user_online($u_mod), 'Recently active user must be detected as online');
forum_assert(!$asgarosforum->online->is_user_online($u_ban), 'Stale user (>10m ago) must not be detected as online');

// 7. Verify post history counting and fetching (including private forum exclusion for non-moderators).
$u_hist = wp_create_user('perf_hist_user', 'password', 'perf_hist@example.test');
$asgarosforum->content->insert_post($single_topic->topic_id, $sub_forum_id, 'History post 1', $u_hist);
$asgarosforum->content->insert_post($single_topic->topic_id, $sub_forum_id, 'History post 2', $u_hist);
wp_set_current_user(1);
forum_assert((int) $asgarosforum->profile->count_post_history_by_user($u_hist) === 2, 'count_post_history_by_user must match exact count');
$hist_rows = $asgarosforum->profile->get_post_history_by_user($u_hist, 0, 10);
forum_assert(count($hist_rows) === 2 && !empty($hist_rows[0]->topic_slug), 'get_post_history_by_user must return rows with topic_slug');

// 8. Verify memberslist SQL pagination and sorting.
$asgarosforum->current_page = 0;
$asgarosforum->memberslist->load_members();
forum_assert(!empty($asgarosforum->memberslist->memberslist) && (int) $asgarosforum->memberslist->members_total >= 4, 'SQL-paginated memberslist must return members and accurate total');
forum_assert($asgarosforum->memberslist->memberslist[0]->forum_posts >= $asgarosforum->memberslist->memberslist[count($asgarosforum->memberslist->memberslist) - 1]->forum_posts, 'Memberslist must be ordered by forum_posts DESC');

// 9. Verify polls (get_poll, has_voted, prime_has_poll) including multi-option distinct participant counting.
$wpdb->insert($asgarosforum->tables->polls, array('id' => $multi_topic->topic_id, 'title' => 'Perf Poll', 'multiple' => 1));
$wpdb->insert($asgarosforum->tables->polls_options, array('poll_id' => $multi_topic->topic_id, 'title' => 'Option A'));
$opt_a = (int) $wpdb->insert_id;
$wpdb->insert($asgarosforum->tables->polls_options, array('poll_id' => $multi_topic->topic_id, 'title' => 'Option B'));
$opt_b = (int) $wpdb->insert_id;
$wpdb->insert($asgarosforum->tables->polls_votes, array('poll_id' => $multi_topic->topic_id, 'option_id' => $opt_a, 'user_id' => 1));
$wpdb->insert($asgarosforum->tables->polls_votes, array('poll_id' => $multi_topic->topic_id, 'option_id' => $opt_b, 'user_id' => 1));
$wpdb->insert($asgarosforum->tables->polls_votes, array('poll_id' => $multi_topic->topic_id, 'option_id' => $opt_a, 'user_id' => $u_mod));

$asgarosforum->polls->prime_has_poll(array($multi_topic->topic_id, $single_topic->topic_id));
forum_assert($asgarosforum->polls->has_poll($multi_topic->topic_id) === true, 'Topic with poll must report has_poll = true');
forum_assert($asgarosforum->polls->has_poll($single_topic->topic_id) === false, 'Topic without poll must report has_poll = false');
$poll = $asgarosforum->polls->get_poll($multi_topic->topic_id);
forum_assert($poll && (int) $poll->total_votes === 3 && (int) $poll->total_participants === 2, 'Poll must sum total_votes=3 and count distinct participants=2');
forum_assert((int) $poll->options[$opt_a]->votes === 2 && (int) $poll->options[$opt_b]->votes === 1, 'Poll option vote counts must match');
forum_assert($asgarosforum->polls->has_voted(1, $multi_topic->topic_id) === true, 'Voter must report has_voted = true');
forum_assert($asgarosforum->polls->has_voted($u_hist, $multi_topic->topic_id) === false, 'Non-voter must report has_voted = false');

// 10. Verify upload header-only image detection (PNG renders <img>, TXT renders plain <a>).
$asgarosforum->options['uploads_show_thumbnails'] = true;
$upload_dir  = wp_upload_dir();
$up_post_dir = trailingslashit($upload_dir['basedir']).'asgarosforum/'.$multi_topic->post_id.'/';
wp_mkdir_p($up_post_dir);
$tiny_png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
file_put_contents($up_post_dir.'sample.png', $tiny_png);
file_put_contents($up_post_dir.'notes.txt', 'plain text attachment');
$uploads_html = $asgarosforum->uploads->show_uploaded_files($multi_topic->post_id, serialize(array('sample.png', 'notes.txt')));
forum_assert(strpos($uploads_html, '<img class="resize"') !== false && strpos($uploads_html, 'sample.png') !== false, 'Valid PNG attachment must render <img> thumbnail');
forum_assert(strpos($uploads_html, '>notes.txt</a>') !== false, 'Non-image attachment must render plain anchor link');
@unlink($up_post_dir.'sample.png');
@unlink($up_post_dir.'notes.txt');
@rmdir($up_post_dir);

// 11. Verify scoped subforum stats + unread map + O(1) query ceiling on topic list priming.
$wpdb->update($asgarosforum->tables->topics, array('sticky' => 1), array('id' => $t1->topic_id));
$asgarosforum->prime_forum_stats_for_ids(array($sub_forum_id));
forum_assert($asgarosforum->get_forum_topic_counter($sub_forum_id) === 1, 'Scoped subforum topic counter must match exact topic count');
forum_assert($asgarosforum->get_forum_post_counter($sub_forum_id) === 4, 'Scoped subforum post counter must match exact post count');
$asgarosforum->unread->prepare_unread_status();
$asgarosforum->unread->prime_forum_unread_status(array($sub_forum_id));
forum_assert($asgarosforum->unread->get_forum_unread_status($sub_forum_id) === 'unread', 'Subforum with post from another user must be unread');

$q_before      = (int) $wpdb->num_queries;
$sticky_topics = $asgarosforum->content->get_sticky_topics($parent_forum_id);
$normal_topics = $asgarosforum->content->get_topics($parent_forum_id, 0, 20);
$asgarosforum->prime_topic_list_caches(array_merge((array) $sticky_topics, (array) $normal_topics));
$q_delta       = (int) $wpdb->num_queries - $q_before;
forum_assert(count($sticky_topics) === 1 && count($normal_topics) === 3, 'Sticky and normal topics queries must return exact topic counts');
forum_assert($q_delta <= 12, 'Forum topic list + cache priming must stay bounded (got '.$q_delta.' queries)');

// 12. Verify batched delete_topic() removes posts, reactions, reports, and polls cleanly.
$wpdb->insert($asgarosforum->tables->reactions, array('post_id' => $multi_pids[0], 'user_id' => 1, 'reaction' => 'up'));
$wpdb->insert($asgarosforum->tables->reports, array('post_id' => $multi_pids[0], 'reporter_id' => $u_mod));
$asgarosforum->delete_topic($multi_topic->topic_id, true);
forum_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$asgarosforum->tables->posts} WHERE parent_id = %d;", $multi_topic->topic_id)) === 0, 'Batched delete_topic must delete all posts');
forum_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$asgarosforum->tables->reactions} WHERE post_id = %d;", $multi_pids[0])) === 0, 'Batched delete_topic must delete reactions');
forum_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$asgarosforum->tables->reports} WHERE post_id = %d;", $multi_pids[0])) === 0, 'Batched delete_topic must delete reports');
forum_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$asgarosforum->tables->polls} WHERE id = %d;", $multi_topic->topic_id)) === 0, 'Batched delete_topic must delete polls');

// 13. Verify hot-path-safe generation-versioned object cache + synchronous write invalidation.
$enable_cache_cb = '__return_true';
add_filter('asgarosforum_enable_object_cache', $enable_cache_cb);
AsgarosForumCache::reset_local_state();
$asgarosforum->clear_content_caches();

$stats_before = AsgarosForumStatistics::getData();
$q_before_hit = (int) $wpdb->num_queries;
$stats_hit    = AsgarosForumStatistics::getData();
$q_after_hit  = (int) $wpdb->num_queries;
forum_assert($q_after_hit === $q_before_hit, 'Cached AsgarosForumStatistics::getData() must run 0 SQL queries on hit (ran '.($q_after_hit - $q_before_hit).')');
forum_assert((int) $stats_hit->posts === (int) $stats_before->posts, 'Cached statistics post count must match');

$cache_post_id = (int) $asgarosforum->content->insert_post($single_topic->topic_id, $sub_forum_id, 'Cache invalidation post', $u_hist);
$stats_after   = AsgarosForumStatistics::getData();
forum_assert((int) $stats_after->posts === ((int) $stats_before->posts + 1), 'insert_post() must synchronously invalidate cached post count');

$users_before  = (int) $asgarosforum->count_users();
$u_cache_user  = wp_create_user('perf_cache_user', 'password', 'perf_cache@example.test');
$users_after   = (int) $asgarosforum->count_users();
forum_assert($users_after === ($users_before + 1), 'user_register must synchronously invalidate cached count_users()');

// Verify O(1) online_map cache hit and logout removal.
$asgarosforum->online->load_online_users();
$q_online_before = (int) $wpdb->num_queries;
$asgarosforum->online->load_online_users();
$q_online_after  = (int) $wpdb->num_queries;
forum_assert($q_online_after === $q_online_before, 'Cached load_online_users() must run 0 SQL queries on hit');

remove_filter('asgarosforum_enable_object_cache', $enable_cache_cb);

// 14. Verify two-phase memberslist pagination matches full ordering across active & zero-post pages.
$orig_mpp = $asgarosforum->options['members_per_page'];
$asgarosforum->options['members_per_page'] = 2;
$paged_ids = array();
$total_pages_checked = 0;
for ($p = 0; $p < 5; $p++) {
    $asgarosforum->current_page = $p;
    $asgarosforum->memberslist->load_members();
    if (empty($asgarosforum->memberslist->memberslist)) {
        break;
    }
    $total_pages_checked++;
    foreach ($asgarosforum->memberslist->memberslist as $row) {
        $paged_ids[] = (int) $row->ID;
    }
}
$all_members = $asgarosforum->memberslist->get_members();
$expected_ids = array();
foreach (array_slice($all_members, 0, count($paged_ids)) as $row) {
    $expected_ids[] = (int) $row->ID;
}
forum_assert($total_pages_checked >= 2 && $paged_ids === $expected_ids, 'Two-phase memberslist pagination must match exact ordering across active and zero-post pages');
$asgarosforum->options['members_per_page'] = $orig_mpp;
$asgarosforum->current_page = 0;

// 15. Verify Sec-Purpose speculative request guard + post-activation topic-visit beacon.
$orig_sec_purpose = isset($_SERVER['HTTP_SEC_PURPOSE']) ? $_SERVER['HTTP_SEC_PURPOSE'] : null;
$_SERVER['HTTP_SEC_PURPOSE'] = 'prefetch;prerender';
forum_assert($asgarosforum->is_speculative_request() === true, 'Sec-Purpose prefetch;prerender must be detected as speculative');

wp_set_current_user($u_mod);
delete_user_meta($u_mod, 'asgarosforum_unread_exclude');
update_user_meta($u_mod, 'asgarosforum_unread_cleared', '2000-01-01 00:00:00');
$views_before = (int) $wpdb->get_var($wpdb->prepare("SELECT views FROM {$asgarosforum->tables->topics} WHERE id = %d;", $single_topic->topic_id));
$asgarosforum->current_topic = $single_topic->topic_id;
$asgarosforum->current_view  = 'topic';
$asgarosforum->incrementTopicViews();
$asgarosforum->unread->prepare_unread_status();
$asgarosforum->unread->mark_topic_read();
$views_after_spec = (int) $wpdb->get_var($wpdb->prepare("SELECT views FROM {$asgarosforum->tables->topics} WHERE id = %d;", $single_topic->topic_id));
$excl_after_spec  = get_user_meta($u_mod, 'asgarosforum_unread_exclude', true);
forum_assert($views_after_spec === $views_before, 'Speculative request must NOT increment topic views');
forum_assert(empty($excl_after_spec[$single_topic->topic_id]), 'Speculative request must NOT mark topic read');

if ($orig_sec_purpose === null) {
    unset($_SERVER['HTTP_SEC_PURPOSE']);
} else {
    $_SERVER['HTTP_SEC_PURPOSE'] = $orig_sec_purpose;
}
forum_assert($asgarosforum->is_speculative_request() === false, 'Normal request must not be detected as speculative');

$visit_res = $asgarosforum->topic_visit_callback(array('topic_id' => $single_topic->topic_id));
forum_assert($visit_res instanceof WP_REST_Response && $visit_res->get_status() === 200 && !empty($visit_res->get_data()['status']), 'topic-visit beacon must succeed for accessible topic');
$views_after_beacon = (int) $wpdb->get_var($wpdb->prepare("SELECT views FROM {$asgarosforum->tables->topics} WHERE id = %d;", $single_topic->topic_id));
$excl_after_beacon  = get_user_meta($u_mod, 'asgarosforum_unread_exclude', true);
forum_assert($views_after_beacon === ($views_before + 1), 'topic-visit beacon must increment topic views once');
forum_assert(!empty($excl_after_beacon[$single_topic->topic_id]), 'topic-visit beacon must mark topic read for logged-in user');
wp_set_current_user(1);

// 16. Verify Speculation Rules exclusions, deferred zero-dependency JS, and inline SVG CSS icons.
$spec_cfg  = $asgarosforum->get_speculation_rules_config();
$spec_json = wp_json_encode($spec_cfg);
forum_assert(!empty($spec_cfg['prefetch'][0]['eagerness']) && $spec_cfg['prefetch'][0]['eagerness'] === 'moderate', 'Speculation rules must use moderate hover prefetch');
forum_assert(!empty($spec_cfg['prerender'][0]['eagerness']) && $spec_cfg['prerender'][0]['eagerness'] === 'conservative', 'Speculation rules must use conservative pointerdown prerender');
forum_assert(strpos($spec_json, '*_wpnonce=*') !== false && strpos($spec_json, '*delete_topic=*') !== false && strpos($spec_json, '*addpost*') !== false, 'Speculation rules must exclude nonce, mutation, and editor routes');

$asgarosforum->executePlugin = true;
$asgarosforum->current_view  = 'topic';
forum_assert($asgarosforum->is_editor_view() === false, 'Topic read view must not be treated as editor view by default');
$asgarosforum->enqueue_css_js();
$wp_scripts = wp_scripts();
forum_assert(isset($wp_scripts->registered['asgarosforum-js']) && $wp_scripts->registered['asgarosforum-js']->deps === array(), 'asgarosforum-js must have zero script dependencies');
forum_assert(($wp_scripts->get_data('asgarosforum-js', 'strategy') === 'defer'), 'asgarosforum-js must use defer strategy');
forum_assert(!wp_script_is('wp-api', 'enqueued'), 'wp-api/Backbone/Underscore must not be enqueued on forum read views');
$inline_css = $asgarosforum->get_inline_forum_css();
forum_assert(strpos($inline_css, '.fa-thumbs-up') !== false && strpos($inline_css, '.fa-thumbs-down') !== false && strpos($inline_css, 'data:image/svg+xml') !== false, 'Inline critical CSS must bundle SVG icon sheet');
$asgarosforum->current_view = 'topic';
$_GET['reply'] = '1';
forum_assert($asgarosforum->is_editor_view() === true, 'topic?reply=1 must be treated as editor view');
unset($_GET['reply']);
$asgarosforum->current_view = 'addpost';
forum_assert($asgarosforum->is_editor_view() === true, 'addpost view must be treated as editor view');
$asgarosforum->executePlugin = false;

// 17. Verify forum-fast-boot.php MU-plugin route gating and allowlist filtering.
$fast_boot_path = dirname(__DIR__).'/scripts/deploy/forum-fast-boot.php';
if (is_file($fast_boot_path)) {
    require_once $fast_boot_path;
    forum_assert(apda_forum_fast_boot_should_strip('GET', '/forum/', false) === true, 'GET /forum/ should strip unrelated plugins');
    forum_assert(apda_forum_fast_boot_should_strip('GET', '/forum/topic/hot-thread/?part=2', false) === true, 'GET /forum/topic/... should strip unrelated plugins');
    forum_assert(apda_forum_fast_boot_should_strip('POST', '/forum/topic/hot-thread/', false) === false, 'POST requests must never strip plugins');
    forum_assert(apda_forum_fast_boot_should_strip('GET', '/forum/topic/hot-thread/?delete_topic=1&_wpnonce=abc', false) === false, 'Nonce/mutating GETs must never strip plugins');
    forum_assert(apda_forum_fast_boot_should_strip('GET', '/forum/addpost/1/', false) === false, 'Editor views must never strip plugins');
    forum_assert(apda_forum_fast_boot_should_strip('GET', '/wp-admin/index.php', false) === false, 'wp-admin must never strip plugins');
    forum_assert(apda_forum_fast_boot_should_strip('GET', '/forum/', true) === false, 'CLI requests must never strip plugins');
    $filtered_plugins = apda_forum_fast_boot_filter_plugins(array(
        'asgaros-forum/asgaros-forum.php',
        'restrict-content-by-role/restrict-content-by-role.php',
        'custom-css-js/custom-css-js.php',
        'page-links-to/page-links-to.php',
        'mailpoet/mailpoet.php',
        'wp-polls/wp-polls.php',
        'akismet/akismet.php',
        'redis-cache/redis-cache.php',
    ));
    forum_assert($filtered_plugins === array(
        'asgaros-forum/asgaros-forum.php',
        'restrict-content-by-role/restrict-content-by-role.php',
        'custom-css-js/custom-css-js.php',
        'page-links-to/page-links-to.php',
        'redis-cache/redis-cache.php',
    ), 'Fast-boot allowlist must keep forum/auth/cache/nav plugins and drop unrelated plugins');
}

// 18. Verify get_topics() & get_sticky_topics() object caching on hot pages and synchronous invalidation on writes.
add_filter('asgarosforum_enable_object_cache', $enable_cache_cb);
$asgarosforum->clear_content_caches();
$topics_cold = $asgarosforum->content->get_topics($parent_forum_id, 0, 20);
$q_before_topics_warm = $wpdb->num_queries;
$topics_warm = $asgarosforum->content->get_topics($parent_forum_id, 0, 20);
forum_assert($wpdb->num_queries === $q_before_topics_warm, 'Warm get_topics() on hot page 0 must hit object cache with zero DB queries');
forum_assert(count($topics_warm) === count($topics_cold), 'Cached get_topics() must match uncached row count');

$sticky_cold = $asgarosforum->content->get_sticky_topics($parent_forum_id);
$q_before_sticky_warm = $wpdb->num_queries;
$sticky_warm = $asgarosforum->content->get_sticky_topics($parent_forum_id);
forum_assert($wpdb->num_queries === $q_before_sticky_warm, 'Warm get_sticky_topics() must hit object cache with zero DB queries');
forum_assert(count($sticky_warm) === count($sticky_cold), 'Cached get_sticky_topics() must match uncached row count');

// Cold deep pages (> page 5) should bypass object cache so rare deep pagination stays uncached.
$asgarosforum->content->get_topics($parent_forum_id, 200, 20);
$q_before_deep = $wpdb->num_queries;
$asgarosforum->content->get_topics($parent_forum_id, 200, 20);
forum_assert($wpdb->num_queries > $q_before_deep, 'Deep topic pages beyond page 5 must bypass object cache');

// Writing a new topic must synchronously invalidate cached topic lists.
$t_live_write = $asgarosforum->content->insert_topic($parent_forum_id, 'Live Cache Invalidation Topic', 'Fresh post body', 1);
$topics_after_write = $asgarosforum->content->get_topics($parent_forum_id, 0, 20);
$found_new_topic = false;
foreach ($topics_after_write as $tr) {
    if ((int) $tr->id === (int) $t_live_write->topic_id) {
        $found_new_topic = true;
        break;
    }
}
forum_assert($found_new_topic, 'New topic must appear immediately in get_topics() after insert_topic()');
$asgarosforum->delete_topic($t_live_write->topic_id, true);
remove_filter('asgarosforum_enable_object_cache', $enable_cache_cb);

// 19. Verify X-AF-Prefetch speculative safety and slim JSON partial payload builder.
$orig_af_prefetch = isset($_SERVER['HTTP_X_AF_PREFETCH']) ? $_SERVER['HTTP_X_AF_PREFETCH'] : null;
$orig_af_partial  = isset($_SERVER['HTTP_X_AF_PARTIAL']) ? $_SERVER['HTTP_X_AF_PARTIAL'] : null;
$orig_req_method  = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : null;

$_SERVER['HTTP_X_AF_PREFETCH'] = '1';
forum_assert($asgarosforum->is_speculative_request() === true, 'X-AF-Prefetch: 1 must be detected as speculative');

$_SERVER['REQUEST_METHOD']    = 'GET';
$_SERVER['HTTP_X_AF_PARTIAL'] = '1';
$asgarosforum->executePlugin  = true;
$asgarosforum->current_view   = 'topic';
$asgarosforum->current_topic  = $single_topic->topic_id;
$asgarosforum->current_forum  = $sub_forum_id;
$asgarosforum->error          = false;
forum_assert($asgarosforum->is_partial_request() === true, 'GET read view with X-AF-Partial: 1 must be treated as partial request');

$views_before_pjax_prefetch = (int) $wpdb->get_var($wpdb->prepare("SELECT views FROM {$asgarosforum->tables->topics} WHERE id = %d;", $single_topic->topic_id));
$partial_payload = $asgarosforum->build_partial_payload();
$views_after_pjax_prefetch = (int) $wpdb->get_var($wpdb->prepare("SELECT views FROM {$asgarosforum->tables->topics} WHERE id = %d;", $single_topic->topic_id));
forum_assert(!empty($partial_payload['ok']) && $partial_payload['view'] === 'topic' && (int) $partial_payload['topicId'] === (int) $single_topic->topic_id, 'Partial payload must include ok, view, and topicId');
forum_assert(strpos($partial_payload['html'], 'id="af-wrapper"') !== false && strpos($partial_payload['html'], 'data-speculative-topic-id="'.$single_topic->topic_id.'"') !== false, 'Speculative partial HTML must include #af-wrapper and data-speculative-topic-id');
forum_assert($views_after_pjax_prefetch === $views_before_pjax_prefetch, 'X-AF-Prefetch partial render must not increment topic views');

$_GET['reply'] = '1';
forum_assert($asgarosforum->is_partial_request() === false, 'Editor view (?reply=1) must never be served as partial response');
unset($_GET['reply']);

$_SERVER['REQUEST_METHOD'] = 'POST';
forum_assert($asgarosforum->is_partial_request() === false, 'POST request must never be served as partial response');

if ($orig_af_prefetch === null) { unset($_SERVER['HTTP_X_AF_PREFETCH']); } else { $_SERVER['HTTP_X_AF_PREFETCH'] = $orig_af_prefetch; }
if ($orig_af_partial === null) { unset($_SERVER['HTTP_X_AF_PARTIAL']); } else { $_SERVER['HTTP_X_AF_PARTIAL'] = $orig_af_partial; }
if ($orig_req_method === null) { unset($_SERVER['REQUEST_METHOD']); } else { $_SERVER['REQUEST_METHOD'] = $orig_req_method; }
$asgarosforum->executePlugin = false;

// 20. Verify Overview cached topic-latest unread map (0 SQL on warm cache, self-authored latest-post edge case, immediate write invalidation).
add_filter('asgarosforum_enable_object_cache', $enable_cache_cb);
$asgarosforum->clear_content_caches();
wp_set_current_user($u_mod);
delete_user_meta($u_mod, 'asgarosforum_unread_exclude');
update_user_meta($u_mod, 'asgarosforum_unread_cleared', '2000-01-01 00:00:00');
$asgarosforum->unread->excluded_items = array();
$asgarosforum->unread->prepare_unread_status();

// Cold prime of topic_latest_by_forum.
$status_cold = $asgarosforum->unread->get_forum_unread_status($sub_forum_id);
forum_assert($status_cold === 'unread', 'Forum with unread topic by another author must be unread');

// Fresh unread check on warm Redis cache must take 0 SQL queries.
$asgarosforum->unread->clear_request_caches();
$q_before_unread_warm = $wpdb->num_queries;
$status_warm = $asgarosforum->unread->get_forum_unread_status($sub_forum_id);
forum_assert($status_warm === 'unread', 'Warm cached unread status must remain unread');
forum_assert($wpdb->num_queries === $q_before_unread_warm, 'Warm cached forum unread check must run 0 SQL queries');

// Edge case: user $u_mod writes the latest post on top of an unread post by user 1 without having read the topic -> must still be unread!
$asgarosforum->content->insert_post($single_topic->topic_id, $sub_forum_id, 'Self authored trailing reply', $u_mod);
$asgarosforum->unread->clear_request_caches();
forum_assert($asgarosforum->unread->get_forum_unread_status($sub_forum_id) === 'unread', 'Forum with earlier unread post by another author under self-authored latest post must still be unread');

// Mark topic read -> forum flips to read; then another user replies -> immediately flips back to unread.
$asgarosforum->unread->mark_topic_read_by_id($single_topic->topic_id);
forum_assert($asgarosforum->unread->get_forum_unread_status($sub_forum_id) === 'read', 'Forum must flip to read once its only topic is marked read');
$asgarosforum->content->insert_post($single_topic->topic_id, $sub_forum_id, 'New reply from admin', 1);
forum_assert($asgarosforum->unread->get_forum_unread_status($sub_forum_id) === 'unread', 'New post by another user must synchronously invalidate cached unread map');

wp_set_current_user(1);
remove_filter('asgarosforum_enable_object_cache', $enable_cache_cb);

// 21. Verify AsgarosForumEdgeCache + pre-WordPress apda-fast-partial.php security, invalidation, and speculative gating.
$fast_partial_path = dirname(__DIR__).'/scripts/deploy/apda-fast-partial.php';
if (is_file($fast_partial_path)) {
    if (!defined('APDA_FAST_PARTIAL_TEST')) {
        define('APDA_FAST_PARTIAL_TEST', true);
    }
    require_once $fast_partial_path;

    $mock_redis = new class {
        public $store = array();
        public function get($k) { return array_key_exists($k, $this->store) ? $this->store[$k] : false; }
        public function mget($keys) {
            $out = array();
            foreach ($keys as $k) { $out[] = array_key_exists($k, $this->store) ? $this->store[$k] : false; }
            return $out;
        }
        public function setex($k, $ttl, $v) { $this->store[$k] = $v; return true; }
        public function incr($k) {
            $this->store[$k] = isset($this->store[$k]) ? ((int) $this->store[$k] + 1) : 2;
            return $this->store[$k];
        }
        public function del($k) { unset($this->store[$k]); return 1; }
    };

    AsgarosForumEdgeCache::set_client_for_test($mock_redis);
    $valid_cookie   = 'testuser|'.(time() + 3600).'|tok123|hmac456';
    $expired_cookie = 'testuser|'.(time() - 60).'|tok123|hmac456';
    $cookie_name    = defined('LOGGED_IN_COOKIE') ? LOGGED_IN_COOKIE : 'wordpress_logged_in_test';
    $orig_cookie    = isset($_COOKIE[$cookie_name]) ? $_COOKIE[$cookie_name] : null;
    $_COOKIE[$cookie_name] = $valid_cookie;

    $overview_json = wp_json_encode(array('ok' => true, 'view' => 'overview', 'topicId' => 0, 'title' => 'Forum', 'html' => '<div id="af-wrapper">OV</div>'));
    $topic_json    = wp_json_encode(array('ok' => true, 'view' => 'topic', 'topicId' => 42, 'title' => 'T42', 'html' => '<div id="af-wrapper" data-speculative-topic-id="42">T</div>'));

    forum_assert(AsgarosForumEdgeCache::store_partial($u_mod, 'overview', '/forum/', false, $overview_json, '/forum') === true, 'Edge cache must store overview partial');
    forum_assert(AsgarosForumEdgeCache::store_partial($u_mod, 'topic', '/forum/topic/42/', false, $topic_json, '/forum') === false, 'Non-speculative topic partial must never be stored in edge cache');
    forum_assert(AsgarosForumEdgeCache::store_partial($u_mod, 'topic', '/forum/topic/42/', true, $topic_json, '/forum') === true, 'Speculative topic partial must be stored in edge cache');

    // Canonical hit on /forum (without trailing slash) matches /forum/ stored key.
    $hit_ov = apda_fast_partial_try_serve(
        array('REQUEST_METHOD' => 'GET', 'HTTP_X_AF_PARTIAL' => '1', 'REQUEST_URI' => '/forum'),
        array($cookie_name => $valid_cookie),
        $mock_redis,
        '/forum',
        ''
    );
    forum_assert(!empty($hit_ov['hit']) && $hit_ov['json'] === $overview_json, 'Fast partial edge must serve cached overview on /forum and /forum/');

    // Speculative topic hit requires X-AF-Prefetch: 1; direct click must miss so views/read are recorded.
    $miss_topic_direct = apda_fast_partial_try_serve(
        array('REQUEST_METHOD' => 'GET', 'HTTP_X_AF_PARTIAL' => '1', 'REQUEST_URI' => '/forum/topic/42/'),
        array($cookie_name => $valid_cookie),
        $mock_redis,
        '/forum',
        ''
    );
    forum_assert(empty($miss_topic_direct['hit']), 'Non-prefetch topic click must miss edge cache so visit is recorded');

    $hit_topic_spec = apda_fast_partial_try_serve(
        array('REQUEST_METHOD' => 'GET', 'HTTP_X_AF_PARTIAL' => '1', 'HTTP_X_AF_PREFETCH' => '1', 'REQUEST_URI' => '/forum/topic/42/'),
        array($cookie_name => $valid_cookie),
        $mock_redis,
        '/forum',
        ''
    );
    forum_assert(!empty($hit_topic_spec['hit']) && $hit_topic_spec['json'] === $topic_json, 'Prefetch topic request must hit edge cache');

    // Reaction bump invalidates topic edge cache without evicting overview!
    AsgarosForumEdgeCache::bump_global('reactions');
    $miss_topic_after_react = apda_fast_partial_try_serve(
        array('REQUEST_METHOD' => 'GET', 'HTTP_X_AF_PARTIAL' => '1', 'HTTP_X_AF_PREFETCH' => '1', 'REQUEST_URI' => '/forum/topic/42/'),
        array($cookie_name => $valid_cookie),
        $mock_redis,
        '/forum',
        ''
    );
    $still_hit_ov = apda_fast_partial_try_serve(
        array('REQUEST_METHOD' => 'GET', 'HTTP_X_AF_PARTIAL' => '1', 'REQUEST_URI' => '/forum/'),
        array($cookie_name => $valid_cookie),
        $mock_redis,
        '/forum',
        ''
    );
    forum_assert(empty($miss_topic_after_react['hit']), 'Reaction toggle must synchronously invalidate cached topic partial');
    forum_assert(!empty($still_hit_ov['hit']), 'Reaction toggle must keep overview partial warm');

    // Expired cookie, mutating route, and content bump must all miss.
    $miss_expired = apda_fast_partial_try_serve(
        array('REQUEST_METHOD' => 'GET', 'HTTP_X_AF_PARTIAL' => '1', 'REQUEST_URI' => '/forum/'),
        array($cookie_name => $expired_cookie),
        $mock_redis,
        '/forum',
        ''
    );
    forum_assert(empty($miss_expired['hit']), 'Expired cookie must miss edge cache');

    $miss_reply = apda_fast_partial_try_serve(
        array('REQUEST_METHOD' => 'GET', 'HTTP_X_AF_PARTIAL' => '1', 'REQUEST_URI' => '/forum/?reply=1'),
        array($cookie_name => $valid_cookie),
        $mock_redis,
        '/forum',
        ''
    );
    forum_assert(empty($miss_reply['hit']), 'Editor ?reply=1 route must miss edge cache');

    AsgarosForumCache::bump('content');
    $miss_after_write = apda_fast_partial_try_serve(
        array('REQUEST_METHOD' => 'GET', 'HTTP_X_AF_PARTIAL' => '1', 'REQUEST_URI' => '/forum/'),
        array($cookie_name => $valid_cookie),
        $mock_redis,
        '/forum',
        ''
    );
    forum_assert(empty($miss_after_write['hit']), 'Content write must synchronously invalidate overview edge cache');

    // Re-store both overview and topic, then verify read-only bump_user($u_mod, false) evicts overview while keeping topic warm!
    AsgarosForumEdgeCache::store_partial($u_mod, 'overview', '/forum/', false, $overview_json, '/forum');
    AsgarosForumEdgeCache::store_partial($u_mod, 'topic', '/forum/topic/42/', true, $topic_json, '/forum');
    AsgarosForumEdgeCache::bump_user($u_mod, false);
    $miss_ov_after_read = apda_fast_partial_try_serve(
        array('REQUEST_METHOD' => 'GET', 'HTTP_X_AF_PARTIAL' => '1', 'REQUEST_URI' => '/forum/'),
        array($cookie_name => $valid_cookie),
        $mock_redis,
        '/forum',
        ''
    );
    $still_hit_topic_after_read = apda_fast_partial_try_serve(
        array('REQUEST_METHOD' => 'GET', 'HTTP_X_AF_PARTIAL' => '1', 'HTTP_X_AF_PREFETCH' => '1', 'REQUEST_URI' => '/forum/topic/42/'),
        array($cookie_name => $valid_cookie),
        $mock_redis,
        '/forum',
        ''
    );
    forum_assert(empty($miss_ov_after_read['hit']), 'Read-marker bump_user(false) must invalidate overview list cache');
    forum_assert(!empty($still_hit_topic_after_read['hit']), 'Read-marker bump_user(false) must keep prefetched topic cache warm');

    // Re-store and verify logout immediately revokes session.
    AsgarosForumEdgeCache::store_partial($u_mod, 'overview', '/forum/', false, $overview_json, '/forum');
    AsgarosForumEdgeCache::revoke_session($u_mod);
    $miss_after_logout = apda_fast_partial_try_serve(
        array('REQUEST_METHOD' => 'GET', 'HTTP_X_AF_PARTIAL' => '1', 'REQUEST_URI' => '/forum/'),
        array($cookie_name => $valid_cookie),
        $mock_redis,
        '/forum',
        ''
    );
    forum_assert(empty($miss_after_logout['hit']), 'Logout revoke_session() must immediately invalidate edge cache');

    if ($orig_cookie === null) { unset($_COOKIE[$cookie_name]); } else { $_COOKIE[$cookie_name] = $orig_cookie; }
    AsgarosForumEdgeCache::set_client_for_test(null);
}

// 22. Verify AsgarosForumCache::remember() singleflight loader and cached overview user/role priming (0 SQL on warm cache).
add_filter('asgarosforum_enable_object_cache', $enable_cache_cb);
$remember_calls = 0;
$rem1 = AsgarosForumCache::remember('content', 'sf_test_key', 60, function () use (&$remember_calls) {
    $remember_calls++;
    return array('v' => 42);
});
$rem2 = AsgarosForumCache::remember('content', 'sf_test_key', 60, function () use (&$remember_calls) {
    $remember_calls++;
    return array('v' => 99);
});
forum_assert($remember_calls === 1 && $rem1['v'] === 42 && $rem2['v'] === 42, 'AsgarosForumCache::remember() must invoke loader once and serve cached value on hit');

$af_fresh1 = new AsgarosForum();
$af_fresh1->prime_username_users(array($u_mod, $u_ban, $u_hist));
$af_fresh2 = new AsgarosForum();
$q_before_uprime = $wpdb->num_queries;
$af_fresh2->prime_username_users(array($u_mod, $u_ban, $u_hist));
forum_assert($wpdb->num_queries === $q_before_uprime, 'Warm cached prime_username_users() + preload_roles() must run 0 SQL queries');
remove_filter('asgarosforum_enable_object_cache', $enable_cache_cb);

// Clean up remaining test fixtures.
foreach (array($t1->topic_id, $t2->topic_id, $t3->topic_id, $single_topic->topic_id) as $tid) {
    $asgarosforum->delete_topic($tid, true);
}
$wpdb->delete($asgarosforum->tables->forums, array('id' => $sub_forum_id));
$wpdb->delete($asgarosforum->tables->forums, array('id' => $parent_forum_id));
wp_delete_term($perf_cat_id, 'asgarosforum-category');
wp_delete_term($ug_1['term_id'], 'asgarosforum-usergroup');
wp_delete_term($ug_cat['term_id'], 'asgarosforum-usergroup');
require_once ABSPATH.'wp-admin/includes/user.php';
wp_delete_user($u_mod);
wp_delete_user($u_ban);
wp_delete_user($u_hist);
wp_delete_user($u_cache_user);
$asgarosforum->clear_forums_cache();
$asgarosforum->clear_content_caches();

echo "Performance and caching regression checks verified\n";
