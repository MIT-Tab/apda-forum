<?php
// A mistaken "Delete" in wp-admin must not destroy the league's forum history.
global $wpdb, $asgarosforum;
$posts_before  = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$asgarosforum->tables->posts}");
$options_before = get_option('asgarosforum_options');
if (!defined('WP_UNINSTALL_PLUGIN')) {
    define('WP_UNINSTALL_PLUGIN', 'asgaros-forum/asgaros-forum.php');
}
forum_assert(!defined('APDA_FORUM_ALLOW_UNINSTALL'), 'The test site has not opted in to uninstall');
include '/wordpress/wp-content/plugins/asgaros-forum/uninstall.php';
wp_cache_flush();
forum_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$asgarosforum->tables->posts}") === $posts_before, 'Uninstall without opt-in keeps forum posts');
forum_assert(get_option('asgarosforum_options') == $options_before, 'Uninstall without opt-in keeps forum options');
echo "Uninstall is a no-op without APDA_FORUM_ALLOW_UNINSTALL\n";
