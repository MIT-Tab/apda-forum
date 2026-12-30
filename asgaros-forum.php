<?php

/**
 * Plugin Name: Asgaros Forum
 * Plugin URI: https://asgaros.com
 * Description: Asgaros Forum is the best forum solution for WordPress! It comes with dozens of features in a beautiful design and stays slight, simple and fast.
 * Version: 3.5.0-apda.1
 * Update URI: https://github.com/MIT-Tab/apda-forum
 * Author: Thomas Belser
 * Author URI: https://asgaros.com
 * License: GPL2
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: asgaros-forum
 * Domain Path: /languages
 *
 * Asgaros Forum is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 2 of the License, or
 * any later version.
 *
 * Asgaros Forum is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Asgaros Forum. If not, see https://www.gnu.org/licenses/gpl-2.0.html.
*/

if (!defined('ABSPATH')) {
    exit;
}

// Register lightweight classmap autoloader so view-specific subsystems only load on demand.
spl_autoload_register(function ($class) {
    static $map = array(
        'AsgarosForumActivity'            => 'includes/forum-activity.php',
        'AsgarosForumAppearance'          => 'includes/forum-appearance.php',
        'AsgarosForumApproval'            => 'includes/forum-approval.php',
        'AsgarosForumBreadCrumbs'         => 'includes/forum-breadcrumbs.php',
        'AsgarosForumEditor'              => 'includes/forum-editor.php',
        'AsgarosForumFeed'                => 'includes/forum-feed.php',
        'AsgarosForumMembersList'         => 'includes/forum-memberslist.php',
        'AsgarosForumMentioning'          => 'includes/forum-mentioning.php',
        'AsgarosForumNotifications'       => 'includes/forum-notifications.php',
        'AsgarosForumOnline'              => 'includes/forum-online.php',
        'AsgarosForumPagination'          => 'includes/forum-pagination.php',
        'AsgarosForumPolls'               => 'includes/forum-polls.php',
        'AsgarosForumPrivate'             => 'includes/forum-private.php',
        'AsgarosForumProfile'             => 'includes/forum-profile.php',
        'AsgarosForumReactions'           => 'includes/forum-reactions.php',
        'AsgarosForumReports'             => 'includes/forum-reports.php',
        'AsgarosForumSearch'              => 'includes/forum-search.php',
        'AsgarosForumSpoilers'            => 'includes/forum-spoilers.php',
        'AsgarosForumStatistics'          => 'includes/forum-statistics.php',
        'AsgarosForumUnread'              => 'includes/forum-unread.php',
        'AsgarosForumUploads'             => 'includes/forum-uploads.php',
        'AsgarosForumUserQuery'           => 'includes/forum-user-query.php',
        'AsgarosForumRecentPosts_Widget'  => 'widgets/widget-recent-posts.php',
        'AsgarosForumRecentTopics_Widget' => 'widgets/widget-recent-topics.php',
        'AsgarosForumSearch_Widget'       => 'widgets/widget-search.php',
    );
    if (isset($map[$class])) {
        require_once __DIR__.'/'.$map[$class];
    }
});

// Include Asgaros Forum core bootstrap files.
require 'includes/forum-cache.php';
require 'includes/forum-edge.php';
require 'includes/forum.php';
require 'includes/forum-database.php';
require 'includes/forum-compatibility.php';
require 'includes/forum-rewrite.php';
require 'includes/forum-permissions.php';
require 'includes/forum-content.php';
require 'includes/forum-shortcodes.php';
require 'includes/forum-usergroups.php';
require 'includes/forum-widgets.php';

// Include integration files.
require 'integrations/integration-results.php';
require 'integrations/integration-account-login.php';
require 'integrations/integration-homepage.php';
require 'integrations/integration-calculator.php';

add_action('plugins_loaded', function() {
    if (defined('myCRED_VERSION') || class_exists('myCRED_Core') || function_exists('mycred')) {
        require_once __DIR__.'/integrations/integration-mycred.php';
    }
}, 5);

$asgarosforum = new AsgarosForum();

if (defined('APDA_REPO_SITE_ASSETS') && APDA_REPO_SITE_ASSETS) {
    require 'integrations/integration-apda-site-assets.php';
    new AsgarosForumApdaSiteAssets($asgarosforum);
}

if (is_admin()) {
    require 'admin/admin.php';
    require 'admin/tables/admin-structure-table.php';
    require 'admin/tables/admin-usergroups-table.php';
    $asgarosforum_admin = new AsgarosForumAdmin($asgarosforum);
}
