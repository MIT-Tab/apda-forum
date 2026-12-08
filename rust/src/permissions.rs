//! Exact Asgaros Forum + WordPress `_mkdo_rcbr_roles` permission engine.

use chrono::{NaiveDateTime, Utc};

use crate::{
    auth::CurrentUser,
    options::{CategoryMeta, SiteSnapshot},
};

/// Whether the request is allowed to access `/forum/` at all (respecting `_mkdo_rcbr_roles`
/// on the WordPress forum page + `asgarosforum_options.require_login`).
pub fn can_enter_forum(snapshot: &SiteSnapshot, user: Option<&CurrentUser>) -> bool {
    if !snapshot.rcbr_roles.is_empty() {
        let Some(u) = user else {
            return false;
        };
        if u.is_site_admin {
            return true;
        }
        return u
            .wp_roles
            .iter()
            .any(|r| snapshot.rcbr_roles.iter().any(|allowed| allowed == r));
    }
    if snapshot.options.require_login && user.is_none() {
        return false;
    }
    true
}

/// Whether `user` may view `category` (checks `category_access` AND `usergroups`).
pub fn can_access_category(category: &CategoryMeta, user: Option<&CurrentUser>) -> bool {
    // 1. Access-level gate
    match category.access.as_str() {
        "loggedin" => {
            if user.is_none() {
                return false;
            }
        }
        "moderator" => {
            if !user.is_some_and(|u| u.is_moderator) {
                return false;
            }
        }
        _ => {}
    }

    // 2. Usergroups gate (administrators bypass usergroup restrictions, matching Asgaros Forum)
    if !category.usergroups.is_empty() {
        let Some(u) = user else {
            return false;
        };
        if u.is_forum_admin {
            return true;
        }
        return u
            .usergroup_ids
            .iter()
            .any(|gid| category.usergroups.contains(gid));
    }

    true
}

pub fn accessible_category_ids(snapshot: &SiteSnapshot, user: Option<&CurrentUser>) -> Vec<i64> {
    snapshot
        .categories
        .iter()
        .filter(|c| can_access_category(c, user))
        .map(|c| c.id)
        .collect()
}

pub fn can_access_forum(
    snapshot: &SiteSnapshot,
    category_id: i64,
    forum_status: &str,
    user: Option<&CurrentUser>,
) -> bool {
    let Some(cat) = snapshot.category_by_id(category_id) else {
        return false;
    };
    if !can_access_category(cat, user) {
        return false;
    }
    if forum_status == "private" && user.is_none() {
        return false;
    }
    true
}

pub fn can_access_topic(
    snapshot: &SiteSnapshot,
    category_id: i64,
    forum_status: &str,
    topic_author_id: i64,
    topic_approved: bool,
    user: Option<&CurrentUser>,
) -> bool {
    if !can_access_forum(snapshot, category_id, forum_status, user) {
        return false;
    }
    let is_mod = user.is_some_and(|u| u.is_moderator);
    if !topic_approved && !is_mod && user.map(|u| u.id) != Some(topic_author_id) {
        return false;
    }
    if forum_status == "private" && !is_mod && user.map(|u| u.id) != Some(topic_author_id) {
        return false;
    }
    true
}

pub fn can_create_topic(
    snapshot: &SiteSnapshot,
    category_id: i64,
    forum_status: &str,
    user: Option<&CurrentUser>,
) -> bool {
    let Some(u) = user else {
        return false;
    };
    if u.is_banned || !can_access_forum(snapshot, category_id, forum_status, user) {
        return false;
    }
    if forum_status == "closed" && !u.is_moderator {
        return false;
    }
    true
}

pub fn can_create_post(
    snapshot: &SiteSnapshot,
    category_id: i64,
    forum_status: &str,
    topic_closed: bool,
    topic_approved: bool,
    topic_author_id: i64,
    user: Option<&CurrentUser>,
) -> bool {
    let Some(u) = user else {
        return false;
    };
    if u.is_banned
        || !can_access_topic(
            snapshot,
            category_id,
            forum_status,
            topic_author_id,
            topic_approved,
            user,
        )
    {
        return false;
    }
    if (topic_closed || forum_status == "closed") && !u.is_moderator {
        return false;
    }
    true
}

pub fn can_edit_post(
    snapshot: &SiteSnapshot,
    post_author_id: i64,
    post_date: &str,
    user: Option<&CurrentUser>,
) -> bool {
    let Some(u) = user else {
        return false;
    };
    if u.is_banned {
        return false;
    }
    if u.is_moderator {
        return true;
    }
    if !snapshot.options.enable_edit_post || u.id != post_author_id {
        return false;
    }
    within_time_limit(post_date, snapshot.options.time_limit_edit_posts)
}

pub fn can_delete_post(
    snapshot: &SiteSnapshot,
    post_author_id: i64,
    post_date: &str,
    user: Option<&CurrentUser>,
) -> bool {
    let Some(u) = user else {
        return false;
    };
    if u.is_banned {
        return false;
    }
    if u.is_moderator {
        return true;
    }
    if !snapshot.options.enable_delete_post || u.id != post_author_id {
        return false;
    }
    within_time_limit(post_date, snapshot.options.time_limit_delete_posts)
}

