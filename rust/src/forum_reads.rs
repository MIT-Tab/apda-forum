//! O(1)-query-budget read queries for all APDA Forum views.

use std::collections::HashMap;

use chrono::{Duration, Utc};
use serde::Serialize;
use sqlx::Row;

use crate::{
    auth::{CurrentUser, gravatar_url},
    content,
    db::Db,
    options::{CategoryMeta, SiteSnapshot},
    permissions, php_serialize,
    reactions::{self, ReactionPill},
    results_profile::ResultsDebaterLink,
};

#[derive(Debug, Clone, Serialize)]
pub struct ForumRow {
    pub id: i64,
    pub name: String,
    pub slug: String,
    pub description: String,
    pub parent_id: i64,
    pub parent_forum: i64,
    pub sort: i64,
    pub status: String,
    pub icon: String,
    pub icon_key: String,
    pub topic_count: i64,
    pub post_count: i64,
    pub last_post_id: Option<i64>,
    pub last_topic_id: Option<i64>,
    pub last_topic_slug: String,
    pub last_topic_name: String,
    pub last_post_date: String,
    pub last_post_rel: String,
    pub last_author_id: i64,
    pub last_author_name: String,
    pub last_author_slug: String,
    pub last_author_color: String,
    pub subforums: Vec<SubforumLink>,
}

pub fn normalize_forum_icon(raw_icon: &str, status: &str) -> String {
    if status == "closed" {
        return "lock".to_owned();
    }
    let lower = raw_icon.to_ascii_lowercase();
    if lower.contains("bullhorn") {
        "bullhorn".to_owned()
    } else if lower.contains("university") || lower.contains("landmark") {
        "university".to_owned()
    } else if lower.contains("gavel") {
        "gavel".to_owned()
    } else if lower.contains("hand") {
        "hand".to_owned()
    } else if lower.contains("users") {
        "users".to_owned()
    } else if lower.contains("gamepad") {
        "gamepad".to_owned()
    } else if lower.contains("book") {
        "book".to_owned()
    } else if lower.contains("lock") {
        "lock".to_owned()
    } else {
        "comments".to_owned()
    }
}

