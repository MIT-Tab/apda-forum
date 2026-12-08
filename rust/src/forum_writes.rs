//! WordPress-compatible write operations for APDA Forum.
//!
//! Every write produces exact `wp_forum_*` and `wp_usermeta` rows (including
//! PHP-serialized uploads and unread maps) so WordPress wp-admin, backups,
//! and the PHP plugin stay 100% compatible.

use std::{collections::BTreeMap, path::Path};

use chrono::{NaiveDateTime, Utc};
use sqlx::Row;
use tokio::fs;

use crate::{content, db::Db, options::SiteSnapshot, php_serialize};

#[derive(Debug)]
pub enum WriteError {
    RateLimited(i64),
    InvalidInput(String),
    Sql(sqlx::Error),
    Io(std::io::Error),
}

impl From<sqlx::Error> for WriteError {
    fn from(err: sqlx::Error) -> Self {
        Self::Sql(err)
    }
}

impl From<std::io::Error> for WriteError {
    fn from(err: std::io::Error) -> Self {
        Self::Io(err)
    }
}

pub struct UploadedFile {
    pub filename: String,
    pub bytes: Vec<u8>,
}

pub async fn check_post_rate_limit(
    db: &Db,
    user_id: i64,
    is_moderator: bool,
    min_seconds: i64,
) -> Result<(), WriteError> {
    if is_moderator || min_seconds <= 0 {
        return Ok(());
    }
    let p_tbl = db.table("forum_posts");
    let date_expr = db.date_text("date");
    let sql =
        format!("SELECT {date_expr} FROM {p_tbl} WHERE author_id = ? ORDER BY id DESC LIMIT 1");
    if let Some(last_date) = crate::db::raw_scalar::<String>(sql)
        .bind(user_id)
        .fetch_optional(&db.pool)
        .await?
        && let Ok(dt) = NaiveDateTime::parse_from_str(last_date.trim(), "%Y-%m-%d %H:%M:%S")
    {
        let elapsed = (Utc::now().naive_utc() - dt).num_seconds();
        if elapsed >= 0 && elapsed < min_seconds {
            return Err(WriteError::RateLimited(min_seconds - elapsed));
        }
    }
    Ok(())
}

async fn unique_topic_slug(db: &Db, base_title: &str) -> Result<String, sqlx::Error> {
    let base = content::slugify(base_title);
    let t_tbl = db.table("forum_topics");
    let mut candidate = base.clone();
    for suffix in 2..=50 {
        let count: i64 =
            crate::db::raw_scalar(format!("SELECT COUNT(*) FROM {t_tbl} WHERE slug = ?"))
                .bind(&candidate)
                .fetch_one(&db.pool)
                .await?;
        if count == 0 {
            return Ok(candidate);
        }
        candidate = format!("{base}-{suffix}");
    }
    Ok(format!("{base}-{}", Utc::now().timestamp()))
}

async fn save_uploads(
    wp_root: Option<&Path>,
    post_id: i64,
    files: &[UploadedFile],
) -> Result<Vec<String>, std::io::Error> {
    if files.is_empty() {
        return Ok(Vec::new());
    }
    let Some(root) = wp_root else {
        return Ok(files.iter().map(|f| f.filename.clone()).collect());
    };
    let dir = root
        .join("wp-content/uploads/asgarosforum")
        .join(post_id.to_string());
    fs::create_dir_all(&dir).await?;
    let mut saved = Vec::with_capacity(files.len());
    for file in files {
        let path = dir.join(&file.filename);
        fs::write(&path, &file.bytes).await?;
        saved.push(file.filename.clone());
    }
    Ok(saved)
}

pub struct CreateTopicResult {
    pub topic_id: i64,
    pub topic_slug: String,
    pub post_id: i64,
}

