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
$asgarosforum->clear_forums_cache();

echo "Performance and caching regression checks verified\n";