pub fn can_delete_topic(
    snapshot: &SiteSnapshot,
    topic_author_id: i64,
    first_post_date: &str,
    user: Option<&CurrentUser>,
) -> bool {
    let Some(u) = user else {
        return false;
    };
    if u.is_banned {
        return false;
    }
    if u.is_moderator {
        return true;
    }
    if !snapshot.options.enable_delete_topic || u.id != topic_author_id {
        return false;
    }
    within_time_limit(first_post_date, snapshot.options.time_limit_delete_topics)
}

pub fn can_upload(snapshot: &SiteSnapshot, user: Option<&CurrentUser>) -> bool {
    if !snapshot.options.allow_file_uploads {
        return false;
    }
    let Some(u) = user else {
        return false;
    };
    if u.is_banned {
        return false;
    }
    match snapshot.options.upload_permission.as_str() {
        "moderator" => u.is_moderator,
        _ => true,
    }
}

pub fn can_create_poll(snapshot: &SiteSnapshot, user: Option<&CurrentUser>) -> bool {
    if !snapshot.options.enable_polls {
        return false;
    }
    let Some(u) = user else {
        return false;
    };
    if u.is_banned {
        return false;
    }
    match snapshot.options.polls_permission.as_str() {
        "moderator" => u.is_moderator,
        _ => true,
    }
}

pub fn can_view_members(snapshot: &SiteSnapshot, user: Option<&CurrentUser>) -> bool {
    if !snapshot.options.enable_memberslist {
        return false;
    }
    if snapshot.options.memberslist_loggedin_only && user.is_none() {
        return false;
    }
    true
}

pub fn can_view_profile(snapshot: &SiteSnapshot, user: Option<&CurrentUser>) -> bool {
    if !snapshot.options.enable_profiles {
        return false;
    }
    if snapshot.options.hide_profiles_from_guests && user.is_none() {
        return false;
    }
    true
}

fn within_time_limit(date_str: &str, limit_minutes: i64) -> bool {
    if limit_minutes <= 0 {
        return true;
    }
    let Ok(dt) = NaiveDateTime::parse_from_str(date_str.trim(), "%Y-%m-%d %H:%M:%S") else {
        return false;
    };
    let elapsed_secs = (Utc::now().naive_utc() - dt).num_seconds();
    elapsed_secs <= limit_minutes * 60
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::options::ForumOptions;
    use std::collections::HashMap;

    fn sample_snapshot() -> SiteSnapshot {
        SiteSnapshot {
            options: ForumOptions::default(),
            site_url: "https://apda.online".into(),
            blog_name: "APDA".into(),
            login_slug: Some("secret-login".into()),
            rcbr_roles: vec!["subscriber".into(), "administrator".into()],
            categories: vec![
                CategoryMeta {
                    id: 5,
                    name: "Public Access".into(),
                    slug: "public".into(),
                    order: 1,
                    access: "everyone".into(),
                    usergroups: vec![],
                },
                CategoryMeta {
                    id: 9,
                    name: "Private Access".into(),
                    slug: "private".into(),
                    order: 2,
                    access: "everyone".into(),
                    usergroups: vec![6, 7, 8],
                },
                CategoryMeta {
                    id: 10,
                    name: "Board Access".into(),
                    slug: "board".into(),
                    order: 3,
                    access: "everyone".into(),
                    usergroups: vec![6],
                },
            ],
            usergroups: HashMap::new(),
            nav_menu: vec![],
        }
    }

    fn user_with(roles: &[&str], groups: &[i64], admin: bool) -> CurrentUser {
        CurrentUser {
            id: 10,
            login: "u".into(),
            nicename: "u".into(),
            display_name: "User".into(),
            email: "u@example.com".into(),
            wp_roles: roles.iter().map(|s| (*s).to_owned()).collect(),
            forum_role: if admin { "administrator" } else { "normal" }.into(),
            usergroup_ids: groups.to_vec(),
            is_site_admin: admin,
            is_forum_admin: admin,
            is_moderator: admin,
            is_banned: false,
            can_edit_posts: admin,
            session_key: "sk".into(),
            initial: "U".into(),
        }
    }

    #[test]
    fn enforces_rcbr_and_category_usergroup_isolation() {
        let snap = sample_snapshot();
        assert!(!can_enter_forum(&snap, None));

        let plain_sub = user_with(&["subscriber"], &[], false);
        assert!(can_enter_forum(&snap, Some(&plain_sub)));
        assert_eq!(accessible_category_ids(&snap, Some(&plain_sub)), vec![5]);

        let apda_member = user_with(&["subscriber"], &[7], false);
        assert_eq!(
            accessible_category_ids(&snap, Some(&apda_member)),
            vec![5, 9]
        );

        let board_member = user_with(&["subscriber"], &[6], false);
        assert_eq!(
            accessible_category_ids(&snap, Some(&board_member)),
            vec![5, 9, 10]
        );

        let admin = user_with(&["administrator"], &[], true);
        assert_eq!(accessible_category_ids(&snap, Some(&admin)), vec![5, 9, 10]);
    }
}