#[allow(clippy::too_many_arguments)]
pub async fn create_topic(
    db: &Db,
    snapshot: &SiteSnapshot,
    wp_root: Option<&Path>,
    forum_id: i64,
    forum_status: &str,
    user_id: i64,
    is_moderator: bool,
    title: &str,
    body: &str,
    poll_title: Option<&str>,
    poll_options: &[String],
    poll_multiple: bool,
    uploads: &[UploadedFile],
) -> Result<CreateTopicResult, WriteError> {
    let title = title.trim();
    let body = body.trim();
    if title.is_empty() || body.is_empty() {
        return Err(WriteError::InvalidInput(
            "Both a topic title and message are required.".to_owned(),
        ));
    }

    check_post_rate_limit(
        db,
        user_id,
        is_moderator,
        snapshot.options.minimum_time_between_posts,
    )
    .await?;

    let slug = unique_topic_slug(db, title).await?;
    let approved: i64 = if !is_moderator
        && (forum_status == "approval" || snapshot.options.approval_for == "normal")
    {
        0
    } else {
        1
    };

    let t_tbl = db.table("forum_topics");
    let p_tbl = db.table("forum_posts");
    let now = Utc::now().format("%Y-%m-%d %H:%M:%S").to_string();

    let mut tx = db.pool.begin().await?;
    crate::db::raw_query(format!(
        "INSERT INTO {t_tbl} (parent_id, views, name, slug, author_id, sticky, closed, approved) \
         VALUES (?, 0, ?, ?, ?, 0, 0, ?)"
    ))
    .bind(forum_id)
    .bind(title)
    .bind(&slug)
    .bind(user_id)
    .bind(approved)
    .execute(&mut *tx)
    .await?;

    let topic_id: i64 = sqlx::query_scalar(db.last_insert_id_sql())
        .fetch_one(&mut *tx)
        .await?;

    crate::db::raw_query(format!(
        "INSERT INTO {p_tbl} (text, parent_id, date, date_edit, author_id, author_edit, uploads, forum_id) \
         VALUES (?, ?, ?, '1000-01-01 00:00:00', ?, 0, '', ?)"
    ))
    .bind(body)
    .bind(topic_id)
    .bind(&now)
    .bind(user_id)
    .bind(forum_id)
    .execute(&mut *tx)
    .await?;

    let post_id: i64 = sqlx::query_scalar(db.last_insert_id_sql())
        .fetch_one(&mut *tx)
        .await?;

    // Optional poll creation
    let clean_opts: Vec<&String> = poll_options
        .iter()
        .filter(|o| !o.trim().is_empty())
        .collect();
    if let Some(pt) = poll_title.map(str::trim).filter(|s| !s.is_empty())
        && clean_opts.len() >= 2
    {
        let poll_tbl = db.table("forum_polls");
        let popt_tbl = db.table("forum_polls_options");
        crate::db::raw_query(format!(
            "INSERT INTO {poll_tbl} (id, title, multiple) VALUES (?, ?, ?)"
        ))
        .bind(topic_id)
        .bind(pt)
        .bind(i64::from(poll_multiple))
        .execute(&mut *tx)
        .await?;
        for opt in clean_opts {
            crate::db::raw_query(format!(
                "INSERT INTO {popt_tbl} (poll_id, title) VALUES (?, ?)"
            ))
            .bind(topic_id)
            .bind(opt.trim())
            .execute(&mut *tx)
            .await?;
        }
    }

    tx.commit().await?;

    if !uploads.is_empty() {
        let saved = save_uploads(wp_root, post_id, uploads).await?;
        let serialized = php_serialize::serialize_string_list(&saved);
        crate::db::raw_query(format!("UPDATE {p_tbl} SET uploads = ? WHERE id = ?"))
            .bind(serialized)
            .bind(post_id)
            .execute(&db.pool)
            .await?;
    }

    Ok(CreateTopicResult {
        topic_id,
        topic_slug: slug,
        post_id,
    })
}

