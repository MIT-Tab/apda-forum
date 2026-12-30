//! WordPress forum options, categories, usergroups, page access rules, and site nav menu loader.

use std::collections::HashMap;

use serde::Serialize;
use sqlx::Row;

use crate::{
    db::Db,
    php_serialize::{self, PhpValue},
};

#[derive(Debug, Clone, Serialize)]
pub struct ForumOptions {
    pub forum_title: String,
    pub forum_description: String,
    pub location: i64,
    pub posts_per_page: i64,
    pub topics_per_page: i64,
    pub members_per_page: i64,
    pub activities_per_page: i64,
    pub activity_days: i64,
    pub allow_guest_postings: bool,
    pub allowed_filetypes: Vec<String>,
    pub allow_file_uploads: bool,
    pub upload_permission: String,
    pub hide_uploads_from_guests: bool,
    pub hide_profiles_from_guests: bool,
    pub uploads_maximum_number: usize,
    pub uploads_maximum_size_bytes: usize,
    pub uploads_show_thumbnails: bool,
    pub allow_signatures: bool,
    pub enable_avatars: bool,
    pub enable_mentioning: bool,
    pub enable_reactions: bool,
    pub reactions_show_names: bool,
    pub enable_search: bool,
    pub enable_profiles: bool,
    pub enable_memberslist: bool,
    pub memberslist_loggedin_only: bool,
    pub count_topic_views: bool,
    pub reports_enabled: bool,
    pub show_who_is_online: bool,
    pub show_statistics: bool,
    pub enable_breadcrumbs: bool,
    pub highlight_admin: bool,
    pub highlight_authors: bool,
    pub show_author_posts_counter: bool,
    pub show_edit_date: bool,
    pub minimum_time_between_posts: i64,
    pub enable_edit_post: bool,
    pub time_limit_edit_posts: i64,
    pub enable_delete_post: bool,
    pub time_limit_delete_posts: i64,
    pub enable_delete_topic: bool,
    pub time_limit_delete_topics: i64,
    pub enable_open_topic: bool,
    pub enable_close_topic: bool,
    pub require_login: bool,
    pub require_login_posts: bool,
    pub approval_for: String,
    pub enable_activity: bool,
    pub enable_polls: bool,
    pub polls_permission: String,
    pub polls_results_visible: bool,
    pub enable_spoilers: bool,
    pub hide_spoilers_from_guests: bool,
    pub enable_reputation: bool,
    pub reputation_levels: [i64; 5],
}

impl Default for ForumOptions {
    fn default() -> Self {
        Self {
            forum_title: "Forum".to_owned(),
            forum_description: String::new(),
            location: 15,
            posts_per_page: 20,
            topics_per_page: 20,
            members_per_page: 25,
            activities_per_page: 50,
            activity_days: 14,
            allow_guest_postings: false,
            allowed_filetypes: vec![
                "jpg".into(),
                "jpeg".into(),
                "gif".into(),
                "png".into(),
                "bmp".into(),
                "pdf".into(),
            ],
            allow_file_uploads: true,
            upload_permission: "loggedin".to_owned(),
            hide_uploads_from_guests: false,
            hide_profiles_from_guests: true,
            uploads_maximum_number: 5,
            uploads_maximum_size_bytes: 10 * 1024 * 1024,
            uploads_show_thumbnails: true,
            allow_signatures: true,
            enable_avatars: true,
            enable_mentioning: true,
            enable_reactions: true,
            reactions_show_names: true,
            enable_search: true,
            enable_profiles: true,
            enable_memberslist: true,
            memberslist_loggedin_only: true,
            count_topic_views: true,
            reports_enabled: true,
            show_who_is_online: true,
            show_statistics: true,
            enable_breadcrumbs: true,
            highlight_admin: true,
            highlight_authors: true,
            show_author_posts_counter: true,
            show_edit_date: true,
            minimum_time_between_posts: 30,
            enable_edit_post: true,
            time_limit_edit_posts: 0,
            enable_delete_post: false,
            time_limit_delete_posts: 3,
            enable_delete_topic: false,
            time_limit_delete_topics: 3,
            enable_open_topic: false,
            enable_close_topic: false,
            require_login: false,
            require_login_posts: false,
            approval_for: "guests".to_owned(),
            enable_activity: true,
            enable_polls: true,
            polls_permission: "loggedin".to_owned(),
            polls_results_visible: false,
            enable_spoilers: true,
            hide_spoilers_from_guests: false,
            enable_reputation: true,
            reputation_levels: [10, 25, 50, 100, 250],
        }
    }
}