#[derive(Debug, Clone, Serialize)]
pub struct SubforumLink {
    pub id: i64,
    pub name: String,
    pub slug: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct CategoryBlock {
    pub id: i64,
    pub name: String,
    pub slug: String,
    pub forums: Vec<ForumRow>,
}

#[derive(Debug, Clone, Serialize)]
pub struct ForumStats {
    pub topics: i64,
    pub posts: i64,
    pub users: i64,
    pub newest_member_name: String,
    pub newest_member_slug: String,
    pub online_count: usize,
    pub online_users: Vec<OnlineUser>,
}

#[derive(Debug, Clone, Serialize)]
pub struct OnlineUser {
    pub id: i64,
    pub name: String,
    pub slug: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct OverviewData {
    pub categories: Vec<CategoryBlock>,
    pub stats: ForumStats,
}

/// Load overview categories, forums, subforums, last posts, and stats in 5 O(1) batched queries.
fn unslash_col(r: &sqlx::any::AnyRow, col: &str) -> String {
    content::strip_slashes(&r.try_get::<String, _>(col).unwrap_or_default())
}

pub async fn load_overview(
    db: &Db,
    snapshot: &SiteSnapshot,
    accessible_cats: &[i64],
) -> Result<OverviewData, sqlx::Error> {
    if accessible_cats.is_empty() {
        return Ok(OverviewData {
            categories: Vec::new(),
            stats: load_stats(db).await?,
        });
    }

    let ph = vec!["?"; accessible_cats.len()].join(",");
    let f_tbl = db.table("forum_forums");
    let t_tbl = db.table("forum_topics");
    let p_tbl = db.table("forum_posts");
    let u_tbl = db.table("users");

    // Query 1: all forums in accessible categories.
    let f_sql = format!(
        "SELECT id, name, parent_id, parent_forum, description, icon, sort, slug, forum_status \
         FROM {f_tbl} WHERE parent_id IN ({ph}) ORDER BY sort ASC, id ASC"
    );
    let mut fq = crate::db::raw_query(f_sql);
    for cid in accessible_cats {
        fq = fq.bind(*cid);
    }
    let forum_rows = fq.fetch_all(&db.pool).await?;

    let mut forum_ids = Vec::with_capacity(forum_rows.len());
    let mut raw_forums: Vec<ForumRow> = Vec::with_capacity(forum_rows.len());
    for r in forum_rows {
        let id: i64 = r.try_get("id")?;
        let status: String = r
            .try_get::<String, _>("forum_status")
            .unwrap_or_else(|_| "normal".to_owned());
        let icon: String = r.try_get("icon").unwrap_or_default();
        let icon_key = normalize_forum_icon(&icon, &status);
        forum_ids.push(id);
        raw_forums.push(ForumRow {
            id,
            name: unslash_col(&r, "name"),
            slug: r.try_get("slug").unwrap_or_default(),
            description: unslash_col(&r, "description"),
            parent_id: r.try_get("parent_id")?,
            parent_forum: r.try_get("parent_forum")?,
            sort: r.try_get("sort").unwrap_or(0),
            status,
            icon,
            icon_key,
            topic_count: 0,
            post_count: 0,
            last_post_id: None,
            last_topic_id: None,
            last_topic_slug: String::new(),
            last_topic_name: String::new(),
            last_post_date: String::new(),
            last_post_rel: String::new(),
            last_author_id: 0,
            last_author_name: String::new(),
            last_author_slug: String::new(),
            last_author_color: String::new(),
            subforums: Vec::new(),
        });
    }

    if !forum_ids.is_empty() {
        let fph = vec!["?"; forum_ids.len()].join(",");

        // Query 2: topic counts per forum (uses parent_approved_id index).
        let tc_sql = format!(
            "SELECT parent_id AS forum_id, COUNT(*) AS cnt \
             FROM {t_tbl} WHERE parent_id IN ({fph}) AND approved = 1 GROUP BY parent_id"
        );
        let mut tcq = crate::db::raw_query(tc_sql);
        for fid in &forum_ids {
            tcq = tcq.bind(*fid);
        }
        let mut topic_counts: HashMap<i64, i64> = HashMap::new();
        for r in tcq.fetch_all(&db.pool).await? {
            let fid: i64 = r.try_get("forum_id")?;
            let cnt: i64 = r.try_get("cnt")?;
            topic_counts.insert(fid, cnt);
        }

        // Query 3: post counts & max post id per forum (uses forum_id_id composite index!).
        let pc_sql = format!(
            "SELECT forum_id, COUNT(*) AS cnt, MAX(id) AS max_id \
             FROM {p_tbl} WHERE forum_id IN ({fph}) GROUP BY forum_id"
        );
        let mut pcq = crate::db::raw_query(pc_sql);
        for fid in &forum_ids {
            pcq = pcq.bind(*fid);
        }
        let mut post_counts: HashMap<i64, i64> = HashMap::new();
        let mut max_post_ids: HashMap<i64, i64> = HashMap::new();
        let mut last_ids: Vec<i64> = Vec::new();
        for r in pcq.fetch_all(&db.pool).await? {
            let fid: i64 = r.try_get("forum_id")?;
            let cnt: i64 = r.try_get("cnt")?;
            let max_id: Option<i64> = r.try_get("max_id").ok();
            post_counts.insert(fid, cnt);
            if let Some(pid) = max_id
                && pid > 0
            {
                max_post_ids.insert(fid, pid);
                last_ids.push(pid);
            }
        }

        // Query 4: fetch exact last-post + topic + author metadata by PRIMARY KEY IN (...).
        struct LastPostMeta {
            topic_id: i64,
            topic_slug: String,
            topic_name: String,
            post_date: String,
            author_id: i64,
            author_name: String,
            author_slug: String,
            author_ug_id: Option<i64>,
        }
        let mut last_post_meta: HashMap<i64, LastPostMeta> = HashMap::new();
        if !last_ids.is_empty() {
            let lph = vec!["?"; last_ids.len()].join(",");
            let date_expr = db.date_text("p.date");
            let tr_tbl = db.table("term_relationships");
            let tt_tbl = db.table("term_taxonomy");
            let lp_sql = format!(
                "SELECT p.id, p.parent_id AS topic_id, {date_expr} AS post_date, p.author_id, \
                        t.name AS topic_name, t.slug AS topic_slug, \
                        COALESCE(u.display_name, u.user_login, 'Deleted User') AS author_name, \
                        COALESCE(u.user_nicename, '') AS author_slug, \
                        (SELECT tt.term_id FROM {tr_tbl} tr \
                         INNER JOIN {tt_tbl} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id \
                         WHERE tr.object_id = p.author_id AND tt.taxonomy = 'asgarosforum-usergroup' \
                         ORDER BY tt.term_id ASC LIMIT 1) AS author_ug_id \
                 FROM {p_tbl} p \
                 INNER JOIN {t_tbl} t ON t.id = p.parent_id \
                 LEFT JOIN {u_tbl} u ON u.ID = p.author_id \
                 WHERE p.id IN ({lph})"
            );
            let mut lpq = crate::db::raw_query(lp_sql);
            for pid in &last_ids {
                lpq = lpq.bind(*pid);
            }
            for r in lpq.fetch_all(&db.pool).await? {
                let pid: i64 = r.try_get("id")?;
                last_post_meta.insert(
                    pid,
                    LastPostMeta {
                        topic_id: r.try_get("topic_id")?,
                        topic_name: unslash_col(&r, "topic_name"),
                        topic_slug: r.try_get("topic_slug").unwrap_or_default(),
                        post_date: r.try_get("post_date").unwrap_or_default(),
                        author_id: r.try_get("author_id").unwrap_or(0),
                        author_name: r.try_get("author_name").unwrap_or_default(),
                        author_slug: r.try_get("author_slug").unwrap_or_default(),
                        author_ug_id: r.try_get::<Option<i64>, _>("author_ug_id").ok().flatten(),
                    },
                );
            }
        }

        for f in &mut raw_forums {
            f.topic_count = topic_counts.get(&f.id).copied().unwrap_or(0);
            f.post_count = post_counts.get(&f.id).copied().unwrap_or(0);
            if let Some(&pid) = max_post_ids.get(&f.id)
                && let Some(lp) = last_post_meta.get(&pid)
            {
                f.last_post_id = Some(pid);
                f.last_topic_id = Some(lp.topic_id);
                f.last_topic_slug = lp.topic_slug.clone();
                f.last_topic_name = lp.topic_name.clone();
                f.last_post_rel = content::format_relative_time(&lp.post_date);
                f.last_post_date = lp.post_date.clone();
                f.last_author_id = lp.author_id;
                f.last_author_name = lp.author_name.clone();
                f.last_author_slug = if lp.author_slug.is_empty() {
                    lp.author_id.to_string()
                } else {
                    lp.author_slug.clone()
                };
                if let Some(ug_id) = lp.author_ug_id
                    && let Some(ug) = snapshot.usergroups.get(&ug_id)
                    && ug.visibility != "hidden"
                {
                    f.last_author_color = ug.color.clone();
                }
            }
        }
    }

    // Group subforums under their parent forum and roll up counts.
    let mut sub_by_parent: HashMap<i64, Vec<SubforumLink>> = HashMap::new();
    let mut sub_counts: HashMap<i64, (i64, i64)> = HashMap::new();
    for f in &raw_forums {
        if f.parent_forum > 0 {
            sub_by_parent
                .entry(f.parent_forum)
                .or_default()
                .push(SubforumLink {
                    id: f.id,
                    name: f.name.clone(),
                    slug: f.slug.clone(),
                });
            let entry = sub_counts.entry(f.parent_forum).or_insert((0, 0));
            entry.0 += f.topic_count;
            entry.1 += f.post_count;
        }
    }

    let mut forums_by_cat: HashMap<i64, Vec<ForumRow>> = HashMap::new();
    for mut f in raw_forums {
        if f.parent_forum > 0 {
            continue;
        }
        if let Some(subs) = sub_by_parent.remove(&f.id) {
            f.subforums = subs;
        }
        if let Some((st, sp)) = sub_counts.get(&f.id) {
            f.topic_count += *st;
            f.post_count += *sp;
        }
        forums_by_cat.entry(f.parent_id).or_default().push(f);
    }

    let mut categories = Vec::new();
    for cat in &snapshot.categories {
        if !accessible_cats.contains(&cat.id) {
            continue;
        }
        let forums = forums_by_cat.remove(&cat.id).unwrap_or_default();
        if !forums.is_empty() {
            categories.push(CategoryBlock {
                id: cat.id,
                name: cat.name.clone(),
                slug: cat.slug.clone(),
                forums,
            });
        }
    }

    let stats = load_stats(db).await?;
    Ok(OverviewData { categories, stats })
}

pub async fn load_stats(db: &Db) -> Result<ForumStats, sqlx::Error> {
    let t_tbl = db.table("forum_topics");
    let p_tbl = db.table("forum_posts");
    let u_tbl = db.table("users");
    let um_tbl = db.table("usermeta");

    let counts_sql = format!(
        "SELECT \
            (SELECT COUNT(*) FROM {t_tbl} WHERE approved = 1) AS topics, \
            (SELECT COUNT(*) FROM {p_tbl}) AS posts, \
            (SELECT COUNT(*) FROM {u_tbl}) AS users"
    );
    let crow = crate::db::raw_query(counts_sql).fetch_one(&db.pool).await?;
    let topics: i64 = crow.try_get("topics").unwrap_or(0);
    let posts: i64 = crow.try_get("posts").unwrap_or(0);
    let users: i64 = crow.try_get("users").unwrap_or(0);

    let newest_sql = format!(
        "SELECT ID, display_name, user_login, user_nicename FROM {u_tbl} ORDER BY ID DESC LIMIT 1"
    );
    let (newest_member_name, newest_member_slug) = if let Some(r) = crate::db::raw_query(newest_sql)
        .fetch_optional(&db.pool)
        .await?
    {
        let id: i64 = r.try_get("ID")?;
        let dn: String = r.try_get("display_name").unwrap_or_default();
        let ul: String = r.try_get("user_login").unwrap_or_default();
        let un: String = r.try_get("user_nicename").unwrap_or_default();
        (
            if dn.trim().is_empty() { ul } else { dn },
            if un.is_empty() { id.to_string() } else { un },
        )
    } else {
        (String::new(), String::new())
    };

    let cutoff = (Utc::now() - Duration::minutes(10))
        .format("%Y-%m-%d %H:%M:%S")
        .to_string();
    let online_sql = format!(
        "SELECT u.ID, u.display_name, u.user_login, u.user_nicename \
         FROM {um_tbl} um INNER JOIN {u_tbl} u ON u.ID = um.user_id \
         WHERE um.meta_key = 'asgarosforum_online_timestamp' AND um.meta_value >= ? \
         ORDER BY um.meta_value DESC LIMIT 30"
    );
    let mut online_users = Vec::new();
    for r in crate::db::raw_query(online_sql)
        .bind(&cutoff)
        .fetch_all(&db.pool)
        .await?
    {
        let id: i64 = r.try_get("ID")?;
        let dn: String = r.try_get("display_name").unwrap_or_default();
        let ul: String = r.try_get("user_login").unwrap_or_default();
        let un: String = r.try_get("user_nicename").unwrap_or_default();
        online_users.push(OnlineUser {
            id,
            name: if dn.trim().is_empty() { ul } else { dn },
            slug: if un.is_empty() { id.to_string() } else { un },
        });
    }

    Ok(ForumStats {
        topics,
        posts,
        users,
        newest_member_name,
        newest_member_slug,
        online_count: online_users.len(),
        online_users,
    })
}

#[derive(Debug, Clone, Serialize)]
pub struct TopicListItem {
    pub id: i64,
    pub name: String,
    pub slug: String,
    pub forum_id: i64,
    pub forum_name: String,
    pub forum_slug: String,
    pub author_id: i64,
    pub author_name: String,
    pub author_slug: String,
    pub views: i64,
    pub sticky: i64,
    pub closed: bool,
    pub approved: bool,
    pub answers: i64,
    pub pages: i64,
    pub last_post_id: i64,
    pub last_post_date: String,
    pub last_post_rel: String,
    pub last_author_name: String,
    pub last_author_slug: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct ForumViewData {
    pub category: CategoryMeta,
    pub forum: ForumRow,
    pub parent_forum: Option<SubforumLink>,
    pub subforums: Vec<ForumRow>,
    pub sticky_topics: Vec<TopicListItem>,
    pub topics: Vec<TopicListItem>,
    pub page: i64,
    pub total_pages: i64,
    pub total_topics: i64,
}

pub async fn find_forum_by_slug_or_id(
    db: &Db,
    slug_or_id: &str,
) -> Result<Option<ForumRow>, sqlx::Error> {
    let f_tbl = db.table("forum_forums");
    let row = if let Ok(id) = slug_or_id.parse::<i64>() {
        crate::db::raw_query(format!(
            "SELECT id, name, parent_id, parent_forum, description, icon, sort, slug, forum_status \
             FROM {f_tbl} WHERE id = ? LIMIT 1"
        ))
        .bind(id)
        .fetch_optional(&db.pool)
        .await?
    } else {
        crate::db::raw_query(format!(
            "SELECT id, name, parent_id, parent_forum, description, icon, sort, slug, forum_status \
             FROM {f_tbl} WHERE slug IN (?, ?) LIMIT 1"
        ))
        .bind(slug_or_id)
        .bind(crate::content::wp_stored_slug(slug_or_id).unwrap_or_else(|| slug_or_id.to_owned()))
        .fetch_optional(&db.pool)
        .await?
    };

    let Some(r) = row else {
        return Ok(None);
    };
    let status: String = r
        .try_get::<String, _>("forum_status")
        .unwrap_or_else(|_| "normal".to_owned());
    let icon: String = r.try_get("icon").unwrap_or_default();
    let icon_key = normalize_forum_icon(&icon, &status);
    Ok(Some(ForumRow {
        id: r.try_get("id")?,
        name: unslash_col(&r, "name"),
        slug: r.try_get("slug").unwrap_or_default(),
        description: unslash_col(&r, "description"),
        parent_id: r.try_get("parent_id")?,
        parent_forum: r.try_get("parent_forum")?,
        sort: r.try_get("sort").unwrap_or(0),
        status,
        icon,
        icon_key,
        topic_count: 0,
        post_count: 0,
        last_post_id: None,
        last_topic_id: None,
        last_topic_slug: String::new(),
        last_topic_name: String::new(),
        last_post_date: String::new(),
        last_post_rel: String::new(),
        last_author_id: 0,
        last_author_name: String::new(),
        last_author_slug: String::new(),
        last_author_color: String::new(),
        subforums: Vec::new(),
    }))
}

pub async fn load_forum_view(
    db: &Db,
    snapshot: &SiteSnapshot,
    forum: ForumRow,
    page: i64,
    user: Option<&CurrentUser>,
) -> Result<Option<ForumViewData>, sqlx::Error> {
    let Some(category) = snapshot.category_by_id(forum.parent_id).cloned() else {
        return Ok(None);
    };
    if !permissions::can_access_forum(snapshot, forum.parent_id, &forum.status, user) {
        return Ok(None);
    }

    let f_tbl = db.table("forum_forums");
    let t_tbl = db.table("forum_topics");
    let p_tbl = db.table("forum_posts");
    let u_tbl = db.table("users");

    let parent_forum = if forum.parent_forum > 0 {
        crate::db::raw_query(format!(
            "SELECT id, name, slug FROM {f_tbl} WHERE id = ? LIMIT 1"
        ))
        .bind(forum.parent_forum)
        .fetch_optional(&db.pool)
        .await?
        .map(|r| SubforumLink {
            id: r.try_get("id").unwrap_or(0),
            name: unslash_col(&r, "name"),
            slug: r.try_get("slug").unwrap_or_default(),
        })
    } else {
        None
    };

    // Subforums of this forum
    let sub_rows = crate::db::raw_query(format!(
        "SELECT id, name, parent_id, parent_forum, description, icon, sort, slug, forum_status \
         FROM {f_tbl} WHERE parent_forum = ? ORDER BY sort ASC, id ASC"
    ))
    .bind(forum.id)
    .fetch_all(&db.pool)
    .await?;
    let mut subforums = Vec::with_capacity(sub_rows.len());
    for r in sub_rows {
        let sf_id: i64 = r.try_get("id")?;
        let sf_tc: i64 = crate::db::raw_scalar(format!(
            "SELECT COUNT(*) FROM {t_tbl} WHERE parent_id = ? AND approved = 1"
        ))
        .bind(sf_id)
        .fetch_one(&db.pool)
        .await?;
        let sf_pc: i64 =
            crate::db::raw_scalar(format!("SELECT COUNT(*) FROM {p_tbl} WHERE forum_id = ?"))
                .bind(sf_id)
                .fetch_one(&db.pool)
                .await?;
        let sf_status: String = r
            .try_get::<String, _>("forum_status")
            .unwrap_or_else(|_| "normal".to_owned());
        let sf_icon: String = r.try_get("icon").unwrap_or_default();
        let sf_icon_key = normalize_forum_icon(&sf_icon, &sf_status);
        subforums.push(ForumRow {
            id: sf_id,
            name: unslash_col(&r, "name"),
            slug: r.try_get("slug").unwrap_or_default(),
            description: unslash_col(&r, "description"),
            parent_id: r.try_get("parent_id")?,
            parent_forum: r.try_get("parent_forum")?,
            sort: r.try_get("sort").unwrap_or(0),
            status: sf_status,
            icon: sf_icon,
            icon_key: sf_icon_key,
            topic_count: sf_tc,
            post_count: sf_pc,
            last_post_id: None,
            last_topic_id: None,
            last_topic_slug: String::new(),
            last_topic_name: String::new(),
            last_post_date: String::new(),
            last_post_rel: String::new(),
            last_author_id: 0,
            last_author_name: String::new(),
            last_author_slug: String::new(),
            last_author_color: String::new(),
            subforums: Vec::new(),
        });
    }

    let is_mod = user.is_some_and(|u| u.is_moderator);
    let private_filter = if forum.status == "private" && !is_mod {
        format!(" AND t.author_id = {}", user.map_or(-1, |u| u.id))
    } else {
        String::new()
    };
    let approved_filter = if is_mod { "" } else { " AND t.approved = 1" };

    // Total non-sticky topics for pagination
    let total_topics: i64 = crate::db::raw_scalar(format!(
        "SELECT COUNT(*) FROM {t_tbl} t WHERE t.parent_id = ? AND t.sticky = 0{approved_filter}{private_filter}"
    ))
    .bind(forum.id)
    .fetch_one(&db.pool)
    .await?;

    let per_page = snapshot.options.topics_per_page.max(1);
    let total_pages = ((total_topics + per_page - 1) / per_page).max(1);
    let page = page.clamp(1, total_pages);
    let offset = (page - 1) * per_page;

    // Fetch sticky topics on page 1
    let sticky_topics = if page == 1 {
        let sticky_sql = format!(
            "SELECT t.id, t.name, t.slug, t.parent_id, t.author_id, t.views, t.sticky, t.closed, t.approved, \
                    (SELECT MAX(p.id) FROM {p_tbl} p WHERE p.parent_id = t.id) AS last_post_id, \
                    (SELECT COUNT(*) FROM {p_tbl} p WHERE p.parent_id = t.id) AS post_count \
             FROM {t_tbl} t \
             WHERE (t.parent_id = ? AND t.sticky = 1{approved_filter}{private_filter}) \
                OR (t.sticky = 2{approved_filter}) \
             ORDER BY t.sticky DESC, last_post_id DESC LIMIT 50"
        );
        let srows = crate::db::raw_query(sticky_sql)
            .bind(forum.id)
            .fetch_all(&db.pool)
            .await?;
        hydrate_topic_list(
            db,
            snapshot,
            srows,
            &forum.name,
            &forum.slug,
            &p_tbl,
            &u_tbl,
        )
        .await?
    } else {
        Vec::new()
    };

    // Fetch paginated normal topics sorted by latest post ID DESC
    let topics_sql = format!(
        "SELECT t.id, t.name, t.slug, t.parent_id, t.author_id, t.views, t.sticky, t.closed, t.approved, \
                MAX(p.id) AS last_post_id, COUNT(p.id) AS post_count \
         FROM {t_tbl} t \
         LEFT JOIN {p_tbl} p ON p.parent_id = t.id \
         WHERE t.parent_id = ? AND t.sticky = 0{approved_filter}{private_filter} \
         GROUP BY t.id \
         ORDER BY last_post_id DESC, t.id DESC \
         LIMIT ? OFFSET ?"
    );
    let trows = crate::db::raw_query(topics_sql)
        .bind(forum.id)
        .bind(per_page)
        .bind(offset)
        .fetch_all(&db.pool)
        .await?;
    let topics = hydrate_topic_list(
        db,
        snapshot,
        trows,
        &forum.name,
        &forum.slug,
        &p_tbl,
        &u_tbl,
    )
    .await?;

    Ok(Some(ForumViewData {
        category,
        forum,
        parent_forum,
        subforums,
        sticky_topics,
        topics,
        page,
        total_pages,
        total_topics,
    }))
}

async fn hydrate_topic_list(
    db: &Db,
    snapshot: &SiteSnapshot,
    rows: Vec<sqlx::any::AnyRow>,
    forum_name: &str,
    forum_slug: &str,
    p_tbl: &str,
    u_tbl: &str,
) -> Result<Vec<TopicListItem>, sqlx::Error> {
    if rows.is_empty() {
        return Ok(Vec::new());
    }
    let posts_per_page = snapshot.options.posts_per_page.max(1);
    let mut last_post_ids = Vec::new();
    let mut author_ids = Vec::new();
    let mut items = Vec::with_capacity(rows.len());

    for r in rows {
        let id: i64 = r.try_get("id")?;
        let author_id: i64 = r.try_get("author_id").unwrap_or(0);
        let last_post_id: i64 = r
            .try_get::<Option<i64>, _>("last_post_id")
            .ok()
            .flatten()
            .unwrap_or(0);
        let post_count: i64 = r.try_get("post_count").unwrap_or(1);
        if author_id > 0 {
            author_ids.push(author_id);
        }
        if last_post_id > 0 {
            last_post_ids.push(last_post_id);
        }
        items.push(TopicListItem {
            id,
            name: unslash_col(&r, "name"),
            slug: r.try_get("slug").unwrap_or_default(),
            forum_id: r.try_get("parent_id").unwrap_or(0),
            forum_name: forum_name.to_owned(),
            forum_slug: forum_slug.to_owned(),
            author_id,
            author_name: "Deleted User".to_owned(),
            author_slug: author_id.to_string(),
            views: r.try_get("views").unwrap_or(0),
            sticky: r.try_get("sticky").unwrap_or(0),
            closed: r.try_get::<i64, _>("closed").unwrap_or(0) != 0,
            approved: r.try_get::<i64, _>("approved").unwrap_or(1) != 0,
            answers: (post_count - 1).max(0),
            pages: ((post_count + posts_per_page - 1) / posts_per_page).max(1),
            last_post_id,
            last_post_date: String::new(),
            last_post_rel: String::new(),
            last_author_name: String::new(),
            last_author_slug: String::new(),
        });
    }

    // Batch fetch last posts
    let mut lp_map: HashMap<i64, (String, i64)> = HashMap::new();
    if !last_post_ids.is_empty() {
        last_post_ids.sort_unstable();
        last_post_ids.dedup();
        let lph = vec!["?"; last_post_ids.len()].join(",");
        let date_expr = db.date_text("date");
        let sql = format!(
            "SELECT id, {date_expr} AS post_date, author_id FROM {p_tbl} WHERE id IN ({lph})"
        );
        let mut q = crate::db::raw_query(sql);
        for pid in &last_post_ids {
            q = q.bind(*pid);
        }
        for r in q.fetch_all(&db.pool).await? {
            let pid: i64 = r.try_get("id")?;
            let dt: String = r.try_get("post_date").unwrap_or_default();
            let aid: i64 = r.try_get("author_id").unwrap_or(0);
            if aid > 0 {
                author_ids.push(aid);
            }
            lp_map.insert(pid, (dt, aid));
        }
    }

    // Batch fetch all referenced authors
    let user_map = load_basic_users(db, &mut author_ids, u_tbl).await?;
    for item in &mut items {
        if let Some((dn, slug)) = user_map.get(&item.author_id) {
            item.author_name = dn.clone();
            item.author_slug = slug.clone();
        }
        if let Some((dt, aid)) = lp_map.get(&item.last_post_id) {
            item.last_post_date = dt.clone();
            item.last_post_rel = content::format_relative_time(dt);
            if let Some((dn, slug)) = user_map.get(aid) {
                item.last_author_name = dn.clone();
                item.last_author_slug = slug.clone();
            }
        }
    }

    Ok(items)
}

async fn load_basic_users(
    db: &Db,
    ids: &mut Vec<i64>,
    u_tbl: &str,
) -> Result<HashMap<i64, (String, String)>, sqlx::Error> {
    let mut out = HashMap::new();
    ids.sort_unstable();
    ids.dedup();
    if ids.is_empty() {
        return Ok(out);
    }
    let ph = vec!["?"; ids.len()].join(",");
    let sql = format!(
        "SELECT ID, display_name, user_login, user_nicename FROM {u_tbl} WHERE ID IN ({ph})"
    );
    let mut q = crate::db::raw_query(sql);
    for id in ids.iter() {
        q = q.bind(*id);
    }
    for r in q.fetch_all(&db.pool).await? {
        let id: i64 = r.try_get("ID")?;
        let dn: String = r.try_get("display_name").unwrap_or_default();
        let ul: String = r.try_get("user_login").unwrap_or_default();
        let un: String = r.try_get("user_nicename").unwrap_or_default();
        out.insert(
            id,
            (
                if dn.trim().is_empty() { ul } else { dn },
                if un.is_empty() { id.to_string() } else { un },
            ),
        );
    }
    Ok(out)
}

#[derive(Debug, Clone, Serialize)]
pub struct AttachmentView {
    pub filename: String,
    pub url: String,
    pub is_image: bool,
}

#[derive(Debug, Clone, Serialize)]
pub struct UsergroupBadge {
    pub name: String,
    pub color: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct PostAuthorCard {
    pub id: i64,
    pub name: String,
    pub slug: String,
    pub avatar_url: String,
    pub role_label: String,
    pub is_admin: bool,
    pub is_site_admin: bool,
    pub is_banned: bool,
    pub is_topic_author: bool,
    pub post_count: i64,
    pub reputation: usize,
    pub signature: String,
    pub usergroups: Vec<UsergroupBadge>,
}

#[derive(Debug, Clone, Serialize)]
pub struct PostView {
    pub id: i64,
    pub number: i64,
    pub html: String,
    pub raw_excerpt: String,
    pub date: String,
    pub date_rel: String,
    pub date_full: String,
    pub edited_text: Option<String>,
    pub author: PostAuthorCard,
    pub attachments: Vec<AttachmentView>,
    pub reactions: Vec<ReactionPill>,
    pub can_edit: bool,
    pub can_delete: bool,
}

#[derive(Debug, Clone, Serialize)]
pub struct PollOptionView {
    pub id: i64,
    pub title: String,
    pub votes: i64,
    pub percent: i64,
    pub voted_by_me: bool,
}

#[derive(Debug, Clone, Serialize)]
pub struct PollView {
    pub id: i64,
    pub title: String,
    pub multiple: bool,
    pub total_votes: i64,
    pub user_has_voted: bool,
    pub show_results: bool,
    pub options: Vec<PollOptionView>,
}

#[derive(Debug, Clone, Serialize)]
pub struct TopicViewData {
    pub id: i64,
    pub name: String,
    pub slug: String,
    pub views: i64,
    pub sticky: i64,
    pub closed: bool,
    pub approved: bool,
    pub author_id: i64,
    pub forum_id: i64,
    pub forum_name: String,
    pub forum_slug: String,
    pub forum_status: String,
    pub category_id: i64,
    pub category_name: String,
    pub posts: Vec<PostView>,
    pub poll: Option<PollView>,
    pub page: i64,
    pub total_pages: i64,
    pub total_posts: i64,
    pub first_post_id: i64,
    pub last_post_id: i64,
    pub can_reply: bool,
    pub can_moderate: bool,
    pub can_delete_topic: bool,
    pub can_upload: bool,
}

pub async fn load_topic_view(
    db: &Db,
    snapshot: &SiteSnapshot,
    slug_or_id: &str,
    page: i64,
    user: Option<&CurrentUser>,
) -> Result<Option<TopicViewData>, sqlx::Error> {
    let t_tbl = db.table("forum_topics");
    let f_tbl = db.table("forum_forums");
    let p_tbl = db.table("forum_posts");

    let topic_row = if let Ok(id) = slug_or_id.parse::<i64>() {
        crate::db::raw_query(format!(
            "SELECT t.id, t.parent_id, t.views, t.name, t.slug, t.author_id, t.sticky, t.closed, t.approved, \
                    f.name AS forum_name, f.slug AS forum_slug, f.parent_id AS cat_id, f.forum_status \
             FROM {t_tbl} t INNER JOIN {f_tbl} f ON f.id = t.parent_id WHERE t.id = ? LIMIT 1"
        ))
        .bind(id)
        .fetch_optional(&db.pool)
        .await?
    } else {
        crate::db::raw_query(format!(
            "SELECT t.id, t.parent_id, t.views, t.name, t.slug, t.author_id, t.sticky, t.closed, t.approved, \
                    f.name AS forum_name, f.slug AS forum_slug, f.parent_id AS cat_id, f.forum_status \
             FROM {t_tbl} t INNER JOIN {f_tbl} f ON f.id = t.parent_id WHERE t.slug IN (?, ?) LIMIT 1"
        ))
        .bind(slug_or_id)
        .bind(crate::content::wp_stored_slug(slug_or_id).unwrap_or_else(|| slug_or_id.to_owned()))
        .fetch_optional(&db.pool)
        .await?
    };

    let Some(tr) = topic_row else {
        return Ok(None);
    };

    let topic_id: i64 = tr.try_get("id")?;
    let forum_id: i64 = tr.try_get("parent_id")?;
    let cat_id: i64 = tr.try_get("cat_id")?;
    let forum_status: String = tr
        .try_get("forum_status")
        .unwrap_or_else(|_| "normal".to_owned());
    let topic_author_id: i64 = tr.try_get("author_id").unwrap_or(0);
    let approved = tr.try_get::<i64, _>("approved").unwrap_or(1) != 0;
    let closed = tr.try_get::<i64, _>("closed").unwrap_or(0) != 0;

    if !permissions::can_access_topic(
        snapshot,
        cat_id,
        &forum_status,
        topic_author_id,
        approved,
        user,
    ) {
        return Ok(None);
    }

    let category_name = snapshot
        .category_by_id(cat_id)
        .map(|c| c.name.clone())
        .unwrap_or_default();

    let total_posts: i64 =
        crate::db::raw_scalar(format!("SELECT COUNT(*) FROM {p_tbl} WHERE parent_id = ?"))
            .bind(topic_id)
            .fetch_one(&db.pool)
            .await?;

    let per_page = snapshot.options.posts_per_page.max(1);
    let total_pages = ((total_posts + per_page - 1) / per_page).max(1);
    let page = page.clamp(1, total_pages);
    let offset = (page - 1) * per_page;

    let date_expr = db.date_text("date");
    let edit_expr = db.date_text("date_edit");
    let posts_sql = format!(
        "SELECT id, text, {date_expr} AS post_date, {edit_expr} AS post_edit, \
                author_id, author_edit, uploads \
         FROM {p_tbl} WHERE parent_id = ? ORDER BY id ASC LIMIT ? OFFSET ?"
    );
    let post_rows = crate::db::raw_query(posts_sql)
        .bind(topic_id)
        .bind(per_page)
        .bind(offset)
        .fetch_all(&db.pool)
        .await?;

    let bounds = crate::db::raw_query(format!(
        "SELECT COALESCE(MIN(id), 0) AS first_id, COALESCE(MAX(id), 0) AS last_id FROM {p_tbl} WHERE parent_id = ?"
    ))
    .bind(topic_id)
    .fetch_one(&db.pool)
    .await?;

    let first_post_id = bounds.try_get("first_id")?;
    let last_post_id = bounds.try_get("last_id")?;
    let mut post_ids = Vec::with_capacity(post_rows.len());
    let mut author_ids = Vec::with_capacity(post_rows.len());
    for r in &post_rows {
        let pid: i64 = r.try_get("id")?;
        let aid: i64 = r.try_get("author_id").unwrap_or(0);
        let eaid: i64 = r.try_get("author_edit").unwrap_or(0);
        post_ids.push(pid);
        if aid > 0 {
            author_ids.push(aid);
        }
        if eaid > 0 {
            author_ids.push(eaid);
        }
    }

    let authors_map = load_author_cards(db, snapshot, &mut author_ids, topic_author_id).await?;
    let mut reactions_map = if snapshot.options.enable_reactions {
        reactions::load_for_posts(
            db,
            &post_ids,
            user.map(|u| u.id),
            snapshot.options.reactions_show_names,
        )
        .await?
    } else {
        HashMap::new()
    };

    let hide_uploads = snapshot.options.hide_uploads_from_guests && user.is_none();
    let hide_spoilers = snapshot.options.hide_spoilers_from_guests && user.is_none();

    let mut first_post_date = String::new();
    let mut posts = Vec::with_capacity(post_rows.len());
    for (idx, r) in post_rows.into_iter().enumerate() {
        let pid: i64 = r.try_get("id")?;
        let raw_text: String = r
            .try_get::<Option<String>, _>("text")
            .ok()
            .flatten()
            .unwrap_or_default();
        let pdate: String = r.try_get("post_date").unwrap_or_default();
        if idx == 0 {
            first_post_date = pdate.clone();
        }
        let pedit: String = r.try_get("post_edit").unwrap_or_default();
        let aid: i64 = r.try_get("author_id").unwrap_or(0);
        let eaid: i64 = r.try_get("author_edit").unwrap_or(0);
        let uploads_raw: String = r
            .try_get::<Option<String>, _>("uploads")
            .ok()
            .flatten()
            .unwrap_or_default();

        let attachments = if hide_uploads || uploads_raw.is_empty() {
            Vec::new()
        } else {
            php_serialize::unserialize(&uploads_raw)
                .map(|v| v.as_string_vec())
                .unwrap_or_default()
                .into_iter()
                .map(|fname| AttachmentView {
                    is_image: content::is_image_filename(&fname),
                    url: format!(
                        "{}/wp-content/uploads/asgarosforum/{pid}/{}",
                        snapshot.site_url,
                        percent_encoding::utf8_percent_encode(
                            &fname,
                            percent_encoding::NON_ALPHANUMERIC
                        )
                    ),
                    filename: fname,
                })
                .collect()
        };

        let edited_text = if snapshot.options.show_edit_date
            && !pedit.is_empty()
            && !pedit.starts_with("1000-01-01")
            && pedit != pdate
        {
            let editor = authors_map
                .get(&eaid)
                .map(|a| a.name.as_str())
                .unwrap_or("someone");
            Some(format!(
                "Last edited {} by {}",
                content::format_relative_time(&pedit),
                editor
            ))
        } else {
            None
        };

        let author = authors_map
            .get(&aid)
            .cloned()
            .unwrap_or_else(|| PostAuthorCard {
                id: 0,
                name: "Deleted User".to_owned(),
                slug: "0".to_owned(),
                avatar_url: gravatar_url("", 80),
                role_label: "Guest".to_owned(),
                is_admin: false,
                is_site_admin: false,
                is_banned: false,
                is_topic_author: false,
                post_count: 0,
                reputation: 0,
                signature: String::new(),
                usergroups: Vec::new(),
            });

        posts.push(PostView {
            id: pid,
            number: offset + idx as i64 + 1,
            html: content::render_post_html(
                &raw_text,
                snapshot.options.enable_spoilers,
                hide_spoilers,
            ),
            raw_excerpt: content::plain_excerpt(&raw_text, 300),
            date_rel: content::format_relative_time(&pdate),
            date_full: content::format_full_time(&pdate),
            can_edit: permissions::can_edit_post(snapshot, aid, &pdate, user),
            can_delete: pid != first_post_id
                && permissions::can_delete_post(snapshot, aid, &pdate, user),
            date: pdate,
            edited_text,
            author,
            attachments,
            reactions: reactions_map.remove(&pid).unwrap_or_default(),
        });
    }

    let poll = if snapshot.options.enable_polls {
        load_poll(db, snapshot, topic_id, user.map(|u| u.id)).await?
    } else {
        None
    };

    let can_reply = permissions::can_create_post(
        snapshot,
        cat_id,
        &forum_status,
        closed,
        approved,
        topic_author_id,
        user,
    );
    let can_moderate = user.is_some_and(|u| u.is_moderator);
    let can_delete_topic =
        permissions::can_delete_topic(snapshot, topic_author_id, &first_post_date, user);

    Ok(Some(TopicViewData {
        id: topic_id,
        name: unslash_col(&tr, "name"),
        slug: tr.try_get("slug").unwrap_or_default(),
        views: tr.try_get("views").unwrap_or(0),
        sticky: tr.try_get("sticky").unwrap_or(0),
        closed,
        approved,
        author_id: topic_author_id,
        forum_id,
        forum_name: unslash_col(&tr, "forum_name"),
        forum_slug: tr.try_get("forum_slug").unwrap_or_default(),
        forum_status,
        category_id: cat_id,
        category_name,
        posts,
        poll,
        page,
        total_pages,
        total_posts,
        first_post_id,
        last_post_id,
        can_reply,
        can_moderate,
        can_delete_topic,
        can_upload: permissions::can_upload(snapshot, user),
    }))
}

async fn load_author_cards(
    db: &Db,
    snapshot: &SiteSnapshot,
    ids: &mut Vec<i64>,
    topic_author_id: i64,
) -> Result<HashMap<i64, PostAuthorCard>, sqlx::Error> {
    let mut out = HashMap::new();
    ids.sort_unstable();
    ids.dedup();
    if ids.is_empty() {
        return Ok(out);
    }

    let ph = vec!["?"; ids.len()].join(",");
    let u_tbl = db.table("users");
    let um_tbl = db.table("usermeta");
    let p_tbl = db.table("forum_posts");
    let tr_tbl = db.table("term_relationships");
    let tt_tbl = db.table("term_taxonomy");

    // 1. Users batch
    let mut uq = crate::db::raw_query(format!(
        "SELECT ID, user_login, user_nicename, display_name, user_email FROM {u_tbl} WHERE ID IN ({ph})"
    ));
    for id in ids.iter() {
        uq = uq.bind(*id);
    }
    for r in uq.fetch_all(&db.pool).await? {
        let id: i64 = r.try_get("ID")?;
        let ul: String = r.try_get("user_login").unwrap_or_default();
        let un: String = r.try_get("user_nicename").unwrap_or_default();
        let dn: String = r.try_get("display_name").unwrap_or_default();
        let em: String = r.try_get("user_email").unwrap_or_default();
        out.insert(
            id,
            PostAuthorCard {
                id,
                name: if dn.trim().is_empty() { ul } else { dn },
                slug: if un.is_empty() { id.to_string() } else { un },
                avatar_url: gravatar_url(&em, 80),
                role_label: "Member".to_owned(),
                is_admin: false,
                is_site_admin: false,
                is_banned: false,
                is_topic_author: id == topic_author_id,
                post_count: 0,
                reputation: 0,
                signature: String::new(),
                usergroups: Vec::new(),
            },
        );
    }

    // 2. Post counts batch (uses author_id_id composite index)
    let mut pcq = crate::db::raw_query(format!(
        "SELECT author_id, COUNT(*) AS cnt FROM {p_tbl} WHERE author_id IN ({ph}) GROUP BY author_id"
    ));
    for id in ids.iter() {
        pcq = pcq.bind(*id);
    }
    for r in pcq.fetch_all(&db.pool).await? {
        let id: i64 = r.try_get("author_id")?;
        let cnt: i64 = r.try_get("cnt")?;
        if let Some(card) = out.get_mut(&id) {
            card.post_count = cnt;
            card.reputation = content::reputation_level(cnt, snapshot.options.reputation_levels);
        }
    }

    // 3. Roles + signatures batch
    let cap_key = format!("{}capabilities", db.prefix);
    let mut mq = crate::db::raw_query(format!(
        "SELECT user_id, meta_key, meta_value FROM {um_tbl} \
         WHERE user_id IN ({ph}) AND meta_key IN (?, 'asgarosforum_role', 'asgarosforum_signature')"
    ));
    for id in ids.iter() {
        mq = mq.bind(*id);
    }
    mq = mq.bind(&cap_key);
    for r in mq.fetch_all(&db.pool).await? {
        let id: i64 = r.try_get("user_id")?;
        let mk: String = r.try_get("meta_key")?;
        let mv: String = r.try_get("meta_value").unwrap_or_default();
        let Some(card) = out.get_mut(&id) else {
            continue;
        };
        if mk == "asgarosforum_signature" && snapshot.options.allow_signatures {
            card.signature = content::strip_slashes(mv.trim());
        } else if mk == "asgarosforum_role" {
            match mv.trim() {
                "administrator" => {
                    card.is_admin = true;
                    card.role_label = "Forum Administrator".to_owned();
                }
                "moderator" => {
                    if !card.is_admin {
                        card.role_label = "Moderator".to_owned();
                    }
                }
                "banned" => {
                    card.is_banned = true;
                    card.role_label = "Banned".to_owned();
                }
                _ => {}
            }
        } else if mk == cap_key
            && mv.contains("\"administrator\"")
            && let Some(parsed) = php_serialize::unserialize(&mv)
            && parsed
                .get("administrator")
                .and_then(php_serialize::PhpValue::as_bool)
                .unwrap_or(false)
        {
            card.is_admin = true;
            card.is_site_admin = true;
            card.is_banned = false;
            card.role_label = "Administrator".to_owned();
        }
    }

    // 4. Usergroups batch
    let mut ugq = crate::db::raw_query(format!(
        "SELECT tr.object_id AS user_id, tt.term_id FROM {tr_tbl} tr \
         INNER JOIN {tt_tbl} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id \
         WHERE tr.object_id IN ({ph}) AND tt.taxonomy = 'asgarosforum-usergroup'"
    ));
    for id in ids.iter() {
        ugq = ugq.bind(*id);
    }
    for r in ugq.fetch_all(&db.pool).await? {
        let uid: i64 = r.try_get("user_id")?;
        let tid: i64 = r.try_get("term_id")?;
        if let (Some(card), Some(ug)) = (out.get_mut(&uid), snapshot.usergroups.get(&tid))
            && ug.visibility != "hidden"
        {
            card.usergroups.push(UsergroupBadge {
                name: ug.name.clone(),
                color: ug.color.clone(),
            });
        }
    }

    Ok(out)
}

async fn load_poll(
    db: &Db,
    snapshot: &SiteSnapshot,
    topic_id: i64,
    user_id: Option<i64>,
) -> Result<Option<PollView>, sqlx::Error> {
    let poll_tbl = db.table("forum_polls");
    let opt_tbl = db.table("forum_polls_options");
    let vote_tbl = db.table("forum_polls_votes");

    let Some(prow) = crate::db::raw_query(format!(
        "SELECT id, title, multiple FROM {poll_tbl} WHERE id = ? LIMIT 1"
    ))
    .bind(topic_id)
    .fetch_optional(&db.pool)
    .await?
    else {
        return Ok(None);
    };

    let poll_id: i64 = prow.try_get("id")?;
    let title: String = unslash_col(&prow, "title");
    let multiple = prow.try_get::<i64, _>("multiple").unwrap_or(0) != 0;

    let opt_rows = crate::db::raw_query(format!(
        "SELECT id, title FROM {opt_tbl} WHERE poll_id = ? ORDER BY id ASC"
    ))
    .bind(poll_id)
    .fetch_all(&db.pool)
    .await?;

    let vote_rows = crate::db::raw_query(format!(
        "SELECT option_id, user_id FROM {vote_tbl} WHERE poll_id = ?"
    ))
    .bind(poll_id)
    .fetch_all(&db.pool)
    .await?;

    let mut counts: HashMap<i64, i64> = HashMap::new();
    let mut my_votes: Vec<i64> = Vec::new();
    let mut total_votes: i64 = 0;
    for vr in vote_rows {
        let oid: i64 = vr.try_get("option_id")?;
        let uid: i64 = vr.try_get("user_id")?;
        *counts.entry(oid).or_insert(0) += 1;
        total_votes += 1;
        if user_id == Some(uid) {
            my_votes.push(oid);
        }
    }

    let user_has_voted = !my_votes.is_empty();
    let show_results = user_has_voted || snapshot.options.polls_results_visible;

    let mut options = Vec::with_capacity(opt_rows.len());
    for or in opt_rows {
        let oid: i64 = or.try_get("id")?;
        let otitle: String = unslash_col(&or, "title");
        let votes = counts.get(&oid).copied().unwrap_or(0);
        let percent = if total_votes > 0 {
            (votes * 100 + total_votes / 2) / total_votes
        } else {
            0
        };
        options.push(PollOptionView {
            id: oid,
            title: otitle,
            votes,
            percent,
            voted_by_me: my_votes.contains(&oid),
        });
    }

    Ok(Some(PollView {
        id: poll_id,
        title,
        multiple,
        total_votes,
        user_has_voted,
        show_results,
        options,
    }))
}

#[derive(Debug, Clone, Serialize)]
pub struct ActivityItem {
    pub post_id: i64,
    pub topic_id: i64,
    pub topic_name: String,
    pub topic_slug: String,
    pub forum_name: String,
    pub forum_slug: String,
    pub author_name: String,
    pub author_slug: String,
    pub excerpt: String,
    pub date_rel: String,
    pub date_full: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct ActivityData {
    pub items: Vec<ActivityItem>,
    pub page: i64,
    pub total_pages: i64,
    pub activity_days: i64,
}

pub async fn load_activity(
    db: &Db,
    snapshot: &SiteSnapshot,
    accessible_cats: &[i64],
    page: i64,
) -> Result<ActivityData, sqlx::Error> {
    if accessible_cats.is_empty() {
        return Ok(ActivityData {
            items: Vec::new(),
            page: 1,
            total_pages: 1,
            activity_days: snapshot.options.activity_days,
        });
    }

    let ph = vec!["?"; accessible_cats.len()].join(",");
    let cutoff = (Utc::now() - Duration::days(snapshot.options.activity_days))
        .format("%Y-%m-%d %H:%M:%S")
        .to_string();
    let p_tbl = db.table("forum_posts");
    let t_tbl = db.table("forum_topics");
    let f_tbl = db.table("forum_forums");
    let u_tbl = db.table("users");

    let count_sql = format!(
        "SELECT COUNT(*) FROM {p_tbl} p \
         INNER JOIN {t_tbl} t ON t.id = p.parent_id \
         INNER JOIN {f_tbl} f ON f.id = t.parent_id \
         WHERE f.parent_id IN ({ph}) AND f.forum_status <> 'private' \
           AND t.approved = 1 AND p.date >= ?"
    );
    let mut cq = crate::db::raw_scalar::<i64>(count_sql);
    for cid in accessible_cats {
        cq = cq.bind(*cid);
    }
    let total = cq.bind(&cutoff).fetch_one(&db.pool).await?;

    let per_page = snapshot.options.activities_per_page.max(1);
    let total_pages = ((total + per_page - 1) / per_page).max(1);
    let page = page.clamp(1, total_pages);
    let offset = (page - 1) * per_page;

    let date_expr = db.date_text("p.date");
    let sql = format!(
        "SELECT p.id AS post_id, p.text, {date_expr} AS post_date, p.author_id, \
                t.id AS topic_id, t.name AS topic_name, t.slug AS topic_slug, \
                f.name AS forum_name, f.slug AS forum_slug, \
                COALESCE(u.display_name, u.user_login, 'Deleted User') AS author_name, \
                COALESCE(u.user_nicename, '') AS author_slug \
         FROM {p_tbl} p \
         INNER JOIN {t_tbl} t ON t.id = p.parent_id \
         INNER JOIN {f_tbl} f ON f.id = t.parent_id \
         LEFT JOIN {u_tbl} u ON u.ID = p.author_id \
         WHERE f.parent_id IN ({ph}) AND f.forum_status <> 'private' \
           AND t.approved = 1 AND p.date >= ? \
         ORDER BY p.id DESC LIMIT ? OFFSET ?"
    );
    let mut q = crate::db::raw_query(sql);
    for cid in accessible_cats {
        q = q.bind(*cid);
    }
    let rows = q
        .bind(&cutoff)
        .bind(per_page)
        .bind(offset)
        .fetch_all(&db.pool)
        .await?;

    let mut items = Vec::with_capacity(rows.len());
    for r in rows {
        let aid: i64 = r.try_get("author_id").unwrap_or(0);
        let aslug: String = r.try_get("author_slug").unwrap_or_default();
        let pdate: String = r.try_get("post_date").unwrap_or_default();
        let raw_text: String = r
            .try_get::<Option<String>, _>("text")
            .ok()
            .flatten()
            .unwrap_or_default();
        items.push(ActivityItem {
            post_id: r.try_get("post_id")?,
            topic_id: r.try_get("topic_id")?,
            topic_name: unslash_col(&r, "topic_name"),
            topic_slug: r.try_get("topic_slug").unwrap_or_default(),
            forum_name: unslash_col(&r, "forum_name"),
            forum_slug: r.try_get("forum_slug").unwrap_or_default(),
            author_name: r.try_get("author_name").unwrap_or_default(),
            author_slug: if aslug.is_empty() {
                aid.to_string()
            } else {
                aslug
            },
            excerpt: content::plain_excerpt(&raw_text, 200),
            date_rel: content::format_relative_time(&pdate),
            date_full: content::format_full_time(&pdate),
        });
    }

    Ok(ActivityData {
        items,
        page,
        total_pages,
        activity_days: snapshot.options.activity_days,
    })
}

#[derive(Debug, Clone, Default, Serialize)]
pub struct SearchFilters {
    pub keywords: String,
    pub search_exclude: String,
    pub search_scope: String,
    pub search_author: String,
    pub search_from: String,
    pub search_to: String,
    pub search_in: String,
    pub search_sort: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct SearchableForum {
    pub id: i64,
    pub label: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct SearchResultItem {
    pub post_id: i64,
    pub post_page: i64,
    pub topic_id: i64,
    pub topic_name: String,
    pub topic_slug: String,
    pub forum_name: String,
    pub forum_slug: String,
    pub author_name: String,
    pub author_slug: String,
    pub excerpt: String,
    pub date_rel: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct SearchData {
    pub filters: SearchFilters,
    pub categories: Vec<CategoryMeta>,
    pub forums: Vec<SearchableForum>,
    pub results: Vec<SearchResultItem>,
    pub total: i64,
    pub page: i64,
    pub total_pages: i64,
    pub searched: bool,
    pub error: Option<String>,
}

pub async fn run_search(
    db: &Db,
    snapshot: &SiteSnapshot,
    accessible_cats: &[i64],
    filters: SearchFilters,
    page: i64,
) -> Result<SearchData, sqlx::Error> {
    let cats: Vec<CategoryMeta> = snapshot
        .categories
        .iter()
        .filter(|c| accessible_cats.contains(&c.id))
        .cloned()
        .collect();

    let f_tbl = db.table("forum_forums");
    let mut forums = Vec::new();
    if !accessible_cats.is_empty() {
        let ph = vec!["?"; accessible_cats.len()].join(",");
        let mut fq = crate::db::raw_query(format!(
            "SELECT id, name, parent_forum FROM {f_tbl} WHERE parent_id IN ({ph}) ORDER BY sort ASC, id ASC"
        ));
        for cid in accessible_cats {
            fq = fq.bind(*cid);
        }
        let rows = fq.fetch_all(&db.pool).await?;
        let mut names_by_id: HashMap<i64, String> = HashMap::new();
        for r in &rows {
            names_by_id.insert(r.try_get("id")?, unslash_col(r, "name"));
        }
        for r in rows {
            let id: i64 = r.try_get("id")?;
            let name: String = unslash_col(&r, "name");
            let pf: i64 = r.try_get("parent_forum").unwrap_or(0);
            let label = if pf > 0
                && let Some(pname) = names_by_id.get(&pf)
            {
                format!("{pname} / {name}")
            } else {
                name
            };
            forums.push(SearchableForum { id, label });
        }
    }

    let has_any_filter = !filters.keywords.trim().is_empty()
        || !filters.search_author.trim().is_empty()
        || !filters.search_scope.trim().is_empty()
        || !filters.search_from.trim().is_empty()
        || !filters.search_to.trim().is_empty();

    if !has_any_filter || accessible_cats.is_empty() {
        return Ok(SearchData {
            filters,
            categories: cats,
            forums,
            results: Vec::new(),
            total: 0,
            page: 1,
            total_pages: 1,
            searched: false,
            error: None,
        });
    }

    if !filters.search_from.is_empty()
        && !filters.search_to.is_empty()
        && filters.search_from > filters.search_to
    {
        return Ok(SearchData {
            filters,
            categories: cats,
            forums,
            results: Vec::new(),
            total: 0,
            page: 1,
            total_pages: 1,
            searched: true,
            error: Some("The start date must be on or before the end date.".to_owned()),
        });
    }

    let p_tbl = db.table("forum_posts");
    let t_tbl = db.table("forum_topics");
    let u_tbl = db.table("users");

    let ph = vec!["?"; accessible_cats.len()].join(",");
    let mut where_parts = vec![
        format!("f.parent_id IN ({ph})"),
        "f.forum_status <> 'private'".to_owned(),
        "t.approved = 1".to_owned(),
    ];
    let mut bind_ints: Vec<i64> = accessible_cats.to_vec();
    // Track bind order cleanly with enum
    #[derive(Clone)]
    enum Bind {
        Int(i64),
        Str(String),
    }
    let mut binds: Vec<Bind> = bind_ints.drain(..).map(Bind::Int).collect();

    // Scope filter
    if let Some((kind, id_s)) = filters.search_scope.split_once(':')
        && let Ok(id) = id_s.parse::<i64>()
        && id > 0
    {
        if kind == "category" {
            where_parts.push("f.parent_id = ?".to_owned());
            binds.push(Bind::Int(id));
        } else if kind == "forum" {
            where_parts.push("t.parent_id = ?".to_owned());
            binds.push(Bind::Int(id));
        }
    }

    // Author exact display_name filter
    if !filters.search_author.trim().is_empty() {
        where_parts.push("u.display_name = ?".to_owned());
        binds.push(Bind::Str(filters.search_author.trim().to_owned()));
    }

    // Keywords: on MySQL use FULLTEXT indexes (`MATCH ... AGAINST ... IN BOOLEAN MODE`) for
    // >= 3-char alphanumeric words. Default search looks for threads (topic titles) first and
    // only pivots to full post-body search when `search_in == "posts"`.
    let kw_words: Vec<&str> = filters
        .keywords
        .split_whitespace()
        .filter(|w| !w.is_empty())
        .take(8)
        .collect();
    let search_posts = filters.search_in == "posts";
    let ft_words: Vec<&str> = if db.is_mysql {
        kw_words
            .iter()
            .copied()
            .filter(|w| w.len() >= 3 && w.chars().all(|c| c.is_ascii_alphanumeric()))
            .collect()
    } else {
        Vec::new()
    };
    let use_fulltext = db.is_mysql && !ft_words.is_empty() && ft_words.len() == kw_words.len();

    let per_page = snapshot.options.topics_per_page.max(1);
    let date_expr = db.date_text("p.date");
    // Historical imports have higher IDs than newer discussions. Sort before
    // pagination by the date shown in the result, using IDs only to break ties.
    let direction = if filters.search_sort == "oldest" {
        "ASC"
    } else {
        "DESC"
    };

    if !search_posts {
        // Thread-first default: query `forum_topics` directly (fast FULLTEXT on `t.name`),
        // then batch-fetch opening post excerpts/dates for only the <= 20 topics on this page.
        let from_s = filters.search_from.trim();
        let to_s = filters.search_to.trim();
        if !from_s.is_empty() && !to_s.is_empty() {
            where_parts.push(format!(
                "EXISTS (SELECT 1 FROM {p_tbl} p WHERE p.parent_id = t.id AND p.date >= ? AND p.date <= ?)"
            ));
            binds.push(Bind::Str(format!("{from_s} 00:00:00")));
            binds.push(Bind::Str(format!("{to_s} 23:59:59")));
        } else if !from_s.is_empty() {
            where_parts.push(format!(
                "EXISTS (SELECT 1 FROM {p_tbl} p WHERE p.parent_id = t.id AND p.date >= ?)"
            ));
            binds.push(Bind::Str(format!("{from_s} 00:00:00")));
        } else if !to_s.is_empty() {
            where_parts.push(format!(
                "EXISTS (SELECT 1 FROM {p_tbl} p WHERE p.parent_id = t.id AND p.date <= ?)"
            ));
            binds.push(Bind::Str(format!("{to_s} 23:59:59")));
        }

        if use_fulltext {
            let boolean_query = ft_words
                .iter()
                .map(|w| format!("+{w}*"))
                .collect::<Vec<_>>()
                .join(" ");
            where_parts.push("MATCH(t.name) AGAINST (? IN BOOLEAN MODE)".to_owned());
            binds.push(Bind::Str(boolean_query));
        } else {
            for w in kw_words {
                let like = format!("%{}%", escape_like(w));
                where_parts.push("t.name LIKE ?".to_owned());
                binds.push(Bind::Str(like));
            }
        }

        for w in filters
            .search_exclude
            .split_whitespace()
            .filter(|w| !w.is_empty())
            .take(8)
        {
            let like = format!("%{}%", escape_like(w));
            where_parts.push("t.name NOT LIKE ?".to_owned());
            binds.push(Bind::Str(like));
        }

        let where_sql = where_parts.join(" AND ");
        let count_sql = format!(
            "SELECT COUNT(*) FROM {t_tbl} t \
             INNER JOIN {f_tbl} f ON f.id = t.parent_id \
             LEFT JOIN {u_tbl} u ON u.ID = t.author_id \
             WHERE {where_sql}"
        );
        let mut cq = crate::db::raw_scalar::<i64>(count_sql);
        for b in &binds {
            cq = match b {
                Bind::Int(v) => cq.bind(*v),
                Bind::Str(s) => cq.bind(s),
            };
        }
        let total = cq.fetch_one(&db.pool).await?;

        let total_pages = ((total + per_page - 1) / per_page).max(1);
        let page = page.clamp(1, total_pages);
        let offset = (page - 1) * per_page;

        // Use the same opening post as the thread view and the excerpt below.
        // Only read its timestamp here, not the full text of every matching thread.
        let opened = format!(
            "(SELECT op.date FROM {p_tbl} op WHERE op.parent_id = t.id ORDER BY op.id LIMIT 1)"
        );
        let query_sql = format!(
            "SELECT t.id AS topic_id, t.name AS topic_name, t.slug AS topic_slug, t.author_id, \
                    f.name AS forum_name, f.slug AS forum_slug, \
                    COALESCE(u.display_name, u.user_login, 'Deleted User') AS author_name, \
                    COALESCE(u.user_nicename, '') AS author_slug \
             FROM {t_tbl} t \
             INNER JOIN {f_tbl} f ON f.id = t.parent_id \
             LEFT JOIN {u_tbl} u ON u.ID = t.author_id \
             WHERE {where_sql} \
             ORDER BY {opened} {direction}, t.id {direction} LIMIT ? OFFSET ?"
        );
        let mut q = crate::db::raw_query(query_sql);
        for b in &binds {
            q = match b {
                Bind::Int(v) => q.bind(*v),
                Bind::Str(s) => q.bind(s),
            };
        }
        let rows = q.bind(per_page).bind(offset).fetch_all(&db.pool).await?;

        let topic_ids: Vec<i64> = rows
            .iter()
            .filter_map(|r| r.try_get::<i64, _>("topic_id").ok())
            .collect();
        let mut first_post_by_topic: HashMap<i64, (i64, String, String)> = HashMap::new();
        if !topic_ids.is_empty() {
            let t_ph = vec!["?"; topic_ids.len()].join(",");
            let mut min_q = crate::db::raw_query(format!(
                "SELECT parent_id, MIN(id) AS first_post_id FROM {p_tbl} WHERE parent_id IN ({t_ph}) GROUP BY parent_id"
            ));
            for tid in &topic_ids {
                min_q = min_q.bind(*tid);
            }
            let min_rows = min_q.fetch_all(&db.pool).await?;
            let first_ids: Vec<i64> = min_rows
                .iter()
                .filter_map(|r| r.try_get::<i64, _>("first_post_id").ok())
                .collect();
            if !first_ids.is_empty() {
                let p_ph = vec!["?"; first_ids.len()].join(",");
                let mut pq = crate::db::raw_query(format!(
                    "SELECT p.id AS post_id, p.parent_id AS topic_id, p.text, {date_expr} AS post_date \
                     FROM {p_tbl} p WHERE p.id IN ({p_ph})"
                ));
                for pid in &first_ids {
                    pq = pq.bind(*pid);
                }
                for pr in pq.fetch_all(&db.pool).await? {
                    let tid: i64 = pr.try_get("topic_id").unwrap_or(0);
                    let pid: i64 = pr.try_get("post_id").unwrap_or(0);
                    let txt: String = pr
                        .try_get::<Option<String>, _>("text")
                        .ok()
                        .flatten()
                        .unwrap_or_default();
                    let pdate: String = pr.try_get("post_date").unwrap_or_default();
                    first_post_by_topic.insert(tid, (pid, txt, pdate));
                }
            }
        }

        let mut results = Vec::with_capacity(rows.len());
        for r in rows {
            let tid: i64 = r.try_get("topic_id")?;
            let aid: i64 = r.try_get("author_id").unwrap_or(0);
            let aslug: String = r.try_get("author_slug").unwrap_or_default();
            let (post_id, raw_text, pdate) = first_post_by_topic.remove(&tid).unwrap_or_default();
            results.push(SearchResultItem {
                post_id,
                post_page: 1,
                topic_id: tid,
                topic_name: unslash_col(&r, "topic_name"),
                topic_slug: r.try_get("topic_slug").unwrap_or_default(),
                forum_name: unslash_col(&r, "forum_name"),
                forum_slug: r.try_get("forum_slug").unwrap_or_default(),
                author_name: r.try_get("author_name").unwrap_or_default(),
                author_slug: if aslug.is_empty() {
                    aid.to_string()
                } else {
                    aslug
                },
                excerpt: content::plain_excerpt(&raw_text, 220),
                date_rel: if pdate.is_empty() {
                    String::new()
                } else {
                    content::format_relative_time(&pdate)
                },
            });
        }

        return Ok(SearchData {
            filters,
            categories: cats,
            forums,
            results,
            total,
            page,
            total_pages,
            searched: true,
            error: None,
        });
    }

    // Post-body search (`search_in == "posts"`)
    if !filters.search_from.trim().is_empty() {
        where_parts.push("p.date >= ?".to_owned());
        binds.push(Bind::Str(format!(
            "{} 00:00:00",
            filters.search_from.trim()
        )));
    }
    if !filters.search_to.trim().is_empty() {
        where_parts.push("p.date <= ?".to_owned());
        binds.push(Bind::Str(format!("{} 23:59:59", filters.search_to.trim())));
    }

    let mut ft_join_sql = String::new();
    let mut ft_binds: Vec<Bind> = Vec::new();
    if use_fulltext {
        let boolean_query = ft_words
            .iter()
            .map(|w| format!("+{w}*"))
            .collect::<Vec<_>>()
            .join(" ");
        // Drive MySQL from BOTH FULLTEXT indexes via a UNION derived table (avoids cross-table OR full scan).
        ft_join_sql = format!(
            "INNER JOIN (\
                SELECT id FROM {p_tbl} WHERE MATCH(text) AGAINST (? IN BOOLEAN MODE) \
                UNION \
                SELECT p2.id FROM {p_tbl} p2 INNER JOIN {t_tbl} t2 ON t2.id = p2.parent_id \
                WHERE MATCH(t2.name) AGAINST (? IN BOOLEAN MODE)\
             ) ft ON ft.id = p.id "
        );
        ft_binds.push(Bind::Str(boolean_query.clone()));
        ft_binds.push(Bind::Str(boolean_query));
    } else {
        for w in kw_words {
            let like = format!("%{}%", escape_like(w));
            where_parts.push("(t.name LIKE ? OR p.text LIKE ?)".to_owned());
            binds.push(Bind::Str(like.clone()));
            binds.push(Bind::Str(like));
        }
    }

    // Excluded words
    for w in filters
        .search_exclude
        .split_whitespace()
        .filter(|w| !w.is_empty())
        .take(8)
    {
        let like = format!("%{}%", escape_like(w));
        where_parts.push("(t.name NOT LIKE ? AND p.text NOT LIKE ?)".to_owned());
        binds.push(Bind::Str(like.clone()));
        binds.push(Bind::Str(like));
    }

    let mut all_binds = ft_binds;
    all_binds.extend(binds);

    let where_sql = where_parts.join(" AND ");
    let matches = format!(
        "FROM {p_tbl} p {ft_join_sql}\
         INNER JOIN {t_tbl} t ON t.id = p.parent_id \
         INNER JOIN {f_tbl} f ON f.id = t.parent_id \
         LEFT JOIN {u_tbl} u ON u.ID = p.author_id \
         WHERE {where_sql}"
    );
    let mut cq = crate::db::raw_scalar::<i64>(format!("SELECT COUNT(*) {matches}"));
    for b in &all_binds {
        cq = match b {
            Bind::Int(v) => cq.bind(*v),
            Bind::Str(s) => cq.bind(s),
        };
    }
    let total = cq.fetch_one(&db.pool).await?;

    let total_pages = ((total + per_page - 1) / per_page).max(1);
    let page = page.clamp(1, total_pages);
    let offset = (page - 1) * per_page;

    // Page the IDs before fetching large bodies or counting the posts preceding
    // each hit. Topic pages are in ID order and include non-matching replies.
    let order_sql = format!("p.date {direction}, p.id {direction}");
    let query_sql = format!(
        "SELECT p.id AS post_id, p.text, {date_expr} AS post_date, p.author_id, \
                (SELECT COUNT(*) FROM {p_tbl} prev WHERE prev.parent_id = p.parent_id AND prev.id < p.id) AS preceding_posts, \
                t.id AS topic_id, t.name AS topic_name, t.slug AS topic_slug, \
                f.name AS forum_name, f.slug AS forum_slug, \
                COALESCE(u.display_name, u.user_login, 'Deleted User') AS author_name, \
                COALESCE(u.user_nicename, '') AS author_slug \
         FROM (SELECT p.id {matches} ORDER BY {order_sql} LIMIT ? OFFSET ?) hits \
         INNER JOIN {p_tbl} p ON p.id = hits.id \
         INNER JOIN {t_tbl} t ON t.id = p.parent_id \
         INNER JOIN {f_tbl} f ON f.id = t.parent_id \
         LEFT JOIN {u_tbl} u ON u.ID = p.author_id \
         ORDER BY {order_sql}"
    );
    let mut q = crate::db::raw_query(query_sql);
    for b in &all_binds {
        q = match b {
            Bind::Int(v) => q.bind(*v),
            Bind::Str(s) => q.bind(s),
        };
    }
    let rows = q.bind(per_page).bind(offset).fetch_all(&db.pool).await?;

    let mut results = Vec::with_capacity(rows.len());
    for r in rows {
        let aid: i64 = r.try_get("author_id").unwrap_or(0);
        let aslug: String = r.try_get("author_slug").unwrap_or_default();
        let pdate: String = r.try_get("post_date").unwrap_or_default();
        let raw_text: String = r
            .try_get::<Option<String>, _>("text")
            .ok()
            .flatten()
            .unwrap_or_default();
        results.push(SearchResultItem {
            post_id: r.try_get("post_id")?,
            post_page: 1 + r.try_get::<i64, _>("preceding_posts")?
                / snapshot.options.posts_per_page.max(1),
            topic_id: r.try_get("topic_id")?,
            topic_name: unslash_col(&r, "topic_name"),
            topic_slug: r.try_get("topic_slug").unwrap_or_default(),
            forum_name: unslash_col(&r, "forum_name"),
            forum_slug: r.try_get("forum_slug").unwrap_or_default(),
            author_name: r.try_get("author_name").unwrap_or_default(),
            author_slug: if aslug.is_empty() {
                aid.to_string()
            } else {
                aslug
            },
            excerpt: content::plain_excerpt(&raw_text, 220),
            date_rel: content::format_relative_time(&pdate),
        });
    }

    Ok(SearchData {
        filters,
        categories: cats,
        forums,
        results,
        total,
        page,
        total_pages,
        searched: true,
        error: None,
    })
}

fn escape_like(s: &str) -> String {
    s.replace('\\', "\\\\")
        .replace('%', "\\%")
        .replace('_', "\\_")
}

#[derive(Debug, Clone, Serialize)]
pub struct MemberRow {
    pub id: i64,
    pub name: String,
    pub slug: String,
    pub avatar_url: String,
    pub role_label: String,
    pub post_count: i64,
    pub registered: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct MembersData {
    pub members: Vec<MemberRow>,
    pub filter: String,
    pub search: String,
    pub page: i64,
    pub total_pages: i64,
    pub total_members: i64,
}

pub async fn load_members(
    db: &Db,
    snapshot: &SiteSnapshot,
    filter: &str,
    search: &str,
    page: i64,
) -> Result<MembersData, sqlx::Error> {
    let u_tbl = db.table("users");
    let p_tbl = db.table("forum_posts");
    let um_tbl = db.table("usermeta");

    // Sort active forum posters first (matches Asgaros behavior & stays super fast via indexed group-by!).
    let search_trim = search.trim();
    let per_page = snapshot.options.members_per_page.max(1);

    let (where_clause, bind_search) = if !search_trim.is_empty() {
        (
            "WHERE (u.display_name LIKE ? OR u.user_login LIKE ?)".to_owned(),
            Some(format!("%{}%", escape_like(search_trim))),
        )
    } else if matches!(filter, "moderator" | "administrator" | "banned") {
        (
            format!(
                "INNER JOIN {um_tbl} umf ON umf.user_id = u.ID AND umf.meta_key = 'asgarosforum_role' AND umf.meta_value = ?"
            ),
            Some(filter.to_owned()),
        )
    } else {
        (String::new(), None)
    };

    let count_sql = format!("SELECT COUNT(*) FROM {u_tbl} u {where_clause}");
    let total_members: i64 = if let Some(ref bs) = bind_search {
        if !search_trim.is_empty() {
            crate::db::raw_scalar(count_sql)
                .bind(bs)
                .bind(bs)
                .fetch_one(&db.pool)
                .await?
        } else {
            crate::db::raw_scalar(count_sql)
                .bind(bs)
                .fetch_one(&db.pool)
                .await?
        }
    } else {
        crate::db::raw_scalar(count_sql).fetch_one(&db.pool).await?
    };

    let total_pages = ((total_members + per_page - 1) / per_page).max(1);
    let page = page.clamp(1, total_pages);
    let offset = (page - 1) * per_page;

    let reg_expr = db.date_text("u.user_registered");
    // Use indexed `user_login` ordering (hits `wp_users.user_login_key`, avoiding 69k-row filesort).
    let list_sql = format!(
        "SELECT u.ID, u.display_name, u.user_login, u.user_nicename, u.user_email, {reg_expr} AS reg \
         FROM {u_tbl} u {where_clause} ORDER BY u.user_login ASC LIMIT ? OFFSET ?"
    );
    let rows = if let Some(ref bs) = bind_search {
        if !search_trim.is_empty() {
            crate::db::raw_query(list_sql)
                .bind(bs)
                .bind(bs)
                .bind(per_page)
                .bind(offset)
                .fetch_all(&db.pool)
                .await?
        } else {
            crate::db::raw_query(list_sql)
                .bind(bs)
                .bind(per_page)
                .bind(offset)
                .fetch_all(&db.pool)
                .await?
        }
    } else {
        crate::db::raw_query(list_sql)
            .bind(per_page)
            .bind(offset)
            .fetch_all(&db.pool)
            .await?
    };

    let mut uids = Vec::with_capacity(rows.len());
    let mut members = Vec::with_capacity(rows.len());
    for r in rows {
        let id: i64 = r.try_get("ID")?;
        let dn: String = r.try_get("display_name").unwrap_or_default();
        let ul: String = r.try_get("user_login").unwrap_or_default();
        let un: String = r.try_get("user_nicename").unwrap_or_default();
        let em: String = r.try_get("user_email").unwrap_or_default();
        let reg: String = r.try_get("reg").unwrap_or_default();
        uids.push(id);
        members.push(MemberRow {
            id,
            name: if dn.trim().is_empty() { ul } else { dn },
            slug: if un.is_empty() { id.to_string() } else { un },
            avatar_url: gravatar_url(&em, 64),
            role_label: "Member".to_owned(),
            post_count: 0,
            registered: reg.chars().take(10).collect(),
        });
    }

    if !uids.is_empty() {
        let ph = vec!["?"; uids.len()].join(",");
        let mut pcq = crate::db::raw_query(format!(
            "SELECT author_id, COUNT(*) AS cnt FROM {p_tbl} WHERE author_id IN ({ph}) GROUP BY author_id"
        ));
        for id in &uids {
            pcq = pcq.bind(*id);
        }
        let mut counts = HashMap::new();
        for r in pcq.fetch_all(&db.pool).await? {
            counts.insert(
                r.try_get::<i64, _>("author_id")?,
                r.try_get::<i64, _>("cnt")?,
            );
        }
        for m in &mut members {
            m.post_count = counts.get(&m.id).copied().unwrap_or(0);
        }
    }

    Ok(MembersData {
        members,
        filter: filter.to_owned(),
        search: search_trim.to_owned(),
        page,
        total_pages,
        total_members,
    })
}

#[derive(Debug, Clone, Serialize)]
pub struct ProfileData {
    pub id: i64,
    pub name: String,
    pub slug: String,
    pub avatar_url: String,
    pub role_label: String,
    pub is_banned: bool,
    pub registered: String,
    pub topic_count: i64,
    pub post_count: i64,
    pub reaction_count: i64,
    pub reputation: usize,
    pub signature: String,
    pub usergroups: Vec<UsergroupBadge>,
    pub results_links: Vec<ResultsDebaterLink>,
    pub can_ban: bool,
    pub can_edit_perms: bool,
    pub can_add_perms: bool,
}

pub async fn load_profile(
    db: &Db,
    snapshot: &SiteSnapshot,
    slug_or_id: &str,
    viewer: Option<&CurrentUser>,
    results_links: Vec<ResultsDebaterLink>,
) -> Result<Option<ProfileData>, sqlx::Error> {
    let u_tbl = db.table("users");
    let reg_expr = db.date_text("user_registered");
    let row = if let Ok(id) = slug_or_id.parse::<i64>() {
        crate::db::raw_query(format!(
            "SELECT ID, user_login, user_nicename, display_name, user_email, {reg_expr} AS reg \
             FROM {u_tbl} WHERE ID = ? LIMIT 1"
        ))
        .bind(id)
        .fetch_optional(&db.pool)
        .await?
    } else {
        crate::db::raw_query(format!(
            "SELECT ID, user_login, user_nicename, display_name, user_email, {reg_expr} AS reg \
             FROM {u_tbl} WHERE user_nicename = ? OR user_login = ? LIMIT 1"
        ))
        .bind(slug_or_id)
        .bind(slug_or_id)
        .fetch_optional(&db.pool)
        .await?
    };

    let Some(r) = row else {
        return Ok(None);
    };
    let uid: i64 = r.try_get("ID")?;
    let reg: String = r.try_get("reg").unwrap_or_default();
    let em: String = r.try_get("user_email").unwrap_or_default();

    let mut ids = vec![uid];
    let cards = load_author_cards(db, snapshot, &mut ids, 0).await?;
    let card = cards.get(&uid).cloned().unwrap_or_else(|| PostAuthorCard {
        id: uid,
        name: r.try_get("display_name").unwrap_or_default(),
        slug: uid.to_string(),
        avatar_url: gravatar_url(&em, 160),
        role_label: "Member".to_owned(),
        is_admin: false,
        is_site_admin: false,
        is_banned: false,
        is_topic_author: false,
        post_count: 0,
        reputation: 0,
        signature: String::new(),
        usergroups: Vec::new(),
    });

    let t_tbl = db.table("forum_topics");
    let r_tbl = db.table("forum_reactions");
    let topic_count: i64 = crate::db::raw_scalar(format!(
        "SELECT COUNT(*) FROM {t_tbl} WHERE author_id = ? AND approved = 1"
    ))
    .bind(uid)
    .fetch_one(&db.pool)
    .await?;
    let reaction_count: i64 =
        crate::db::raw_scalar(format!("SELECT COUNT(*) FROM {r_tbl} WHERE author_id = ?"))
            .bind(uid)
            .fetch_one(&db.pool)
            .await?;

    let can_ban = viewer.is_some_and(|v| v.is_forum_admin && v.id != uid && !card.is_admin);
    let can_edit_perms = viewer.is_some_and(|v| v.is_site_admin);
    let can_add_perms = viewer.is_some_and(|v| v.is_site_admin && v.id != uid)
        && !card.is_site_admin
        && snapshot.apda_members_group().is_some();

    Ok(Some(ProfileData {
        id: uid,
        name: card.name,
        slug: card.slug,
        avatar_url: gravatar_url(&em, 160),
        role_label: card.role_label,
        is_banned: card.is_banned,
        registered: content::format_full_time(&reg),
        topic_count,
        post_count: card.post_count,
        reaction_count,
        reputation: card.reputation,
        signature: card.signature,
        usergroups: card.usergroups,
        results_links,
        can_ban,
        can_edit_perms,
        can_add_perms,
    }))
}

#[derive(Debug, Clone, Serialize)]
pub struct HistoryData {
    pub profile: ProfileData,
    pub posts: Vec<ActivityItem>,
    pub page: i64,
    pub total_pages: i64,
}

pub async fn load_history(
    db: &Db,
    snapshot: &SiteSnapshot,
    accessible_cats: &[i64],
    profile: ProfileData,
    viewer: Option<&CurrentUser>,
    page: i64,
) -> Result<HistoryData, sqlx::Error> {
    if accessible_cats.is_empty() {
        return Ok(HistoryData {
            profile,
            posts: Vec::new(),
            page: 1,
            total_pages: 1,
        });
    }

    let ph = vec!["?"; accessible_cats.len()].join(",");
    let p_tbl = db.table("forum_posts");
    let t_tbl = db.table("forum_topics");
    let f_tbl = db.table("forum_forums");
    let can_see_private = viewer.is_some_and(|v| v.is_moderator || v.id == profile.id);
    let priv_clause = if can_see_private {
        ""
    } else {
        " AND f.forum_status <> 'private'"
    };

    let mut cq = crate::db::raw_scalar::<i64>(format!(
        "SELECT COUNT(*) FROM {p_tbl} p \
         INNER JOIN {t_tbl} t ON t.id = p.parent_id \
         INNER JOIN {f_tbl} f ON f.id = t.parent_id \
         WHERE p.author_id = ? AND f.parent_id IN ({ph}) AND t.approved = 1{priv_clause}"
    ))
    .bind(profile.id);
    for cid in accessible_cats {
        cq = cq.bind(*cid);
    }
    let total = cq.fetch_one(&db.pool).await?;

    let per_page = 50;
    let total_pages = ((total + per_page - 1) / per_page).max(1);
    let page = page.clamp(1, total_pages);
    let offset = (page - 1) * per_page;

    let date_expr = db.date_text("p.date");
    let mut q = crate::db::raw_query(format!(
        "SELECT p.id AS post_id, p.text, {date_expr} AS post_date, \
                t.id AS topic_id, t.name AS topic_name, t.slug AS topic_slug, \
                f.name AS forum_name, f.slug AS forum_slug \
         FROM {p_tbl} p \
         INNER JOIN {t_tbl} t ON t.id = p.parent_id \
         INNER JOIN {f_tbl} f ON f.id = t.parent_id \
         WHERE p.author_id = ? AND f.parent_id IN ({ph}) AND t.approved = 1{priv_clause} \
         ORDER BY p.id DESC LIMIT ? OFFSET ?"
    ))
    .bind(profile.id);
    for cid in accessible_cats {
        q = q.bind(*cid);
    }
    let rows = q.bind(per_page).bind(offset).fetch_all(&db.pool).await?;

    let mut posts = Vec::with_capacity(rows.len());
    for r in rows {
        let pdate: String = r.try_get("post_date").unwrap_or_default();
        let raw_text: String = r
            .try_get::<Option<String>, _>("text")
            .ok()
            .flatten()
            .unwrap_or_default();
        posts.push(ActivityItem {
            post_id: r.try_get("post_id")?,
            topic_id: r.try_get("topic_id")?,
            topic_name: unslash_col(&r, "topic_name"),
            topic_slug: r.try_get("topic_slug").unwrap_or_default(),
            forum_name: unslash_col(&r, "forum_name"),
            forum_slug: r.try_get("forum_slug").unwrap_or_default(),
            author_name: profile.name.clone(),
            author_slug: profile.slug.clone(),
            excerpt: content::plain_excerpt(&raw_text, 220),
            date_rel: content::format_relative_time(&pdate),
            date_full: content::format_full_time(&pdate),
        });
    }

    let _ = snapshot;
    Ok(HistoryData {
        profile,
        posts,
        page,
        total_pages,
    })
}

pub async fn latest_replies(
    db: &Db,
    mut tids: Vec<i64>,
) -> Result<Vec<(i64, i64, String)>, sqlx::Error> {
    tids.sort_unstable();
    tids.dedup();
    if tids.is_empty() {
        return Ok(Vec::new());
    }
    let posts = db.table("forum_posts");
    let ph = vec!["?"; tids.len()].join(",");
    let date = db.date_text("p.date");
    let mut query = crate::db::raw_query(format!(
        "SELECT p.parent_id, p.id, {date} AS post_date FROM {posts} p \
         INNER JOIN (SELECT MAX(id) AS pid FROM {posts} WHERE parent_id IN ({ph}) GROUP BY parent_id) latest \
         ON p.id = latest.pid"
    ));
    for tid in tids {
        query = query.bind(tid);
    }
    query
        .fetch_all(&db.pool)
        .await?
        .iter()
        .map(|r| {
            Ok((
                r.try_get("parent_id")?,
                r.try_get("id")?,
                r.try_get("post_date")?,
            ))
        })
        .collect()
}

pub async fn load_unread(
    db: &Db,
    snapshot: &SiteSnapshot,
    accessible_cats: &[i64],
    user: Option<&CurrentUser>,
) -> Result<Vec<TopicListItem>, sqlx::Error> {
    if accessible_cats.is_empty() {
        return Ok(Vec::new());
    }
    let markers = match user {
        Some(u) => crate::read_markers::ReadMarkers::load(db, u.id).await?,
        None => Default::default(),
    };
    let cleared = if markers.cleared.is_empty() {
        (Utc::now() - Duration::days(30))
            .format("%Y-%m-%d %H:%M:%S")
            .to_string()
    } else {
        markers.cleared.clone()
    };

    let ph = vec!["?"; accessible_cats.len()].join(",");
    let t_tbl = db.table("forum_topics");
    let f_tbl = db.table("forum_forums");
    let p_tbl = db.table("forum_posts");
    let u_tbl = db.table("users");

    // Step 1: get accessible non-private forum IDs (tiny table, ~20 rows).
    let mut fq = crate::db::raw_query(format!(
        "SELECT id, name, slug FROM {f_tbl} WHERE parent_id IN ({ph}) AND forum_status <> 'private'"
    ));
    for cid in accessible_cats {
        fq = fq.bind(*cid);
    }
    let forum_rows = fq.fetch_all(&db.pool).await?;
    if forum_rows.is_empty() {
        return Ok(Vec::new());
    }
    let mut forum_meta: HashMap<i64, (String, String)> = HashMap::new();
    let mut forum_ids: Vec<i64> = Vec::with_capacity(forum_rows.len());
    for r in forum_rows {
        let fid: i64 = r.try_get("id")?;
        forum_ids.push(fid);
        forum_meta.insert(
            fid,
            (
                unslash_col(&r, "name"),
                r.try_get("slug").unwrap_or_default(),
            ),
        );
    }

    // Step 2: scan ONLY the newest 600 posts in accessible forums by PRIMARY KEY DESC (~1ms, zero full-table GROUP BY!).
    let fph = vec!["?"; forum_ids.len()].join(",");
    let pdate_expr = db.date_text("date");
    let mut pq = crate::db::raw_query(format!(
        "SELECT id, parent_id, {pdate_expr} AS post_date FROM {p_tbl} \
         WHERE forum_id IN ({fph}) AND date > ? ORDER BY id DESC LIMIT 600"
    ));
    for fid in &forum_ids {
        pq = pq.bind(*fid);
    }
    let recent_posts = pq.bind(&cleared).fetch_all(&db.pool).await?;

    // Deduplicate to latest post per unread topic in Rust memory (preserving recency order).
    let mut candidate_tids: Vec<i64> = Vec::new();
    let mut latest_by_topic: HashMap<i64, (i64, String)> = HashMap::new();
    for r in recent_posts {
        let pid: i64 = r.try_get("id")?;
        let tid: i64 = r.try_get("parent_id")?;
        let pdate: String = r.try_get("post_date").unwrap_or_default();
        if latest_by_topic.contains_key(&tid) {
            continue;
        }
        if markers.is_read(tid, pid, &pdate) {
            continue;
        }
        latest_by_topic.insert(tid, (pid, pdate));
        candidate_tids.push(tid);
        if candidate_tids.len() >= 50 {
            break;
        }
    }
    if candidate_tids.is_empty() {
        return Ok(Vec::new());
    }

    // Step 3: hydrate those <= 50 unread topics by PRIMARY KEY IN (...).
    let tph = vec!["?"; candidate_tids.len()].join(",");
    let mut tq = crate::db::raw_query(format!(
        "SELECT t.id, t.name, t.slug, t.parent_id, t.author_id, t.views, t.sticky, t.closed, t.approved, \
                (SELECT COUNT(*) FROM {p_tbl} p WHERE p.parent_id = t.id) AS post_count \
         FROM {t_tbl} t WHERE t.id IN ({tph}) AND t.approved = 1"
    ));
    for tid in &candidate_tids {
        tq = tq.bind(*tid);
    }
    let trows = tq.fetch_all(&db.pool).await?;

    let mut by_id: HashMap<i64, TopicListItem> = HashMap::new();
    let mut author_ids = Vec::new();
    let ppp = snapshot.options.posts_per_page.max(1);
    for r in trows {
        let tid: i64 = r.try_get("id")?;
        let fid: i64 = r.try_get("parent_id").unwrap_or(0);
        let aid: i64 = r.try_get("author_id").unwrap_or(0);
        if aid > 0 {
            author_ids.push(aid);
        }
        let post_count: i64 = r.try_get("post_count").unwrap_or(1);
        let (last_post_id, last_date) = latest_by_topic.get(&tid).cloned().unwrap_or_default();
        let (fname, fslug) = forum_meta.get(&fid).cloned().unwrap_or_default();
        by_id.insert(
            tid,
            TopicListItem {
                id: tid,
                name: unslash_col(&r, "name"),
                slug: r.try_get("slug").unwrap_or_default(),
                forum_id: fid,
                forum_name: fname,
                forum_slug: fslug,
                author_id: aid,
                author_name: "Deleted User".to_owned(),
                author_slug: aid.to_string(),
                views: r.try_get("views").unwrap_or(0),
                sticky: r.try_get("sticky").unwrap_or(0),
                closed: r.try_get::<i64, _>("closed").unwrap_or(0) != 0,
                approved: true,
                answers: (post_count - 1).max(0),
                pages: ((post_count + ppp - 1) / ppp).max(1),
                last_post_id,
                last_post_rel: content::format_relative_time(&last_date),
                last_post_date: last_date,
                last_author_name: String::new(),
                last_author_slug: String::new(),
            },
        );
    }

    let umap = load_basic_users(db, &mut author_ids, &u_tbl).await?;
    let mut out = Vec::with_capacity(by_id.len());
    for tid in candidate_tids {
        if let Some(mut item) = by_id.remove(&tid) {
            if let Some((dn, slug)) = umap.get(&item.author_id) {
                item.author_name = dn.clone();
                item.author_slug = slug.clone();
            }
            out.push(item);
        }
    }
    Ok(out)
}

#[derive(Debug, Clone, Serialize)]
pub struct ReportRow {
    pub post_id: i64,
    pub topic_id: i64,
    pub topic_name: String,
    pub topic_slug: String,
    pub author_name: String,
    pub reporter_name: String,
    pub excerpt: String,
    pub date_rel: String,
}

pub async fn load_reports(db: &Db) -> Result<Vec<ReportRow>, sqlx::Error> {
    let r_tbl = db.table("forum_reports");
    let p_tbl = db.table("forum_posts");
    let t_tbl = db.table("forum_topics");
    let u_tbl = db.table("users");
    let date_expr = db.date_text("p.date");
    let sql = format!(
        "SELECT r.post_id, p.text, {date_expr} AS post_date, \
                t.id AS topic_id, t.name AS topic_name, t.slug AS topic_slug, \
                COALESCE(ua.display_name, ua.user_login, 'Deleted User') AS author_name, \
                COALESCE(ur.display_name, ur.user_login, 'User') AS reporter_name \
         FROM {r_tbl} r \
         INNER JOIN {p_tbl} p ON p.id = r.post_id \
         INNER JOIN {t_tbl} t ON t.id = p.parent_id \
         LEFT JOIN {u_tbl} ua ON ua.ID = p.author_id \
         LEFT JOIN {u_tbl} ur ON ur.ID = r.reporter_id \
         ORDER BY r.post_id DESC LIMIT 100"
    );
    let rows = crate::db::raw_query(sql).fetch_all(&db.pool).await?;
    let mut out = Vec::with_capacity(rows.len());
    for r in rows {
        let pdate: String = r.try_get("post_date").unwrap_or_default();
        let raw_text: String = r
            .try_get::<Option<String>, _>("text")
            .ok()
            .flatten()
            .unwrap_or_default();
        out.push(ReportRow {
            post_id: r.try_get("post_id")?,
            topic_id: r.try_get("topic_id")?,
            topic_name: unslash_col(&r, "topic_name"),
            topic_slug: r.try_get("topic_slug").unwrap_or_default(),
            author_name: r.try_get("author_name").unwrap_or_default(),
            reporter_name: r.try_get("reporter_name").unwrap_or_default(),
            excerpt: content::plain_excerpt(&raw_text, 220),
            date_rel: content::format_relative_time(&pdate),
        });
    }
    Ok(out)
}

pub async fn load_unapproved_topics(db: &Db) -> Result<Vec<TopicListItem>, sqlx::Error> {
    let t_tbl = db.table("forum_topics");
    let f_tbl = db.table("forum_forums");
    let u_tbl = db.table("users");
    let sql = format!(
        "SELECT t.id, t.name, t.slug, t.parent_id, t.author_id, t.views, t.sticky, t.closed, \
                f.name AS forum_name, f.slug AS forum_slug, \
                COALESCE(u.display_name, u.user_login, 'Deleted User') AS author_name, \
                COALESCE(u.user_nicename, '') AS author_slug \
         FROM {t_tbl} t \
         INNER JOIN {f_tbl} f ON f.id = t.parent_id \
         LEFT JOIN {u_tbl} u ON u.ID = t.author_id \
         WHERE t.approved = 0 ORDER BY t.id DESC LIMIT 100"
    );
    let rows = crate::db::raw_query(sql).fetch_all(&db.pool).await?;
    let mut out = Vec::with_capacity(rows.len());
    for r in rows {
        let aid: i64 = r.try_get("author_id").unwrap_or(0);
        let aslug: String = r.try_get("author_slug").unwrap_or_default();
        out.push(TopicListItem {
            id: r.try_get("id")?,
            name: unslash_col(&r, "name"),
            slug: r.try_get("slug").unwrap_or_default(),
            forum_id: r.try_get("parent_id").unwrap_or(0),
            forum_name: unslash_col(&r, "forum_name"),
            forum_slug: r.try_get("forum_slug").unwrap_or_default(),
            author_id: aid,
            author_name: r.try_get("author_name").unwrap_or_default(),
            author_slug: if aslug.is_empty() {
                aid.to_string()
            } else {
                aslug
            },
            views: r.try_get("views").unwrap_or(0),
            sticky: r.try_get("sticky").unwrap_or(0),
            closed: r.try_get::<i64, _>("closed").unwrap_or(0) != 0,
            approved: false,
            answers: 0,
            pages: 1,
            last_post_id: 0,
            last_post_date: String::new(),
            last_post_rel: String::new(),
            last_author_name: String::new(),
            last_author_slug: String::new(),
        });
    }
    Ok(out)
}