#[allow(clippy::too_many_arguments)]
pub async fn create_post(
    db: &Db,
    snapshot: &SiteSnapshot,
    wp_root: Option<&Path>,
    topic_id: i64,
    forum_id: i64,
    user_id: i64,
    is_moderator: bool,
    body: &str,
    uploads: &[UploadedFile],
) -> Result<i64, WriteError> {
    let body = body.trim();
    if body.is_empty() {
        return Err(WriteError::InvalidInput(
            "A message is required.".to_owned(),
        ));
    }

    check_post_rate_limit(
        db,
        user_id,
        is_moderator,
        snapshot.options.minimum_time_between_posts,
    )
    .await?;

    let p_tbl = db.table("forum_posts");
    let now = Utc::now().format("%Y-%m-%d %H:%M:%S").to_string();

    let mut tx = db.pool.begin().await?;
    crate::db::raw_query(format!(
        "INSERT INTO {p_tbl} (text, parent_id, date, date_edit, author_id, author_edit, uploads, forum_id) \
         VALUES (?, ?, ?, '1000-01-01 00:00:00', ?, 0, '', ?)"
    ))
    .bind(body)
    .bind(topic_id)
    .bind(&now)
    .bind(user_id)
    .bind(forum_id)
    .execute(&mut *tx)
    .await?;
    let post_id: i64 = sqlx::query_scalar(db.last_insert_id_sql())
        .fetch_one(&mut *tx)
        .await?;
    tx.commit().await?;

    if !uploads.is_empty() {
        let saved = save_uploads(wp_root, post_id, uploads).await?;
        let serialized = php_serialize::serialize_string_list(&saved);
        crate::db::raw_query(format!("UPDATE {p_tbl} SET uploads = ? WHERE id = ?"))
            .bind(serialized)
            .bind(post_id)
            .execute(&db.pool)
            .await?;
    }

    Ok(post_id)
}

pub async fn edit_post(
    db: &Db,
    post_id: i64,
    topic_id: i64,
    is_first_post: bool,
    editor_id: i64,
    new_title: Option<&str>,
    new_body: &str,
) -> Result<(), WriteError> {
    let body = new_body.trim();
    if body.is_empty() {
        return Err(WriteError::InvalidInput(
            "Message cannot be empty.".to_owned(),
        ));
    }
    let p_tbl = db.table("forum_posts");
    let t_tbl = db.table("forum_topics");
    let now = Utc::now().format("%Y-%m-%d %H:%M:%S").to_string();

    crate::db::raw_query(format!(
        "UPDATE {p_tbl} SET text = ?, date_edit = ?, author_edit = ? WHERE id = ?"
    ))
    .bind(body)
    .bind(&now)
    .bind(editor_id)
    .bind(post_id)
    .execute(&db.pool)
    .await?;

    if is_first_post && let Some(title) = new_title.map(str::trim).filter(|s| !s.is_empty()) {
        crate::db::raw_query(format!("UPDATE {t_tbl} SET name = ? WHERE id = ?"))
            .bind(title)
            .bind(topic_id)
            .execute(&db.pool)
            .await?;
    }
    Ok(())
}

pub async fn delete_post(db: &Db, post_id: i64) -> Result<(), sqlx::Error> {
    let p_tbl = db.table("forum_posts");
    let r_tbl = db.table("forum_reactions");
    let rep_tbl = db.table("forum_reports");
    crate::db::raw_query(format!("DELETE FROM {r_tbl} WHERE post_id = ?"))
        .bind(post_id)
        .execute(&db.pool)
        .await?;
    crate::db::raw_query(format!("DELETE FROM {rep_tbl} WHERE post_id = ?"))
        .bind(post_id)
        .execute(&db.pool)
        .await?;
    crate::db::raw_query(format!("DELETE FROM {p_tbl} WHERE id = ?"))
        .bind(post_id)
        .execute(&db.pool)
        .await?;
    Ok(())
}

