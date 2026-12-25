<?php
// Mail for topics and replies that the Rust service (/forum in production) writes directly.
// Rust calls the signed asgaros-forum/v1/rust-notify route after each insert; see rust/src/notify.rs.
global $wpdb, $asgarosforum;

if (!defined('APDA_FORUM_NOTIFY_SECRET')) {
    define('APDA_FORUM_NOTIFY_SECRET', 'rust-notify-test-secret-0123456789abcdef');
}
$secret = AsgarosForumNotifications::rust_notify_secret();
forum_assert($secret === APDA_FORUM_NOTIFY_SECRET, 'The explicit notification secret is used');

// Signature checks: valid, wrong secret, stale, malformed and unknown events.
$now = time();
$sig = AsgarosForumNotifications::rust_notify_signature($secret, $now, 'post', 42);
forum_assert(AsgarosForumNotifications::verify_rust_notify('post', '42', (string) $now, $sig), 'A fresh signed callback is accepted');
forum_assert(!AsgarosForumNotifications::verify_rust_notify('post', '43', (string) $now, $sig), 'The signature covers the post ID');
forum_assert(!AsgarosForumNotifications::verify_rust_notify('topic', '42', (string) $now, $sig), 'The signature covers the event');
forum_assert(!AsgarosForumNotifications::verify_rust_notify('post', '42', (string) ($now - 301), AsgarosForumNotifications::rust_notify_signature($secret, $now - 301, 'post', 42)), 'Stale callbacks are rejected');
forum_assert(!AsgarosForumNotifications::verify_rust_notify('delete', '42', (string) $now, AsgarosForumNotifications::rust_notify_signature($secret, $now, 'delete', 42)), 'Unknown events are rejected');
forum_assert(!AsgarosForumNotifications::verify_rust_notify('post', '42', (string) $now, hash_hmac('sha256', "notify|{$now}|post|42", 'another-secret-0123456789abcdef0123')), 'Other secrets are rejected');
forum_assert(!AsgarosForumNotifications::verify_rust_notify('post', '4x2', (string) $now, $sig), 'Malformed IDs are rejected');

// Capture wp_mail() without sending anything.
$sent = array();
$capture = function ($short, $atts) use (&$sent) {
    $sent[] = array('to' => is_array($atts['to']) ? implode(',', $atts['to']) : (string) $atts['to'], 'subject' => (string) $atts['subject']);
    return true;
};
add_filter('pre_wp_mail', $capture, 10, 2);
$mails_to = function ($address) use (&$sent) {
    return count(array_filter($sent, function ($mail) use ($address) { return $mail['to'] === $address; }));
};

$post0  = $wpdb->get_row("SELECT * FROM {$asgarosforum->tables->posts} ORDER BY id ASC LIMIT 1");
$topic0 = $asgarosforum->content->get_topic($post0->parent_id);
$author = wp_create_user('rust-author', 'password', 'rust-author@example.test');
$subscriber = wp_create_user('rust-subscriber', 'password', 'rust-subscriber@example.test');
$mentioned  = wp_create_user('rustmention', 'password', 'rust-mention@example.test');
add_user_meta($subscriber, 'asgarosforum_subscription_topic', (string) $topic0->id);
add_user_meta($author, 'asgarosforum_subscription_topic', (string) $topic0->id);

// A reply inserted directly in the database, exactly as rust/src/forum_writes.rs does.
$wpdb->insert($asgarosforum->tables->posts, array(
    'text' => 'Rust reply for @rustmention', 'parent_id' => $topic0->id, 'forum_id' => $topic0->parent_id,
    'date' => current_time('mysql'), 'date_edit' => '1000-01-01 00:00:00', 'author_id' => $author, 'author_edit' => 0, 'uploads' => '',
));
$reply_id = (int) $wpdb->insert_id;
$notifications = $asgarosforum->notifications;
wp_set_current_user(0);
forum_assert($notifications->handle_rust_notification('post', $reply_id) === 'sent', 'A Rust reply sends notifications');
forum_assert($mails_to('rust-subscriber@example.test') === 1, 'Topic subscribers are notified about a Rust reply');
forum_assert($mails_to('rust-mention@example.test') === 1, 'Mentioned users are notified about a Rust reply');
forum_assert($mails_to('rust-author@example.test') === 0, 'The author is not notified about their own reply');
forum_assert(get_current_user_id() === 0, 'The request user is restored after sending');
$count = count($sent);
forum_assert($notifications->handle_rust_notification('post', $reply_id) === 'duplicate', 'A retried callback is recognised');
forum_assert(count($sent) === $count, 'A retried callback sends no second mail');
forum_assert($notifications->handle_rust_notification('post', 99999999) === 'missing', 'Missing posts send nothing');
forum_assert($notifications->handle_rust_notification('bogus', $reply_id) === 'invalid', 'Unknown events send nothing');