#[derive(Debug, Clone, Serialize)]
pub struct CategoryMeta {
    pub id: i64,
    pub name: String,
    pub slug: String,
    pub order: i64,
    pub access: String,
    pub usergroups: Vec<i64>,
}

#[derive(Debug, Clone, Serialize)]
pub struct UsergroupMeta {
    pub id: i64,
    pub term_taxonomy_id: i64,
    pub name: String,
    pub slug: String,
    pub color: String,
    pub visibility: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct NavMenuItem {
    pub title: String,
    pub url: String,
    pub target: String,
    pub nested: bool,
    pub children: Vec<NavMenuItem>,
}

#[derive(Debug, Clone)]
pub struct SiteSnapshot {
    pub options: ForumOptions,
    pub site_url: String,
    pub blog_name: String,
    pub login_slug: Option<String>,
    pub rcbr_roles: Vec<String>,
    pub categories: Vec<CategoryMeta>,
    pub usergroups: HashMap<i64, UsergroupMeta>,
    pub nav_menu: Vec<NavMenuItem>,
}

impl SiteSnapshot {
    pub fn category_by_id(&self, id: i64) -> Option<&CategoryMeta> {
        self.categories.iter().find(|c| c.id == id)
    }

    pub fn apda_members_group(&self) -> Option<&UsergroupMeta> {
        self.usergroups
            .values()
            .filter(|ug| ug.slug == "apda-members")
            .min_by_key(|ug| ug.id)
    }