pub async fn delete_topic(db: &Db, topic_id: i64) -> Result<(), sqlx::Error> {
    let t_tbl = db.table("forum_topics");
    let p_tbl = db.table("forum_posts");
    let r_tbl = db.table("forum_reactions");
    let rep_tbl = db.table("forum_reports");
    let poll_tbl = db.table("forum_polls");
    let popt_tbl = db.table("forum_polls_options");
    let pvote_tbl = db.table("forum_polls_votes");

    let post_ids: Vec<i64> =
        crate::db::raw_scalar(format!("SELECT id FROM {p_tbl} WHERE parent_id = ?"))
            .bind(topic_id)
            .fetch_all(&db.pool)
            .await?;
    for pid in post_ids {
        crate::db::raw_query(format!("DELETE FROM {r_tbl} WHERE post_id = ?"))
            .bind(pid)
            .execute(&db.pool)
            .await?;
        crate::db::raw_query(format!("DELETE FROM {rep_tbl} WHERE post_id = ?"))
            .bind(pid)
            .execute(&db.pool)
            .await?;
    }
    crate::db::raw_query(format!("DELETE FROM {pvote_tbl} WHERE poll_id = ?"))
        .bind(topic_id)
        .execute(&db.pool)
        .await?;
    crate::db::raw_query(format!("DELETE FROM {popt_tbl} WHERE poll_id = ?"))
        .bind(topic_id)
        .execute(&db.pool)
        .await?;
    crate::db::raw_query(format!("DELETE FROM {poll_tbl} WHERE id = ?"))
        .bind(topic_id)
        .execute(&db.pool)
        .await?;
    crate::db::raw_query(format!("DELETE FROM {p_tbl} WHERE parent_id = ?"))
        .bind(topic_id)
        .execute(&db.pool)
        .await?;
    crate::db::raw_query(format!("DELETE FROM {t_tbl} WHERE id = ?"))
        .bind(topic_id)
        .execute(&db.pool)
        .await?;
    Ok(())
}

pub async fn set_topic_flag(
    db: &Db,
    topic_id: i64,
    column: &str,
    value: i64,
) -> Result<(), sqlx::Error> {
    if !matches!(column, "sticky" | "closed" | "approved") {
        return Ok(());
    }
    let t_tbl = db.table("forum_topics");
    crate::db::raw_query(format!("UPDATE {t_tbl} SET {column} = ? WHERE id = ?"))
        .bind(value)
        .bind(topic_id)
        .execute(&db.pool)
        .await?;
    Ok(())
}

pub async fn move_topic(db: &Db, topic_id: i64, target_forum_id: i64) -> Result<(), sqlx::Error> {
    let t_tbl = db.table("forum_topics");
    let p_tbl = db.table("forum_posts");
    crate::db::raw_query(format!("UPDATE {t_tbl} SET parent_id = ? WHERE id = ?"))
        .bind(target_forum_id)
        .bind(topic_id)
        .execute(&db.pool)
        .await?;
    crate::db::raw_query(format!(
        "UPDATE {p_tbl} SET forum_id = ? WHERE parent_id = ?"
    ))
    .bind(target_forum_id)
    .bind(topic_id)
    .execute(&db.pool)
    .await?;
    Ok(())
}

pub async fn vote_poll(
    db: &Db,
    poll_id: i64,
    user_id: i64,
    option_ids: &[i64],
) -> Result<(), sqlx::Error> {
    if option_ids.is_empty() {
        return Ok(());
    }
    let poll_tbl = db.table("forum_polls");
    let opt_tbl = db.table("forum_polls_options");
    let vote_tbl = db.table("forum_polls_votes");

    let Some(prow) = crate::db::raw_query(format!(
        "SELECT multiple FROM {poll_tbl} WHERE id = ? LIMIT 1"
    ))
    .bind(poll_id)
    .fetch_optional(&db.pool)
    .await?
    else {
        return Ok(());
    };
    let multiple = prow.try_get::<i64, _>("multiple").unwrap_or(0) != 0;

    let valid_opts: Vec<i64> =
        crate::db::raw_scalar(format!("SELECT id FROM {opt_tbl} WHERE poll_id = ?"))
            .bind(poll_id)
            .fetch_all(&db.pool)
            .await?;

    let mut chosen: Vec<i64> = option_ids
        .iter()
        .copied()
        .filter(|oid| valid_opts.contains(oid))
        .collect();
    chosen.sort_unstable();
    chosen.dedup();
    if !multiple {
        chosen.truncate(1);
    }
    if chosen.is_empty() {
        return Ok(());
    }

    crate::db::raw_query(format!(
        "DELETE FROM {vote_tbl} WHERE poll_id = ? AND user_id = ?"
    ))
    .bind(poll_id)
    .bind(user_id)
    .execute(&db.pool)
    .await?;
    for oid in chosen {
        crate::db::raw_query(format!(
            "INSERT INTO {vote_tbl} (poll_id, option_id, user_id) VALUES (?, ?, ?)"
        ))
        .bind(poll_id)
        .bind(oid)
        .bind(user_id)
        .execute(&db.pool)
        .await?;
    }
    Ok(())
}