// A topic awaiting approval notifies the moderation receivers once, and subscribers only after approval.
$forum_id = (int) $topic0->parent_id;
add_user_meta($subscriber, 'asgarosforum_subscription_forum', (string) $forum_id);
$wpdb->insert($asgarosforum->tables->topics, array('parent_id' => $forum_id, 'views' => 0, 'name' => 'Rust unapproved topic', 'slug' => 'rust-unapproved-topic', 'author_id' => $author, 'sticky' => 0, 'closed' => 0, 'approved' => 0));
$topic_id = (int) $wpdb->insert_id;
$wpdb->insert($asgarosforum->tables->posts, array(
    'text' => 'Waiting for a moderator', 'parent_id' => $topic_id, 'forum_id' => $forum_id,
    'date' => current_time('mysql'), 'date_edit' => '1000-01-01 00:00:00', 'author_id' => $author, 'author_edit' => 0, 'uploads' => '',
));
$admin_mail = $asgarosforum->options['receivers_admin_notifications'];
$sent = array();
forum_assert($notifications->handle_rust_notification('topic', $topic_id) === 'sent', 'An unapproved Rust topic sends the approval-queue mail');
forum_assert(count($sent) === 1 && $sent[0]['to'] === $admin_mail, 'Only the moderation receivers hear about an unapproved topic');
forum_assert($notifications->handle_rust_notification('topic', $topic_id) === 'duplicate', 'The approval-queue mail is sent once');
forum_assert($notifications->handle_rust_notification('approve', $topic_id) === 'unapproved', 'An approval callback for a still unapproved topic sends nothing');
forum_assert(count($sent) === 1, 'Subscribers are not told about an unapproved topic');
$wpdb->update($asgarosforum->tables->topics, array('approved' => 1), array('id' => $topic_id));
forum_assert($notifications->handle_rust_notification('approve', $topic_id) === 'sent', 'Approving the topic sends the new-topic mail');
forum_assert($mails_to('rust-subscriber@example.test') === 1, 'Forum subscribers are notified once the topic is approved');
forum_assert($notifications->handle_rust_notification('approve', $topic_id) === 'duplicate', 'A repeated approval sends nothing');
forum_assert($notifications->handle_rust_notification('topic', $topic_id) === 'duplicate', 'A late new-topic callback after approval sends nothing');

// The REST route enforces the signature before any lookup.
$request = new WP_REST_Request('POST', '/asgaros-forum/v1/rust-notify');
$request->set_body_params(array('event' => 'post', 'id' => (string) $reply_id, 'ts' => (string) time(), 'sig' => str_repeat('0', 64)));
forum_assert(rest_do_request($request)->get_status() === 403, 'Unsigned callbacks are rejected');
$ts = time();
$request->set_body_params(array('event' => 'post', 'id' => (string) $reply_id, 'ts' => (string) $ts, 'sig' => AsgarosForumNotifications::rust_notify_signature($secret, $ts, 'post', $reply_id)));
$response = rest_do_request($request);
forum_assert($response->get_status() === 200, 'Signed callbacks are accepted');
forum_assert(($response->get_data()['result'] ?? '') === 'duplicate', 'Signed retries stay idempotent through the REST route');

remove_filter('pre_wp_mail', $capture, 10);
$wpdb->delete($asgarosforum->tables->posts, array('parent_id' => $topic_id));
$wpdb->delete($asgarosforum->tables->topics, array('id' => $topic_id));
$wpdb->delete($asgarosforum->tables->posts, array('id' => $reply_id));
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like(AsgarosForumNotifications::RUST_NOTIFY_CLAIM_PREFIX).'%'));
foreach (array($author, $subscriber, $mentioned) as $user_id) {
    require_once ABSPATH.'wp-admin/includes/user.php';
    wp_delete_user($user_id);
}
wp_set_current_user(1);
echo "Rust-created topics and replies send subscription, mention and approval mail once\n";