    pub fn login_base_url(&self) -> String {
        match self.login_slug.as_deref() {
            Some(slug) if !slug.is_empty() => format!("{}/{slug}/", self.site_url),
            _ => format!("{}/wp-login.php", self.site_url),
        }
    }
}

pub async fn load_site_snapshot(
    db: &Db,
    fallback_site_url: &str,
) -> Result<SiteSnapshot, sqlx::Error> {
    let opt_table = db.table("options");
    let opt_sql = format!(
        "SELECT option_name, option_value FROM {opt_table} \
         WHERE option_name IN ('asgarosforum_options', 'siteurl', 'blogname', 'whl_page', 'theme_mods_bloghash')"
    );
    let rows = crate::db::raw_query(opt_sql).fetch_all(&db.pool).await?;

    let mut opt_map: HashMap<String, String> = HashMap::new();
    for row in rows {
        let k: String = row.try_get("option_name")?;
        let v: String = row.try_get("option_value").unwrap_or_default();
        opt_map.insert(k, v);
    }

    let options = opt_map
        .get("asgarosforum_options")
        .and_then(|raw| parse_forum_options(raw))
        .unwrap_or_default();

    let site_url = opt_map
        .get("siteurl")
        .map(|s| s.trim().trim_end_matches('/').to_owned())
        .filter(|s| !s.is_empty())
        .unwrap_or_else(|| fallback_site_url.trim_end_matches('/').to_owned());

    let blog_name = opt_map
        .get("blogname")
        .map(|s| s.trim().to_owned())
        .filter(|s| !s.is_empty())
        .unwrap_or_else(|| "APDA".to_owned());

    let login_slug = opt_map
        .get("whl_page")
        .map(|s| s.trim().trim_matches('/').to_owned())
        .filter(|s| !s.is_empty());

    // Load _mkdo_rcbr_roles on the WordPress page hosting [forum] (options.location).
    let pm_table = db.table("postmeta");
    let rcbr_sql = format!(
        "SELECT meta_value FROM {pm_table} WHERE post_id = ? AND meta_key = '_mkdo_rcbr_roles' LIMIT 1"
    );
    let rcbr_roles = crate::db::raw_scalar::<String>(rcbr_sql)
        .bind(options.location)
        .fetch_optional(&db.pool)
        .await?
        .and_then(|raw| php_serialize::unserialize(&raw))
        .map(|v| v.as_string_vec())
        .unwrap_or_default();

    // Load categories & usergroups in two clean indexed queries.
    let terms = db.table("terms");
    let tt = db.table("term_taxonomy");
    let tm = db.table("termmeta");

    let tax_sql = format!(
        "SELECT tt.term_taxonomy_id, tt.taxonomy, t.term_id, t.name, t.slug \
         FROM {tt} tt INNER JOIN {terms} t ON t.term_id = tt.term_id \
         WHERE tt.taxonomy IN ('asgarosforum-category', 'asgarosforum-usergroup')"
    );
    let tax_rows = crate::db::raw_query(tax_sql).fetch_all(&db.pool).await?;

    let meta_sql = format!(
        "SELECT tm.term_id, tm.meta_key, tm.meta_value \
         FROM {tm} tm INNER JOIN {tt} tt ON tt.term_id = tm.term_id \
         WHERE tt.taxonomy IN ('asgarosforum-category', 'asgarosforum-usergroup')"
    );
    let meta_rows = crate::db::raw_query(meta_sql).fetch_all(&db.pool).await?;
    let mut term_meta: HashMap<i64, HashMap<String, String>> = HashMap::new();
    for row in meta_rows {
        let tid: i64 = row.try_get("term_id")?;
        let mk: String = row.try_get("meta_key")?;
        let mv: String = row.try_get("meta_value").unwrap_or_default();
        term_meta.entry(tid).or_default().insert(mk, mv);
    }

    let mut categories = Vec::new();
    let mut usergroups = HashMap::new();
    for row in tax_rows {
        let taxonomy: String = row.try_get("taxonomy")?;
        let term_id: i64 = row.try_get("term_id")?;
        let ttid: i64 = row.try_get("term_taxonomy_id")?;
        let name: String = row.try_get("name")?;
        let slug: String = row.try_get("slug")?;
        let meta = term_meta.get(&term_id);

        if taxonomy == "asgarosforum-category" {
            let order = meta
                .and_then(|m| m.get("order"))
                .and_then(|v| v.trim().parse::<i64>().ok())
                .unwrap_or(1);
            let access = meta
                .and_then(|m| m.get("category_access"))
                .cloned()
                .filter(|s| !s.is_empty())
                .unwrap_or_else(|| "everyone".to_owned());
            let groups = meta
                .and_then(|m| m.get("usergroups"))
                .and_then(|raw| php_serialize::unserialize(raw))
                .map(|v| v.as_i64_vec())
                .unwrap_or_default();
            categories.push(CategoryMeta {
                id: term_id,
                name,
                slug,
                order,
                access,
                usergroups: groups,
            });
        } else if taxonomy == "asgarosforum-usergroup" {
            let color = meta
                .and_then(|m| m.get("usergroup-color"))
                .cloned()
                .filter(|s| !s.is_empty())
                .unwrap_or_else(|| "#444444".to_owned());
            let visibility = meta
                .and_then(|m| m.get("usergroup-visibility"))
                .cloned()
                .filter(|s| !s.is_empty())
                .unwrap_or_else(|| "normal".to_owned());
            usergroups.insert(
                term_id,
                UsergroupMeta {
                    id: term_id,
                    term_taxonomy_id: ttid,
                    name,
                    slug,
                    color,
                    visibility,
                },
            );
        }
    }
    categories.sort_by_key(|c| (c.order, c.id));

    let nav_menu = load_primary_nav_menu(db, opt_map.get("theme_mods_bloghash"), &site_url)
        .await
        .unwrap_or_default();

    Ok(SiteSnapshot {
        options,
        site_url,
        blog_name,
        login_slug,
        rcbr_roles,
        categories,
        usergroups,
        nav_menu,
    })
}

async fn load_primary_nav_menu(
    db: &Db,
    theme_mods_raw: Option<&String>,
    site_url: &str,
) -> Result<Vec<NavMenuItem>, sqlx::Error> {
    let menu_term_id = theme_mods_raw
        .and_then(|raw| php_serialize::unserialize(raw))
        .and_then(|v| v.get("nav_menu_locations").cloned())
        .and_then(|locs| locs.get("bloghash-primary").and_then(PhpValue::as_i64))
        .unwrap_or(0);
    if menu_term_id <= 0 {
        return Ok(Vec::new());
    }

    let posts = db.table("posts");
    let tr = db.table("term_relationships");
    let tt = db.table("term_taxonomy");
    let pm = db.table("postmeta");

    let sql = format!(
        "SELECT p.ID, p.post_title, p.menu_order \
         FROM {posts} p \
         INNER JOIN {tr} tr ON tr.object_id = p.ID \
         INNER JOIN {tt} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id \
         WHERE tt.taxonomy = 'nav_menu' AND tt.term_id = ? AND p.post_status = 'publish' \
         ORDER BY p.menu_order ASC, p.ID ASC"
    );
    let rows = crate::db::raw_query(sql)
        .bind(menu_term_id)
        .fetch_all(&db.pool)
        .await?;
    if rows.is_empty() {
        return Ok(Vec::new());
    }

    let mut ids = Vec::with_capacity(rows.len());
    let mut base_titles: HashMap<i64, String> = HashMap::new();
    for r in &rows {
        let id: i64 = r.try_get("ID")?;
        let title: String = r.try_get("post_title").unwrap_or_default();
        ids.push(id);
        base_titles.insert(id, title);
    }

    let ph = vec!["?"; ids.len()].join(",");
    let pm_sql = format!(
        "SELECT post_id, meta_key, meta_value FROM {pm} \
         WHERE post_id IN ({ph}) AND meta_key IN \
         ('_menu_item_menu_item_parent', '_menu_item_url', '_menu_item_object_id', '_menu_item_type', '_menu_item_target')"
    );
    let mut pmq = crate::db::raw_query(pm_sql);
    for id in &ids {
        pmq = pmq.bind(*id);
    }
    let pm_rows = pmq.fetch_all(&db.pool).await?;
    let mut meta: HashMap<i64, HashMap<String, String>> = HashMap::new();
    for r in pm_rows {
        let pid: i64 = r.try_get("post_id")?;
        let mk: String = r.try_get("meta_key")?;
        let mv: String = r.try_get("meta_value").unwrap_or_default();
        meta.entry(pid).or_default().insert(mk, mv);
    }

    // Resolve referenced WordPress page titles & slugs for `post_type` menu items.
    let mut obj_ids: Vec<i64> = Vec::new();
    for m in meta.values() {
        if m.get("_menu_item_type").map(String::as_str) == Some("post_type")
            && let Some(oid) = m
                .get("_menu_item_object_id")
                .and_then(|v| v.parse::<i64>().ok())
            && oid > 0
        {
            obj_ids.push(oid);
        }
    }
    obj_ids.sort_unstable();
    obj_ids.dedup();
    let mut obj_info: HashMap<i64, (String, String)> = HashMap::new();
    if !obj_ids.is_empty() {
        let oph = vec!["?"; obj_ids.len()].join(",");
        let osql = format!("SELECT ID, post_title, post_name FROM {posts} WHERE ID IN ({oph})");
        let mut oq = crate::db::raw_query(osql);
        for oid in &obj_ids {
            oq = oq.bind(*oid);
        }
        for r in oq.fetch_all(&db.pool).await? {
            let oid: i64 = r.try_get("ID")?;
            let title: String = r.try_get("post_title").unwrap_or_default();
            let slug: String = r.try_get("post_name").unwrap_or_default();
            obj_info.insert(oid, (title, slug));
        }
    }

    #[derive(Clone)]
    struct RawNode {
        id: i64,
        title: String,
        url: String,
        target: String,
    }
    let mut by_parent: HashMap<i64, Vec<RawNode>> = HashMap::new();
    for id in ids {
        // Skip duplicate top-level Forum (#27) & Standings (#2280) that live in the pillar bar.
        if id == 27 || id == 2280 {
            continue;
        }
        let m = meta.get(&id);
        let parent = m
            .and_then(|mm| mm.get("_menu_item_menu_item_parent"))
            .and_then(|v| v.parse::<i64>().ok())
            .unwrap_or(0);
        let item_type = m
            .and_then(|mm| mm.get("_menu_item_type"))
            .map(String::as_str)
            .unwrap_or("custom");
        let target = m
            .and_then(|mm| mm.get("_menu_item_target"))
            .cloned()
            .unwrap_or_default();

        let mut title = base_titles.get(&id).cloned().unwrap_or_default();
        let url = if item_type == "custom" {
            m.and_then(|mm| mm.get("_menu_item_url"))
                .cloned()
                .unwrap_or_else(|| "#".to_owned())
        } else if let Some(oid) = m
            .and_then(|mm| mm.get("_menu_item_object_id"))
            .and_then(|v| v.parse::<i64>().ok())
        {
            if let Some((otitle, oslug)) = obj_info.get(&oid) {
                if title.trim().is_empty() {
                    title = otitle.clone();
                }
                if oslug.is_empty() {
                    format!("{site_url}/")
                } else {
                    format!("{site_url}/{oslug}/")
                }
            } else {
                format!("{site_url}/")
            }
        } else {
            format!("{site_url}/")
        };

        let url = canonicalize_nav_url(url, site_url);
        let title = decode_html_entities(&crate::content::strip_slashes(&title));

        if title.trim().is_empty() {
            continue;
        }
        by_parent.entry(parent).or_default().push(RawNode {
            id,
            title,
            url,
            target,
        });
    }

    fn flatten_descendants(
        parent_id: i64,
        by_parent: &HashMap<i64, Vec<RawNode>>,
        nested: bool,
        out: &mut Vec<NavMenuItem>,
        depth: usize,
    ) {
        if depth > 4 {
            return;
        }
        let Some(nodes) = by_parent.get(&parent_id) else {
            return;
        };
        for n in nodes {
            out.push(NavMenuItem {
                title: n.title.clone(),
                url: n.url.clone(),
                target: n.target.clone(),
                nested,
                children: Vec::new(),
            });
            flatten_descendants(n.id, by_parent, true, out, depth + 1);
        }
    }

    let mut top = Vec::new();
    if let Some(roots) = by_parent.get(&0) {
        for r in roots {
            let mut kids = Vec::new();
            flatten_descendants(r.id, &by_parent, false, &mut kids, 0);
            top.push(NavMenuItem {
                title: r.title.clone(),
                url: r.url.clone(),
                target: r.target.clone(),
                nested: false,
                children: kids,
            });
        }
    }
    Ok(top)
}

const UNIFIED_SCHEDULE_URL: &str = "https://results.apda.online/core/schedules/";

pub(crate) fn canonicalize_nav_url(url: String, site_url: &str) -> String {
    let trimmed = url.trim();
    let site = site_url.trim().trim_end_matches('/');
    let base = trimmed.split('#').next().unwrap_or_default();
    let (address, query) = base.split_once('?').unwrap_or((base, ""));
    let lower = address.to_ascii_lowercase();
    let local = site.to_ascii_lowercase();
    // Mirror the league site's menu aliases. Never redirect another host's
    // calculator or rewrite a similarly named page.
    let path = [
        local.as_str(),
        "https://apda.online",
        "http://apda.online",
        "https://www.apda.online",
        "http://www.apda.online",
    ]
    .iter()
    .filter(|prefix| !prefix.is_empty())
    .find_map(|prefix| lower.strip_prefix(prefix).filter(|p| p.starts_with('/')))
    .unwrap_or(&lower);
    match path {
        "/schedule" | "/schedule/" if !trimmed.contains(['?', '#']) => {
            UNIFIED_SCHEDULE_URL.to_owned()
        }
        "/calc" | "/calc/" | "/calc/index.php" => {
            let mut link = format!("{site}/point-calculator/");
            let mut separator = '?';
            for arg in query.split('&') {
                if let Some((name, count)) = arg.split_once('=')
                    && matches!(name, "teams" | "teamCount" | "schools")
                    && !count.is_empty()
                    && count.bytes().all(|c| c.is_ascii_digit())
                {
                    link.push(separator);
                    link.push_str(arg);
                    separator = '&';
                }
            }
            link
        }
        _ => url,
    }
}

pub(crate) fn decode_html_entities(raw: &str) -> String {
    if !raw.contains('&') {
        return raw.to_owned();
    }
    let bytes = raw.as_bytes();
    let mut out = String::with_capacity(raw.len());
    let mut i = 0;
    while i < bytes.len() {
        if bytes[i] == b'&'
            && let Some(rel_semi) = bytes[i + 1..].iter().position(|&b| b == b';')
            && rel_semi > 0
            && rel_semi <= 10
        {
            let entity = &raw[i + 1..i + 1 + rel_semi];
            let decoded = match entity {
                "amp" => Some("&".to_owned()),
                "lt" => Some("<".to_owned()),
                "gt" => Some(">".to_owned()),
                "quot" => Some("\"".to_owned()),
                "apos" => Some("'".to_owned()),
                "nbsp" => Some("\u{00A0}".to_owned()),
                "ndash" => Some("\u{2013}".to_owned()),
                "mdash" => Some("\u{2014}".to_owned()),
                "lsquo" => Some("\u{2018}".to_owned()),
                "rsquo" => Some("\u{2019}".to_owned()),
                "ldquo" => Some("\u{201C}".to_owned()),
                "rdquo" => Some("\u{201D}".to_owned()),
                _ if entity.starts_with("#x") || entity.starts_with("#X") => {
                    u32::from_str_radix(&entity[2..], 16)
                        .ok()
                        .and_then(char::from_u32)
                        .map(|c| c.to_string())
                }
                _ if entity.starts_with('#') => entity[1..]
                    .parse::<u32>()
                    .ok()
                    .and_then(char::from_u32)
                    .map(|c| c.to_string()),
                _ => None,
            };
            if let Some(ch) = decoded {
                out.push_str(&ch);
                i += rel_semi + 2;
                continue;
            }
        }
        let ch = raw[i..].chars().next().unwrap();
        out.push(ch);
        i += ch.len_utf8();
    }
    out
}

pub fn parse_forum_options(raw: &str) -> Option<ForumOptions> {
    let parsed = php_serialize::unserialize(raw)?;
    let mut o = ForumOptions::default();

    let s = |k: &str| parsed.get(k).and_then(PhpValue::as_str).map(str::to_owned);
    let b = |k: &str| parsed.get(k).and_then(PhpValue::as_bool);
    let i = |k: &str| parsed.get(k).and_then(PhpValue::as_i64);

    if let Some(v) = s("forum_title") {
        o.forum_title = crate::content::strip_slashes(&v);
    }
    if let Some(v) = s("forum_description") {
        o.forum_description = crate::content::strip_slashes(&v);
    }
    if let Some(v) = i("location") {
        o.location = v;
    }
    if let Some(v) = i("posts_per_page")
        && v > 0
    {
        o.posts_per_page = v.min(100);
    }
    if let Some(v) = i("topics_per_page")
        && v > 0
    {
        o.topics_per_page = v.min(100);
    }
    if let Some(v) = i("members_per_page")
        && v > 0
    {
        o.members_per_page = v.min(100);
    }
    if let Some(v) = i("activities_per_page")
        && v > 0
    {
        o.activities_per_page = v.min(100);
    }
    if let Some(v) = i("activity_days")
        && v > 0
    {
        o.activity_days = v.min(365);
    }
    if let Some(v) = b("allow_guest_postings") {
        o.allow_guest_postings = v;
    }
    if let Some(v) = s("allowed_filetypes") {
        let exts: Vec<String> = v
            .split(',')
            .map(|e| e.trim().to_ascii_lowercase())
            .filter(|e| !e.is_empty() && e.chars().all(|c| c.is_ascii_alphanumeric()))
            .collect();
        if !exts.is_empty() {
            o.allowed_filetypes = exts;
        }
    }
    if let Some(v) = b("allow_file_uploads") {
        o.allow_file_uploads = v;
    }
    if let Some(v) = s("upload_permission") {
        o.upload_permission = v;
    }
    if let Some(v) = b("hide_uploads_from_guests") {
        o.hide_uploads_from_guests = v;
    }
    if let Some(v) = b("hide_profiles_from_guests") {
        o.hide_profiles_from_guests = v;
    }
    if let Some(v) = i("uploads_maximum_number") {
        o.uploads_maximum_number = if v <= 0 { 10 } else { v as usize };
    }
    if let Some(v) = i("uploads_maximum_size") {
        let unit = s("uploads_maximum_size_unit").unwrap_or_else(|| "MB".to_owned());
        let mult: usize = match unit.as_str() {
            "KB" => 1024,
            "B" => 1,
            _ => 1024 * 1024,
        };
        o.uploads_maximum_size_bytes = if v <= 0 {
            10 * 1024 * 1024
        } else {
            (v as usize).saturating_mul(mult).min(25 * 1024 * 1024)
        };
    }
    if let Some(v) = b("uploads_show_thumbnails") {
        o.uploads_show_thumbnails = v;
    }
    if let Some(v) = b("allow_signatures") {
        o.allow_signatures = v;
    }
    if let Some(v) = b("enable_avatars") {
        o.enable_avatars = v;
    }
    if let Some(v) = b("enable_mentioning") {
        o.enable_mentioning = v;
    }
    if let Some(v) = b("enable_reactions") {
        o.enable_reactions = v;
    }
    if let Some(v) = b("reactions_show_names") {
        o.reactions_show_names = v;
    }
    if let Some(v) = b("enable_search") {
        o.enable_search = v;
    }
    if let Some(v) = b("enable_profiles") {
        o.enable_profiles = v;
    }
    if let Some(v) = b("enable_memberslist") {
        o.enable_memberslist = v;
    }
    if let Some(v) = b("memberslist_loggedin_only") {
        o.memberslist_loggedin_only = v;
    }
    if let Some(v) = b("count_topic_views") {
        o.count_topic_views = v;
    }
    if let Some(v) = b("reports_enabled") {
        o.reports_enabled = v;
    }
    if let Some(v) = b("show_who_is_online") {
        o.show_who_is_online = v;
    }
    if let Some(v) = b("show_statistics") {
        o.show_statistics = v;
    }
    if let Some(v) = b("enable_breadcrumbs") {
        o.enable_breadcrumbs = v;
    }
    if let Some(v) = b("highlight_admin") {
        o.highlight_admin = v;
    }
    if let Some(v) = b("highlight_authors") {
        o.highlight_authors = v;
    }
    if let Some(v) = b("show_author_posts_counter") {
        o.show_author_posts_counter = v;
    }
    if let Some(v) = b("show_edit_date") {
        o.show_edit_date = v;
    }
    if let Some(v) = i("minimum_time_between_posts") {
        o.minimum_time_between_posts = v.max(0);
    }
    if let Some(v) = b("enable_edit_post") {
        o.enable_edit_post = v;
    }
    if let Some(v) = i("time_limit_edit_posts") {
        o.time_limit_edit_posts = v.max(0);
    }
    if let Some(v) = b("enable_delete_post") {
        o.enable_delete_post = v;
    }
    if let Some(v) = i("time_limit_delete_posts") {
        o.time_limit_delete_posts = v.max(0);
    }
    if let Some(v) = b("enable_delete_topic") {
        o.enable_delete_topic = v;
    }
    if let Some(v) = i("time_limit_delete_topics") {
        o.time_limit_delete_topics = v.max(0);
    }
    if let Some(v) = b("enable_open_topic") {
        o.enable_open_topic = v;
    }
    if let Some(v) = b("enable_close_topic") {
        o.enable_close_topic = v;
    }
    if let Some(v) = b("require_login") {
        o.require_login = v;
    }
    if let Some(v) = b("require_login_posts") {
        o.require_login_posts = v;
    }
    if let Some(v) = s("approval_for") {
        o.approval_for = v;
    }
    if let Some(v) = b("enable_activity") {
        o.enable_activity = v;
    }
    if let Some(v) = b("enable_polls") {
        o.enable_polls = v;
    }
    if let Some(v) = s("polls_permission") {
        o.polls_permission = v;
    }
    if let Some(v) = b("polls_results_visible") {
        o.polls_results_visible = v;
    }
    if let Some(v) = b("enable_spoilers") {
        o.enable_spoilers = v;
    }
    if let Some(v) = b("hide_spoilers_from_guests") {
        o.hide_spoilers_from_guests = v;
    }
    if let Some(v) = b("enable_reputation") {
        o.enable_reputation = v;
    }
    for (idx, key) in [
        "reputation_level_1_posts",
        "reputation_level_2_posts",
        "reputation_level_3_posts",
        "reputation_level_4_posts",
        "reputation_level_5_posts",
    ]
    .iter()
    .enumerate()
    {
        if let Some(v) = i(key)
            && v > 0
        {
            o.reputation_levels[idx] = v;
        }
    }

    Some(o)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn canonicalize_nav_url_rewrites_legacy_schedule_links() {
        assert_eq!(
            canonicalize_nav_url(
                "https://apda.online/schedule/".into(),
                "https://apda.online"
            ),
            UNIFIED_SCHEDULE_URL
        );
        assert_eq!(
            canonicalize_nav_url("/schedule".into(), "https://apda.online"),
            UNIFIED_SCHEDULE_URL
        );
        assert_eq!(
            canonicalize_nav_url("https://apda.online/about/".into(), "https://apda.online"),
            "https://apda.online/about/"
        );
    }

    #[test]
    fn menu_points_to_the_shared_calculator() {
        let rewrite = |url: &str| canonicalize_nav_url(url.into(), "https://apda.online/");
        assert_eq!(rewrite("/calc/"), "https://apda.online/point-calculator/");
        assert_eq!(
            rewrite(
                "https://www.apda.online/calc/index.php?teamCount=47&schools=4&tracking=x&teams=oops"
            ),
            "https://apda.online/point-calculator/?teamCount=47&schools=4"
        );
        for url in [
            "https://elsewhere.example/calc/",
            "https://apda.online.example/calc/",
            "/calc/help",
            "/core/schedules/?season=2019",
        ] {
            assert_eq!(rewrite(url), url);
        }
    }

    #[test]
    fn decode_html_entities_handles_wordpress_menu_titles() {
        assert_eq!(
            decode_html_entities("Guide to APDA &#038; FAQs"),
            "Guide to APDA & FAQs"
        );
        assert_eq!(
            decode_html_entities("Guide to APDA &amp; FAQs"),
            "Guide to APDA & FAQs"
        );
        assert_eq!(
            decode_html_entities("President&#8217;s Note &#x26; Rules"),
            "President\u{2019}s Note & Rules"
        );
    }
}