pub async fn report_post(db: &Db, post_id: i64, reporter_id: i64) -> Result<(), sqlx::Error> {
    let rep_tbl = db.table("forum_reports");
    let exists: i64 = crate::db::raw_scalar(format!(
        "SELECT COUNT(*) FROM {rep_tbl} WHERE post_id = ? AND reporter_id = ?"
    ))
    .bind(post_id)
    .bind(reporter_id)
    .fetch_one(&db.pool)
    .await?;
    if exists == 0 {
        crate::db::raw_query(format!(
            "INSERT INTO {rep_tbl} (post_id, reporter_id) VALUES (?, ?)"
        ))
        .bind(post_id)
        .bind(reporter_id)
        .execute(&db.pool)
        .await?;
    }
    Ok(())
}

pub async fn dismiss_report(db: &Db, post_id: i64) -> Result<(), sqlx::Error> {
    let rep_tbl = db.table("forum_reports");
    crate::db::raw_query(format!("DELETE FROM {rep_tbl} WHERE post_id = ?"))
        .bind(post_id)
        .execute(&db.pool)
        .await?;
    Ok(())
}

pub async fn upsert_usermeta(
    db: &Db,
    user_id: i64,
    meta_key: &str,
    meta_value: &str,
) -> Result<(), sqlx::Error> {
    let um = db.table("usermeta");
    let existing: Option<i64> = crate::db::raw_scalar(format!(
        "SELECT umeta_id FROM {um} WHERE user_id = ? AND meta_key = ? LIMIT 1"
    ))
    .bind(user_id)
    .bind(meta_key)
    .fetch_optional(&db.pool)
    .await?;
    if let Some(id) = existing {
        crate::db::raw_query(format!("UPDATE {um} SET meta_value = ? WHERE umeta_id = ?"))
            .bind(meta_value)
            .bind(id)
            .execute(&db.pool)
            .await?;
    } else {
        crate::db::raw_query(format!(
            "INSERT INTO {um} (user_id, meta_key, meta_value) VALUES (?, ?, ?)"
        ))
        .bind(user_id)
        .bind(meta_key)
        .bind(meta_value)
        .execute(&db.pool)
        .await?;
    }
    Ok(())
}

pub async fn mark_all_read(db: &Db, user_id: i64) -> Result<(), sqlx::Error> {
    let now = Utc::now().format("%Y-%m-%d %H:%M:%S").to_string();
    upsert_usermeta(db, user_id, "asgarosforum_unread_cleared", &now).await?;
    upsert_usermeta(db, user_id, "asgarosforum_unread_topics", "a:0:{}").await?;
    Ok(())
}

pub async fn mark_topic_read(db: &Db, user_id: i64, topic_id: i64) -> Result<(), sqlx::Error> {
    let um = db.table("usermeta");
    let raw = crate::db::raw_scalar::<String>(format!(
        "SELECT meta_value FROM {um} WHERE user_id = ? AND meta_key = 'asgarosforum_unread_topics' LIMIT 1"
    ))
    .bind(user_id)
    .fetch_optional(&db.pool)
    .await?;

    let mut map: BTreeMap<i64, String> = BTreeMap::new();
    if let Some(s) = raw
        && let Some(parsed) = php_serialize::unserialize(&s)
        && let Some(entries) = parsed.as_array()
    {
        for (k, v) in entries {
            if let (Some(tid), Some(dt)) = (k.as_i64(), v.as_str()) {
                map.insert(tid, dt.to_owned());
            }
        }
    }
    let now = Utc::now().format("%Y-%m-%d %H:%M:%S").to_string();
    map.insert(topic_id, now);
    // Keep map bounded to latest 500 topics
    while map.len() > 500 {
        if let Some(first_key) = map.keys().next().copied() {
            map.remove(&first_key);
        } else {
            break;
        }
    }
    let encoded = php_serialize::serialize_int_map(&map);
    upsert_usermeta(db, user_id, "asgarosforum_unread_topics", &encoded).await
}

pub async fn increment_topic_views(db: &Db, topic_id: i64) -> Result<(), sqlx::Error> {
    let t_tbl = db.table("forum_topics");
    crate::db::raw_query(format!("UPDATE {t_tbl} SET views = views + 1 WHERE id = ?"))
        .bind(topic_id)
        .execute(&db.pool)
        .await?;
    Ok(())
}

pub async fn set_user_ban(db: &Db, target_user_id: i64, ban: bool) -> Result<(), sqlx::Error> {
    let role = if ban { "banned" } else { "normal" };
    upsert_usermeta(db, target_user_id, "asgarosforum_role", role).await
}

const APDA_MEMBER_ROLES: [&str; 2] = ["subscriber", "private_side_viewer"];

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum GrantPermissionsError {
    Denied,
    Unavailable,
    Failed,
}

/// Grant APDA member permissions (WordPress roles `subscriber` + `private_side_viewer`
/// and `apda-members` Asgaros Forum usergroup), matching `AsgarosForumApdaSiteAssets::grant_member_permissions`.
pub async fn grant_member_permissions(
    db: &Db,
    snapshot: &SiteSnapshot,
    target_user_id: i64,
) -> Result<i64, GrantPermissionsError> {
    if target_user_id <= 0 {
        return Err(GrantPermissionsError::Denied);
    }

    let u_tbl = db.table("users");
    let exists: Option<i64> =
        crate::db::raw_scalar(format!("SELECT ID FROM {u_tbl} WHERE ID = ? LIMIT 1"))
            .bind(target_user_id)
            .fetch_optional(&db.pool)
            .await
            .map_err(|_| GrantPermissionsError::Failed)?;
    if exists.is_none() {
        return Err(GrantPermissionsError::Denied);
    }

    let um_tbl = db.table("usermeta");
    let cap_key = format!("{}capabilities", db.prefix);
    let raw_caps: Option<String> = crate::db::raw_scalar(format!(
        "SELECT meta_value FROM {um_tbl} WHERE user_id = ? AND meta_key = ? LIMIT 1"
    ))
    .bind(target_user_id)
    .bind(&cap_key)
    .fetch_optional(&db.pool)
    .await
    .map_err(|_| GrantPermissionsError::Failed)?;

    let mut entries: Vec<(php_serialize::PhpValue, php_serialize::PhpValue)> = raw_caps
        .as_deref()
        .and_then(php_serialize::unserialize)
        .and_then(|v| match v {
            php_serialize::PhpValue::Array(arr) => Some(arr),
            _ => None,
        })
        .unwrap_or_default();

    let is_target_site_admin = entries
        .iter()
        .any(|(k, v)| k.as_str() == Some("administrator") && v.as_bool().unwrap_or(false));
    if is_target_site_admin {
        return Err(GrantPermissionsError::Denied);
    }

    let Some(group) = snapshot.apda_members_group() else {
        return Err(GrantPermissionsError::Unavailable);
    };

    // Ensure both roles exist in wp_user_roles before modifying the target account.
    let opt_tbl = db.table("options");
    let roles_key = format!("{}user_roles", db.prefix);
    let raw_roles: Option<String> = crate::db::raw_scalar(format!(
        "SELECT option_value FROM {opt_tbl} WHERE option_name = ? LIMIT 1"
    ))
    .bind(&roles_key)
    .fetch_optional(&db.pool)
    .await
    .map_err(|_| GrantPermissionsError::Failed)?;
    let parsed_roles = raw_roles.as_deref().and_then(php_serialize::unserialize);
    let roles_available = parsed_roles.as_ref().is_some_and(|roles| {
        APDA_MEMBER_ROLES
            .iter()
            .all(|role| roles.get(role).is_some())
    });
    if !roles_available {
        return Err(GrantPermissionsError::Unavailable);
    }

    // 1. Add user to apda-members usergroup idempotently.
    let tr_tbl = db.table("term_relationships");
    let tt_tbl = db.table("term_taxonomy");
    let already_member: i64 = crate::db::raw_scalar(format!(
        "SELECT COUNT(*) FROM {tr_tbl} WHERE object_id = ? AND term_taxonomy_id = ?"
    ))
    .bind(target_user_id)
    .bind(group.term_taxonomy_id)
    .fetch_one(&db.pool)
    .await
    .map_err(|_| GrantPermissionsError::Failed)?;

    if already_member == 0 {
        crate::db::raw_query(format!(
            "INSERT INTO {tr_tbl} (object_id, term_taxonomy_id, term_order) VALUES (?, ?, 0)"
        ))
        .bind(target_user_id)
        .bind(group.term_taxonomy_id)
        .execute(&db.pool)
        .await
        .map_err(|_| GrantPermissionsError::Failed)?;

        let new_count: i64 = crate::db::raw_scalar(format!(
            "SELECT COUNT(*) FROM {tr_tbl} WHERE term_taxonomy_id = ?"
        ))
        .bind(group.term_taxonomy_id)
        .fetch_one(&db.pool)
        .await
        .map_err(|_| GrantPermissionsError::Failed)?;

        crate::db::raw_query(format!(
            "UPDATE {tt_tbl} SET count = ? WHERE term_taxonomy_id = ?"
        ))
        .bind(new_count)
        .bind(group.term_taxonomy_id)
        .execute(&db.pool)
        .await
        .map_err(|_| GrantPermissionsError::Failed)?;
    }

    // 2. Add subscriber + private_side_viewer roles additively to wp_capabilities.
    for role in APDA_MEMBER_ROLES {
        if let Some((_, val)) = entries.iter_mut().find(|(k, _)| k.as_str() == Some(role)) {
            *val = php_serialize::PhpValue::Bool(true);
        } else {
            entries.push((
                php_serialize::PhpValue::String(role.to_owned()),
                php_serialize::PhpValue::Bool(true),
            ));
        }
    }
    let encoded_caps = php_serialize::serialize(&php_serialize::PhpValue::Array(entries));
    upsert_usermeta(db, target_user_id, &cap_key, &encoded_caps)
        .await
        .map_err(|_| GrantPermissionsError::Failed)?;

    Ok(group.id)
}

/// Best-effort invalidation of WordPress Redis Object Cache keys for a user whose
/// roles/usergroups were updated from Rust so wp-admin immediately sees the new state.
pub async fn invalidate_wp_redis_user_cache(target_user_id: i64, group_term_id: i64) {
    use tokio::{
        io::AsyncWriteExt,
        net::TcpStream,
        time::{Duration, timeout},
    };

    let keys = [
        format!("wp:user_meta:{target_user_id}"),
        format!("wp:users:{target_user_id}"),
        format!("wp:asgarosforum-usergroup_relationships:{target_user_id}"),
        format!("wp:terms:{group_term_id}"),
        format!("wp:term_meta:{group_term_id}"),
    ];
    let mut cmd = format!("*{}\r\n$6\r\nUNLINK\r\n", keys.len() + 1);
    for key in &keys {
        cmd.push_str(&format!("${}\r\n{key}\r\n", key.len()));
    }
    let _ = timeout(Duration::from_millis(150), async {
        if let Ok(mut stream) = TcpStream::connect("127.0.0.1:6379").await {
            let _ = stream.write_all(cmd.as_bytes()).await;
            let _ = stream.shutdown().await;
        }
    })
    .await;
}
