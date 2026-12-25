//! Axum HTTP router, template rendering, caching, and request handlers for APDA Forum.

use std::{collections::HashMap, sync::LazyLock};

use axum::{
    Form, Json, Router,
    body::Bytes,
    extract::{Multipart, OriginalUri, Path, Query, State},
    http::{HeaderMap, HeaderValue, StatusCode, header},
    response::{Html, IntoResponse, Redirect, Response},
    routing::{get, post},
};
use minijinja::{AutoEscape, Environment, context};
use serde::{Deserialize, Serialize};
use serde_json::json;
use sqlx::Row;

use crate::{
    AppState,
    auth::CurrentUser,
    content,
    forum_reads::{self, SearchFilters},
    forum_writes::{self, UploadedFile, WriteError},
    notify::NotifyEvent,
    options::SiteSnapshot,
    permissions, reactions,
};

const APDA_NAV_CSS: &str = include_str!("../../scripts/deploy/apda-nav/apda-nav.css");
const APDA_NAV_JS: &str = include_str!("../../scripts/deploy/apda-nav/apda-nav.js");
const FORUM_CSS: &str = include_str!("../assets/forum.css");
const FORUM_JS: &str = include_str!("../assets/forum.js");
const FONT_400: &[u8] = include_bytes!("../assets/fonts/bvp-400.woff2");
const FONT_500: &[u8] = include_bytes!("../assets/fonts/bvp-500.woff2");
const FONT_600: &[u8] = include_bytes!("../assets/fonts/bvp-600.woff2");
const FONT_700: &[u8] = include_bytes!("../assets/fonts/bvp-700.woff2");

// All forum counters use regular plurals (post/posts, view/views, etc.).
fn count_label(count: i64, label: &str) -> String {
    let mut digits = count.to_string();
    let len = digits.len();
    for offset in (3..len - usize::from(count < 0)).step_by(3) {
        digits.insert(len - offset, ',');
    }
    let suffix = if count == 1 { "" } else { "s" };
    format!("{digits} {label}{suffix}")
}

// The navigation and forum assets ship inside the binary. WordPress publishes
// the shared theme separately, even while this process is running.
fn asset_key(parts: &[&str]) -> String {
    let mut hash = ring::digest::Context::new(&ring::digest::SHA256);
    for part in parts {
        hash.update(part.as_bytes());
    }
    hex::encode(&hash.finish().as_ref()[..8])
}

fn wordpress_revision(marker: &str) -> Option<&str> {
    let value = marker.trim();
    (value.len() == 40 && value.bytes().all(|b| b.is_ascii_hexdigit())).then(|| &value[..12])
}

fn web_skin_version() -> String {
    static FALLBACK: LazyLock<String> =
        LazyLock::new(|| asset_key(&[include_str!("../../skin/apda-web/apda-web.css")]));
    std::fs::read_to_string("/var/lib/apda-forum-deploy/asset-version")
        .ok()
        .as_deref()
        .and_then(wordpress_revision)
        .unwrap_or(&FALLBACK)
        .to_owned()
}

static TEMPLATES: LazyLock<Environment<'static>> = LazyLock::new(|| {
    let mut env = Environment::new();
    env.add_global(
        "asset_version",
        asset_key(&[APDA_NAV_CSS, APDA_NAV_JS, FORUM_CSS, FORUM_JS]),
    );
    env.add_function("web_skin_version", web_skin_version);
    env.add_filter("count_label", count_label);
    env.set_auto_escape_callback(|_| AutoEscape::Html);
    let views: &[(&str, &str)] = &[
        ("base.html", include_str!("../templates/base.html")),
        (
            "_pagination.html",
            include_str!("../templates/_pagination.html"),
        ),
        ("overview.html", include_str!("../templates/overview.html")),
        ("forum.html", include_str!("../templates/forum.html")),
        ("topic.html", include_str!("../templates/topic.html")),
        ("activity.html", include_str!("../templates/activity.html")),
        ("search.html", include_str!("../templates/search.html")),
        ("unread.html", include_str!("../templates/unread.html")),
        ("members.html", include_str!("../templates/members.html")),
        ("profile.html", include_str!("../templates/profile.html")),
        ("history.html", include_str!("../templates/history.html")),
        ("editor.html", include_str!("../templates/editor.html")),
        (
            "mod_queue.html",
            include_str!("../templates/mod_queue.html"),
        ),
    ];
    for (name, src) in views {
        env.add_template(name, src)
            .unwrap_or_else(|e| panic!("failed to compile template {name}: {e}"));
    }
    env
});

#[derive(Serialize)]
struct Breadcrumb {
    label: String,
    url: Option<String>,
}

#[derive(Debug, Clone, Serialize)]
struct Pagination {
    page: i64,
    total_pages: i64,
    first_url: Option<String>,
    prev_url: Option<String>,
    next_url: Option<String>,
    last_url: Option<String>,
    filters: Vec<(String, String)>,
}

impl Pagination {
    fn new(base_url: &str, page: i64, total_pages: i64) -> Self {
        let total_pages = total_pages.max(1);
        let page = page.clamp(1, total_pages);
        let sep = if base_url.contains('?') { '&' } else { '?' };
        let page_url = |p: i64| format!("{base_url}{sep}part={p}");
        // GET forms replace the query string. Re-submit search and directory
        // filters when a reader jumps directly to a page.
        let filters = base_url
            .split_once('?')
            .map(|(_, query)| {
                url::form_urlencoded::parse(query.as_bytes())
                    .into_owned()
                    .collect()
            })
            .unwrap_or_default();
        Self {
            page,
            total_pages,
            first_url: (page > 1).then(|| page_url(1)),
            prev_url: (page > 1).then(|| page_url(page - 1)),
            next_url: (page < total_pages).then(|| page_url(page + 1)),
            last_url: (page < total_pages).then(|| page_url(total_pages)),
            filters,
        }
    }
}

pub fn router(state: AppState) -> Router {
    Router::new()
        // Health checks
        .route("/healthz", get(healthz))
        .route("/forum/healthz", get(healthz))
        // Static assets (embedded, immutable)
        .route("/forum/assets/apda-nav.css", get(asset_nav_css))
        .route("/forum/assets/apda-nav.js", get(asset_nav_js))
        .route("/forum/assets/forum.css", get(asset_css))
        .route("/forum/assets/forum.js", get(asset_js))
        .route("/forum/assets/fonts/{file}", get(asset_font))
        // SSO revocation webhook from WordPress
        .route("/forum/sso/revoke/", post(sso_revoke))
        .route("/forum/sso/revoke", post(sso_revoke))
        // Core forum reads (support with and without trailing slash)
        .route("/forum", get(overview))
        .route("/forum/", get(overview))
        .route("/forum/forum/{slug}", get(forum_view))
        .route("/forum/forum/{slug}/", get(forum_view))
        .route("/forum/topic/{slug}", get(topic_view))
        .route("/forum/topic/{slug}/", get(topic_view))
        .route("/forum/activity", get(activity_view))
        .route("/forum/activity/", get(activity_view))
        .route("/forum/search", get(search_view))
        .route("/forum/search/", get(search_view))
        .route("/forum/unread", get(unread_view))
        .route("/forum/unread/", get(unread_view))
        .route(
            "/forum/markallread",
            get(mark_all_read_get).post(mark_all_read_post),
        )
        .route(
            "/forum/markallread/",
            get(mark_all_read_get).post(mark_all_read_post),
        )
        .route("/forum/members", get(members_view))
        .route("/forum/members/", get(members_view))
        .route("/forum/profile/{slug}", get(profile_view))
        .route("/forum/profile/{slug}/", get(profile_view))
        .route("/forum/history/{slug}", get(history_view))
        .route("/forum/history/{slug}/", get(history_view))
        .route("/forum/reports", get(reports_view))
        .route("/forum/reports/", get(reports_view))
        .route("/forum/unapproved", get(unapproved_view))
        .route("/forum/unapproved/", get(unapproved_view))
        // Forum writes & moderation
        .route(
            "/forum/addtopic/{forum_id}",
            get(add_topic_form).post(add_topic_submit),
        )
        .route(
            "/forum/addtopic/{forum_id}/",
            get(add_topic_form).post(add_topic_submit),
        )
        .route("/forum/addpost/{topic_id}", post(add_post_submit))
        .route("/forum/addpost/{topic_id}/", post(add_post_submit))
        .route(
            "/forum/editpost/{post_id}",
            get(edit_post_form).post(edit_post_submit),
        )
        .route(
            "/forum/editpost/{post_id}/",
            get(edit_post_form).post(edit_post_submit),
        )
        .route("/forum/post/{post_id}/delete", post(delete_post_submit))
        .route("/forum/topic/{topic_id}/delete", post(delete_topic_submit))
        .route("/forum/topic/{topic_id}/sticky", post(toggle_sticky_submit))
        .route("/forum/topic/{topic_id}/close", post(toggle_close_submit))
        .route(
            "/forum/topic/{topic_id}/approve",
            post(approve_topic_submit),
        )
        .route(
            "/forum/movetopic/{topic_id}",
            get(move_topic_form).post(move_topic_submit),
        )
        .route(
            "/forum/movetopic/{topic_id}/",
            get(move_topic_form).post(move_topic_submit),
        )
        .route("/forum/poll/{topic_id}/vote", post(vote_poll_submit))
        .route("/forum/report/{post_id}", post(report_post_submit))
        .route(
            "/forum/reports/{post_id}/dismiss",
            post(dismiss_report_submit),
        )
        .route("/forum/profile/{user_id}/ban", post(toggle_ban_submit))
        .route(
            "/forum/permissions/grant/{user_id}",
            post(grant_permissions_submit),
        )
        .route(
            "/forum/permissions/grant/{user_id}/",
            post(grant_permissions_submit),
        )
        // Reactions API
        .route("/forum/api/react", post(react_api))
        .route("/forum/wp-json/asgaros-forum/v1/reaction", post(react_api))
        .with_state(state)
}

fn with_engine_header(mut resp: Response) -> Response {
    resp.headers_mut().insert(
        header::HeaderName::from_static("x-forum-engine"),
        HeaderValue::from_static("apda-forum-rust"),
    );
    resp
}

fn html_response(status: StatusCode, body: String) -> Response {
    let mut resp = (status, Html(body)).into_response();
    resp.headers_mut().insert(
        header::CACHE_CONTROL,
        HeaderValue::from_static("private, no-store"),
    );
    resp.headers_mut()
        .insert(header::VARY, HeaderValue::from_static("Cookie"));
    with_engine_header(resp)
}

fn render_template(name: &str, ctx: minijinja::Value) -> Response {
    match TEMPLATES.get_template(name).and_then(|t| t.render(ctx)) {
        Ok(rendered) => html_response(StatusCode::OK, rendered),
        Err(err) => html_response(
            StatusCode::INTERNAL_SERVER_ERROR,
            format!("Template render error: {err}"),
        ),
    }
}

fn login_redirect(snapshot: &SiteSnapshot, uri: &OriginalUri) -> Response {
    let return_url = format!("{}{}", snapshot.site_url, uri.0);
    let q = url::form_urlencoded::Serializer::new(String::new())
        .append_pair("error", "mkdo-rcbr-no-access")
        .append_pair("redirect_to", &return_url)
        .finish();
    let target = format!("{}?{q}", snapshot.login_base_url());
    with_engine_header((StatusCode::FOUND, [(header::LOCATION, target)]).into_response())
}

async fn resolve_context(
    state: &AppState,
    headers: &HeaderMap,
) -> Result<(SiteSnapshot, Option<CurrentUser>), Response> {
    let snapshot = state.site_snapshot().await.map_err(|_| {
        html_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Forum database is temporarily unavailable.".to_owned(),
        )
    })?;
    let user = state
        .auth
        .resolve_user(&state.db, headers, &snapshot.site_url)
        .await
        .map_err(|_| {
            html_response(
                StatusCode::SERVICE_UNAVAILABLE,
                "Authentication check failed.".to_owned(),
            )
        })?;
    Ok((snapshot, user))
}

fn base_urls(state: &AppState, snapshot: &SiteSnapshot, uri: &OriginalUri) -> (String, String) {
    let return_url = format!("{}{}", snapshot.site_url, uri.0);
    let q = url::form_urlencoded::Serializer::new(String::new())
        .append_pair("redirect_to", &return_url)
        .finish();
    let login_url = format!("{}?{q}", snapshot.login_base_url());
    let logout_url = state.auth.logout_url(&snapshot.site_url, &return_url);
    (login_url, logout_url)
}

async fn healthz(State(state): State<AppState>) -> Response {
    let db_ok = sqlx::query_scalar::<_, i64>("SELECT 1")
        .fetch_one(&state.db.pool)
        .await
        .is_ok();
    let status = if db_ok {
        StatusCode::OK
    } else {
        StatusCode::SERVICE_UNAVAILABLE
    };
    with_engine_header(
        (
            status,
            Json(json!({
                "status": if db_ok { "ok" } else { "degraded" },
                "engine": "apda-forum-rust",
                "version": env!("CARGO_PKG_VERSION"),
                "db": db_ok,
            })),
        )
            .into_response(),
    )
}

async fn asset_nav_css() -> Response {
    with_engine_header(
        (
            [
                (header::CONTENT_TYPE, "text/css; charset=utf-8"),
                (header::CACHE_CONTROL, "public, max-age=31536000, immutable"),
            ],
            APDA_NAV_CSS,
        )
            .into_response(),
    )
}

async fn asset_nav_js() -> Response {
    with_engine_header(
        (
            [
                (
                    header::CONTENT_TYPE,
                    "application/javascript; charset=utf-8",
                ),
                (header::CACHE_CONTROL, "public, max-age=31536000, immutable"),
            ],
            APDA_NAV_JS,
        )
            .into_response(),
    )
}

async fn asset_css() -> Response {
    let mut resp = (
        [
            (header::CONTENT_TYPE, "text/css; charset=utf-8"),
            (header::CACHE_CONTROL, "public, max-age=31536000, immutable"),
        ],
        FORUM_CSS,
    )
        .into_response();
    resp.headers_mut().insert(
        header::HeaderName::from_static("x-forum-engine"),
        HeaderValue::from_static("apda-forum-rust"),
    );
    resp
}

async fn asset_js() -> Response {
    let mut resp = (
        [
            (
                header::CONTENT_TYPE,
                "application/javascript; charset=utf-8",
            ),
            (header::CACHE_CONTROL, "public, max-age=31536000, immutable"),
        ],
        FORUM_JS,
    )
        .into_response();
    resp.headers_mut().insert(
        header::HeaderName::from_static("x-forum-engine"),
        HeaderValue::from_static("apda-forum-rust"),
    );
    resp
}

async fn asset_font(Path(file): Path<String>) -> Response {
    let bytes: &[u8] = match file.as_str() {
        "bvp-400.woff2" => FONT_400,
        "bvp-500.woff2" => FONT_500,
        "bvp-600.woff2" => FONT_600,
        "bvp-700.woff2" => FONT_700,
        _ => return StatusCode::NOT_FOUND.into_response(),
    };
    (
        [
            (header::CONTENT_TYPE, "font/woff2"),
            (header::CACHE_CONTROL, "public, max-age=31536000, immutable"),
        ],
        Bytes::from_static(bytes),
    )
        .into_response()
}

#[derive(Deserialize)]
struct RevokeBody {
    ts: i64,
    sid: String,
    sig: String,
}

async fn sso_revoke(State(state): State<AppState>, raw: Bytes) -> Response {
    let parsed: Option<RevokeBody> =
        serde_json::from_slice::<RevokeBody>(&raw).ok().or_else(|| {
            let mut ts: Option<i64> = None;
            let mut sid = String::new();
            let mut sig = String::new();
            for (k, v) in url::form_urlencoded::parse(&raw) {
                match k.as_ref() {
                    "ts" => ts = v.parse::<i64>().ok(),
                    "sid" => sid = v.into_owned(),
                    "sig" => sig = v.into_owned(),
                    _ => {}
                }
            }
            Some(RevokeBody { ts: ts?, sid, sig })
        });
    let Some(body) = parsed else {
        return (StatusCode::BAD_REQUEST, Json(json!({ "ok": false }))).into_response();
    };
    let now = chrono::Utc::now().timestamp();
    if !state
        .auth
        .verify_revoke_sig(body.ts, &body.sid, &body.sig, now)
    {
        return (StatusCode::FORBIDDEN, Json(json!({ "ok": false }))).into_response();
    }
    state.auth.revoke_sid(&body.sid).await;
    (StatusCode::OK, Json(json!({ "ok": true }))).into_response()
}

#[derive(Deserialize, Default)]
struct LegacyQuery {
    view: Option<String>,
    id: Option<String>,
    part: Option<i64>,
    keywords: Option<String>,
}

async fn overview(
    State(state): State<AppState>,
    headers: HeaderMap,
    uri: OriginalUri,
    Query(q): Query<LegacyQuery>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    if !permissions::can_enter_forum(&snapshot, user.as_ref()) {
        return login_redirect(&snapshot, &uri);
    }

    // Legacy Asgaros query-string URL compatibility (?view=forum&id=..., ?view=topic&id=..., etc.)
    if let Some(view) = q.view.as_deref() {
        let part_q = q.part.map(|p| format!("?part={p}")).unwrap_or_default();
        match view {
            "forum" => {
                if let Some(id) = q.id.as_deref() {
                    return Redirect::temporary(&format!("/forum/forum/{id}/{part_q}"))
                        .into_response();
                }
            }
            "topic" => {
                if let Some(id) = q.id.as_deref() {
                    return Redirect::temporary(&format!("/forum/topic/{id}/{part_q}"))
                        .into_response();
                }
            }
            "profile" => {
                if let Some(id) = q.id.as_deref() {
                    return Redirect::temporary(&format!("/forum/profile/{id}/")).into_response();
                }
            }
            "history" => {
                if let Some(id) = q.id.as_deref() {
                    return Redirect::temporary(&format!("/forum/history/{id}/{part_q}"))
                        .into_response();
                }
            }
            "activity" => {
                return Redirect::temporary(&format!("/forum/activity/{part_q}")).into_response();
            }
            "unread" => return Redirect::temporary("/forum/unread/").into_response(),
            "members" => {
                return Redirect::temporary(&format!("/forum/members/{part_q}")).into_response();
            }
            "search" => {
                let kw = q.keywords.unwrap_or_default();
                let qs = url::form_urlencoded::Serializer::new(String::new())
                    .append_pair("keywords", &kw)
                    .finish();
                return Redirect::temporary(&format!("/forum/search/?{qs}")).into_response();
            }
            _ => {}
        }
    }

    let accessible = permissions::accessible_category_ids(&snapshot, user.as_ref());
    let cache_key = format!(
        "ov:{}",
        accessible
            .iter()
            .map(i64::to_string)
            .collect::<Vec<_>>()
            .join(",")
    );
    let overview_data = match state
        .overview_cache
        .try_get_with(cache_key, async {
            forum_reads::load_overview(&state.db, &snapshot, &accessible).await
        })
        .await
    {
        Ok(data) => data,
        Err(_) => {
            return html_response(
                StatusCode::INTERNAL_SERVER_ERROR,
                "Failed to load forum overview.".to_owned(),
            );
        }
    };

    let latest = overview_data
        .categories
        .iter()
        .flat_map(|cat| &cat.forums)
        .filter_map(|f| Some((f.last_topic_id?, f.last_post_id?, f.last_post_date.as_str())));
    let read_topics = read_topics(&state, user.as_ref(), latest).await;
    let (login_url, logout_url) = base_urls(&state, &snapshot, &uri);
    render_template(
        "overview.html",
        context! {
            page_title => snapshot.options.forum_title,
            blog_name => snapshot.blog_name,
            site_url => snapshot.site_url,
            options => snapshot.options,
            nav_menu => snapshot.nav_menu,
            current_user => user,
            login_url => login_url,
            logout_url => logout_url,
            active_tab => "overview",
            breadcrumbs => vec![Breadcrumb { label: "Forum".into(), url: None }],
            overview => overview_data,
            read_topics => read_topics,
        },
    )
}

#[derive(Deserialize, Default)]
struct PageQuery {
    part: Option<i64>,
}

// Apply the viewer's history after looking up the shared page, without caching
// one reader's colors for everyone else or sending their whole history to HTML.
async fn read_topics<'a>(
    state: &AppState,
    user: Option<&CurrentUser>,
    latest: impl Iterator<Item = (i64, i64, &'a str)>,
) -> Vec<i64> {
    let Some(u) = user else { return Vec::new() };
    let Ok(reader) = state.readers.get(&state.db, u.id).await else {
        return Vec::new();
    };
    let history = reader.lock().await;
    latest
        .filter_map(|(tid, pid, date)| history.is_read(tid, pid, date).then_some(tid))
        .collect()
}

// Search and Activity may show older posts. Use the latest reply to color the thread.
async fn result_read_topics(
    state: &AppState,
    user: Option<&CurrentUser>,
    tids: Vec<i64>,
) -> Vec<i64> {
    if user.is_none() || tids.is_empty() {
        return Vec::new();
    }
    let latest = forum_reads::latest_replies(&state.db, tids)
        .await
        .unwrap_or_default();
    read_topics(
        state,
        user,
        latest.iter().map(|(t, p, d)| (*t, *p, d.as_str())),
    )
    .await
}

async fn forum_view(
    State(state): State<AppState>,
    headers: HeaderMap,
    uri: OriginalUri,
    Path(slug): Path<String>,
    Query(q): Query<PageQuery>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    if !permissions::can_enter_forum(&snapshot, user.as_ref()) {
        return login_redirect(&snapshot, &uri);
    }

    let forum = match forum_reads::find_forum_by_slug_or_id(&state.db, &slug).await {
        Ok(Some(f)) => f,
        Ok(None) => return html_response(StatusCode::NOT_FOUND, "Forum not found.".to_owned()),
        Err(_) => {
            return html_response(
                StatusCode::INTERNAL_SERVER_ERROR,
                "Failed to load forum.".to_owned(),
            );
        }
    };

    let page = q.part.unwrap_or(1).max(1);
    let viewer_scope = if user.as_ref().is_some_and(|u| u.is_moderator) {
        "mod".to_owned()
    } else if forum.status == "private" {
        format!("u{}", user.as_ref().map_or(0, |u| u.id))
    } else {
        "std".to_owned()
    };
    let cache_key = format!("fv:{}:{}:{}", forum.id, page, viewer_scope);
    if !permissions::can_access_forum(&snapshot, forum.parent_id, &forum.status, user.as_ref()) {
        return html_response(
            StatusCode::FORBIDDEN,
            "You do not have permission to view this forum.".to_owned(),
        );
    }
    let data = match state
        .forum_cache
        .try_get_with(cache_key, async {
            forum_reads::load_forum_view(&state.db, &snapshot, forum.clone(), page, user.as_ref())
                .await
        })
        .await
    {
        Ok(Some(d)) => d,
        Ok(None) => {
            return html_response(
                StatusCode::FORBIDDEN,
                "You do not have permission to view this forum.".to_owned(),
            );
        }
        Err(_) => {
            return html_response(
                StatusCode::INTERNAL_SERVER_ERROR,
                "Failed to load forum topics.".to_owned(),
            );
        }
    };

    let latest = data
        .sticky_topics
        .iter()
        .chain(&data.topics)
        .map(|t| (t.id, t.last_post_id, t.last_post_date.as_str()));
    let read_topics = read_topics(&state, user.as_ref(), latest).await;

    let can_create_topic = permissions::can_create_topic(
        &snapshot,
        data.forum.parent_id,
        &data.forum.status,
        user.as_ref(),
    );
    let mut breadcrumbs = vec![Breadcrumb {
        label: "Forum".into(),
        url: Some("/forum/".into()),
    }];
    if let Some(pf) = &data.parent_forum {
        breadcrumbs.push(Breadcrumb {
            label: pf.name.clone(),
            url: Some(format!("/forum/forum/{}/", pf.slug)),
        });
    }
    breadcrumbs.push(Breadcrumb {
        label: data.forum.name.clone(),
        url: None,
    });

    let pagination = Pagination::new(
        &format!("/forum/forum/{}/", data.forum.slug),
        data.page,
        data.total_pages,
    );
    let (login_url, logout_url) = base_urls(&state, &snapshot, &uri);
    render_template(
        "forum.html",
        context! {
            page_title => data.forum.name,
            blog_name => snapshot.blog_name,
            site_url => snapshot.site_url,
            options => snapshot.options,
            nav_menu => snapshot.nav_menu,
            current_user => user,
            login_url => login_url,
            logout_url => logout_url,
            active_tab => "overview",
            breadcrumbs => breadcrumbs,
            data => data,
            pagination => pagination,
            can_create_topic => can_create_topic,
            read_topics => read_topics,
        },
    )
}

async fn topic_view(
    State(state): State<AppState>,
    method: axum::http::Method,
    headers: HeaderMap,
    uri: OriginalUri,
    Path(slug): Path<String>,
    Query(q): Query<PageQuery>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    if !permissions::can_enter_forum(&snapshot, user.as_ref()) {
        return login_redirect(&snapshot, &uri);
    }

    let page = q.part.unwrap_or(1).max(1);
    let topic = match forum_reads::load_topic_view(&state.db, &snapshot, &slug, page, user.as_ref())
        .await
    {
        Ok(Some(t)) => t,
        Ok(None) => return html_response(StatusCode::NOT_FOUND, "Topic not found.".to_owned()),
        Err(_) => {
            return html_response(
                StatusCode::INTERNAL_SERVER_ERROR,
                "Failed to load topic.".to_owned(),
            );
        }
    };

    // Speculative navigation must not change the reader’s history or view counts.
    let prefetch = method != axum::http::Method::GET
        || ["sec-purpose", "purpose"].iter().any(|name| {
            headers
                .get(*name)
                .and_then(|v| v.to_str().ok())
                .is_some_and(|v| v.contains("prefetch"))
        });
    if !prefetch && snapshot.options.count_topic_views && state.count_views_async {
        let db = state.db.clone();
        let tid = topic.id;
        tokio::spawn(async move {
            let _ = forum_writes::increment_topic_views(&db, tid).await;
        });
    }
    // Complete the read before the browser can navigate back to the list.
    if !prefetch
        && let Some(u) = &user
        && let Ok(reader) = state.readers.get(&state.db, u.id).await
    {
        let _ = reader
            .lock()
            .await
            .mark_topic(&state.db, u.id, topic.id, topic.last_post_id)
            .await;
    }

    let breadcrumbs = vec![
        Breadcrumb {
            label: "Forum".into(),
            url: Some("/forum/".into()),
        },
        Breadcrumb {
            label: topic.forum_name.clone(),
            url: Some(format!("/forum/forum/{}/", topic.forum_slug)),
        },
        Breadcrumb {
            label: topic.name.clone(),
            url: None,
        },
    ];

    let csrf_post = state.auth.csrf_token(user.as_ref(), "post");
    let csrf_react = state.auth.csrf_token(user.as_ref(), "react");
    let csrf_poll = state.auth.csrf_token(user.as_ref(), "poll");
    let csrf_mod = state.auth.csrf_token(user.as_ref(), "mod");
    let csrf_report = state.auth.csrf_token(user.as_ref(), "report");
    let csrf_perms = state.auth.csrf_token(user.as_ref(), "perms");
    let has_apda_members_group = snapshot.apda_members_group().is_some();
    let pagination = Pagination::new(
        &format!("/forum/topic/{}/", topic.slug),
        topic.page,
        topic.total_pages,
    );
    let (login_url, logout_url) = base_urls(&state, &snapshot, &uri);

    render_template(
        "topic.html",
        context! {
            page_title => topic.name,
            blog_name => snapshot.blog_name,
            site_url => snapshot.site_url,
            options => snapshot.options,
            nav_menu => snapshot.nav_menu,
            current_user => user,
            login_url => login_url,
            logout_url => logout_url,
            active_tab => "overview",
            breadcrumbs => breadcrumbs,
            topic => topic,
            pagination => pagination,
            reaction_palette => reactions::REACTIONS,
            csrf_post => csrf_post,
            csrf_react => csrf_react,
            csrf_poll => csrf_poll,
            csrf_mod => csrf_mod,
            csrf_report => csrf_report,
            csrf_perms => csrf_perms,
            has_apda_members_group => has_apda_members_group,
        },
    )
}

async fn activity_view(
    State(state): State<AppState>,
    headers: HeaderMap,
    uri: OriginalUri,
    Query(q): Query<PageQuery>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    if !permissions::can_enter_forum(&snapshot, user.as_ref()) {
        return login_redirect(&snapshot, &uri);
    }
    let accessible = permissions::accessible_category_ids(&snapshot, user.as_ref());
    let page = q.part.unwrap_or(1).max(1);
    let data = match forum_reads::load_activity(&state.db, &snapshot, &accessible, page).await {
        Ok(d) => d,
        Err(_) => {
            return html_response(
                StatusCode::INTERNAL_SERVER_ERROR,
                "Failed to load activity.".to_owned(),
            );
        }
    };
    let pagination = Pagination::new("/forum/activity/", data.page, data.total_pages);
    let read_topics = result_read_topics(
        &state,
        user.as_ref(),
        data.items.iter().map(|item| item.topic_id).collect(),
    )
    .await;
    let (login_url, logout_url) = base_urls(&state, &snapshot, &uri);
    render_template(
        "activity.html",
        context! {
            page_title => "Recent Activity",
            blog_name => snapshot.blog_name,
            site_url => snapshot.site_url,
            options => snapshot.options,
            nav_menu => snapshot.nav_menu,
            current_user => user,
            login_url => login_url,
            logout_url => logout_url,
            active_tab => "activity",
            breadcrumbs => vec![
                Breadcrumb { label: "Forum".into(), url: Some("/forum/".into()) },
                Breadcrumb { label: "Activity".into(), url: None },
            ],
            read_topics => read_topics,
            data => data,
            pagination => pagination,
        },
    )
}

#[derive(Deserialize, Default)]
struct SearchQuery {
    keywords: Option<String>,
    search_exclude: Option<String>,
    search_scope: Option<String>,
    search_category: Option<String>,
    search_forum: Option<String>,
    search_author: Option<String>,
    search_from: Option<String>,
    search_to: Option<String>,
    search_in: Option<String>,
    search_sort: Option<String>,
    part: Option<i64>,
}

async fn search_view(
    State(state): State<AppState>,
    headers: HeaderMap,
    uri: OriginalUri,
    Query(q): Query<SearchQuery>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    if !permissions::can_enter_forum(&snapshot, user.as_ref()) {
        return login_redirect(&snapshot, &uri);
    }
    let scope = if let Some(s) = q.search_scope.filter(|s| !s.is_empty()) {
        s
    } else if let Some(f) = q.search_forum.filter(|s| !s.is_empty()) {
        format!("forum:{f}")
    } else if let Some(c) = q.search_category.filter(|s| !s.is_empty()) {
        format!("category:{c}")
    } else {
        String::new()
    };

    let search_in = match q.search_in.as_deref() {
        Some("posts") => "posts".to_owned(),
        _ => String::new(),
    };
    let filters = SearchFilters {
        keywords: q.keywords.unwrap_or_default().chars().take(200).collect(),
        search_exclude: q
            .search_exclude
            .unwrap_or_default()
            .chars()
            .take(200)
            .collect(),
        search_scope: scope,
        search_author: q
            .search_author
            .unwrap_or_default()
            .chars()
            .take(250)
            .collect(),
        search_from: q.search_from.unwrap_or_default(),
        search_to: q.search_to.unwrap_or_default(),
        search_in,
        search_sort: q.search_sort.unwrap_or_default(),
    };
    let (query_base, posts_toggle_url, threads_toggle_url) = {
        let build_qs = |override_in: Option<&str>| {
            let mut qb = url::form_urlencoded::Serializer::new(String::new());
            let in_val = override_in.unwrap_or(&filters.search_in);
            for (k, v) in [
                ("keywords", filters.keywords.as_str()),
                ("search_exclude", filters.search_exclude.as_str()),
                ("search_scope", filters.search_scope.as_str()),
                ("search_author", filters.search_author.as_str()),
                ("search_from", filters.search_from.as_str()),
                ("search_to", filters.search_to.as_str()),
                ("search_in", in_val),
                ("search_sort", filters.search_sort.as_str()),
            ] {
                if !v.is_empty() {
                    qb.append_pair(k, v);
                }
            }
            qb.finish()
        };
        let qb = build_qs(None);
        let posts_qs = build_qs(Some("posts"));
        let threads_qs = build_qs(Some(""));
        let posts_url = if posts_qs.is_empty() {
            "/forum/search/?search_in=posts".to_owned()
        } else {
            format!("/forum/search/?{posts_qs}")
        };
        let threads_url = if threads_qs.is_empty() {
            "/forum/search/".to_owned()
        } else {
            format!("/forum/search/?{threads_qs}")
        };
        (qb, posts_url, threads_url)
    };

    let accessible = permissions::accessible_category_ids(&snapshot, user.as_ref());
    let page = q.part.unwrap_or(1).max(1);
    let data = match forum_reads::run_search(&state.db, &snapshot, &accessible, filters, page).await
    {
        Ok(d) => d,
        Err(_) => {
            return html_response(
                StatusCode::INTERNAL_SERVER_ERROR,
                "Search failed.".to_owned(),
            );
        }
    };

    let search_base = if query_base.is_empty() {
        "/forum/search/".to_owned()
    } else {
        format!("/forum/search/?{query_base}")
    };
    let pagination = Pagination::new(&search_base, data.page, data.total_pages);
    let read_topics = result_read_topics(
        &state,
        user.as_ref(),
        data.results.iter().map(|item| item.topic_id).collect(),
    )
    .await;
    let (login_url, logout_url) = base_urls(&state, &snapshot, &uri);
    render_template(
        "search.html",
        context! {
            page_title => "Search Forum",
            blog_name => snapshot.blog_name,
            site_url => snapshot.site_url,
            options => snapshot.options,
            nav_menu => snapshot.nav_menu,
            current_user => user,
            login_url => login_url,
            logout_url => logout_url,
            active_tab => "search",
            breadcrumbs => vec![
                Breadcrumb { label: "Forum".into(), url: Some("/forum/".into()) },
                Breadcrumb { label: "Search".into(), url: None },
            ],
            read_topics => read_topics,
            data => data,
            pagination => pagination,
            query_base => query_base,
            posts_toggle_url => posts_toggle_url,
            threads_toggle_url => threads_toggle_url,
        },
    )
}

async fn unread_view(
    State(state): State<AppState>,
    headers: HeaderMap,
    uri: OriginalUri,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    if !permissions::can_enter_forum(&snapshot, user.as_ref()) {
        return login_redirect(&snapshot, &uri);
    }
    let accessible = permissions::accessible_category_ids(&snapshot, user.as_ref());
    let topics =
        match forum_reads::load_unread(&state.db, &snapshot, &accessible, user.as_ref()).await {
            Ok(t) => t,
            Err(_) => {
                return html_response(
                    StatusCode::INTERNAL_SERVER_ERROR,
                    "Failed to load unread topics.".to_owned(),
                );
            }
        };
    let csrf_read = state.auth.csrf_token(user.as_ref(), "markread");
    let (login_url, logout_url) = base_urls(&state, &snapshot, &uri);
    render_template(
        "unread.html",
        context! {
            page_title => "Unread Topics",
            blog_name => snapshot.blog_name,
            site_url => snapshot.site_url,
            options => snapshot.options,
            nav_menu => snapshot.nav_menu,
            current_user => user,
            login_url => login_url,
            logout_url => logout_url,
            active_tab => "unread",
            breadcrumbs => vec![
                Breadcrumb { label: "Forum".into(), url: Some("/forum/".into()) },
                Breadcrumb { label: "Unread".into(), url: None },
            ],
            topics => topics,
            csrf_read => csrf_read,
        },
    )
}

async fn mark_all_read_get() -> Response {
    Redirect::to("/forum/unread/").into_response()
}

#[derive(Deserialize)]
struct CsrfOnlyForm {
    csrf_token: String,
}

async fn mark_all_read_post(
    State(state): State<AppState>,
    headers: HeaderMap,
    Form(form): Form<CsrfOnlyForm>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    let Some(u) = user else {
        return StatusCode::FORBIDDEN.into_response();
    };
    if !permissions::can_enter_forum(&snapshot, Some(&u))
        || !state
            .auth
            .verify_csrf(Some(&u), "markread", &form.csrf_token)
    {
        return StatusCode::FORBIDDEN.into_response();
    }
    if let Ok(reader) = state.readers.get(&state.db, u.id).await
        && reader.lock().await.mark_all(&state.db, u.id).await.is_ok()
    {
        return Redirect::to("/forum/unread/").into_response();
    }
    html_response(
        StatusCode::INTERNAL_SERVER_ERROR,
        "Could not mark topics read.".to_owned(),
    )
}

#[derive(Deserialize, Default)]
struct MembersQuery {
    filter: Option<String>,
    search: Option<String>,
    part: Option<i64>,
}

async fn members_view(
    State(state): State<AppState>,
    headers: HeaderMap,
    uri: OriginalUri,
    Query(q): Query<MembersQuery>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    if !permissions::can_enter_forum(&snapshot, user.as_ref()) {
        return login_redirect(&snapshot, &uri);
    }
    if !permissions::can_view_members(&snapshot, user.as_ref()) {
        return html_response(
            StatusCode::FORBIDDEN,
            "You must be logged in to view the members list.".to_owned(),
        );
    }
    let filter = q.filter.unwrap_or_default();
    let search = q.search.unwrap_or_default();
    let page = q.part.unwrap_or(1).max(1);
    let data = if search.trim().is_empty() {
        let mkey = format!("m:{filter}:{page}");
        match state
            .members_cache
            .try_get_with(mkey, async {
                forum_reads::load_members(&state.db, &snapshot, &filter, "", page).await
            })
            .await
        {
            Ok(d) => d,
            Err(_) => {
                return html_response(
                    StatusCode::INTERNAL_SERVER_ERROR,
                    "Failed to load members.".to_owned(),
                );
            }
        }
    } else {
        match forum_reads::load_members(&state.db, &snapshot, &filter, &search, page).await {
            Ok(d) => d,
            Err(_) => {
                return html_response(
                    StatusCode::INTERNAL_SERVER_ERROR,
                    "Failed to load members.".to_owned(),
                );
            }
        }
    };
    let members_qs = url::form_urlencoded::Serializer::new(String::new())
        .append_pair("filter", &data.filter)
        .append_pair("search", &data.search)
        .finish();
    let pagination = Pagination::new(
        &format!("/forum/members/?{members_qs}"),
        data.page,
        data.total_pages,
    );
    let (login_url, logout_url) = base_urls(&state, &snapshot, &uri);
    render_template(
        "members.html",
        context! {
            page_title => "Members",
            blog_name => snapshot.blog_name,
            site_url => snapshot.site_url,
            options => snapshot.options,
            nav_menu => snapshot.nav_menu,
            current_user => user,
            login_url => login_url,
            logout_url => logout_url,
            active_tab => "members",
            breadcrumbs => vec![
                Breadcrumb { label: "Forum".into(), url: Some("/forum/".into()) },
                Breadcrumb { label: "Members".into(), url: None },
            ],
            data => data,
            pagination => pagination,
        },
    )
}

async fn profile_view(
    State(state): State<AppState>,
    headers: HeaderMap,
    uri: OriginalUri,
    Path(slug): Path<String>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    if !permissions::can_enter_forum(&snapshot, user.as_ref()) {
        return login_redirect(&snapshot, &uri);
    }
    if !permissions::can_view_profile(&snapshot, user.as_ref()) {
        return html_response(
            StatusCode::FORBIDDEN,
            "Profiles are hidden from guests.".to_owned(),
        );
    }

    let mut profile =
        match forum_reads::load_profile(&state.db, &snapshot, &slug, user.as_ref(), Vec::new())
            .await
        {
            Ok(Some(p)) => p,
            Ok(None) => return html_response(StatusCode::NOT_FOUND, "User not found.".to_owned()),
            Err(_) => {
                return html_response(
                    StatusCode::INTERNAL_SERVER_ERROR,
                    "Failed to load profile.".to_owned(),
                );
            }
        };
    profile.results_links = state.results_profiles.lookup(profile.id).await;

    let csrf_ban = state.auth.csrf_token(user.as_ref(), "ban");
    let csrf_perms = state.auth.csrf_token(user.as_ref(), "perms");
    let (login_url, logout_url) = base_urls(&state, &snapshot, &uri);
    render_template(
        "profile.html",
        context! {
            page_title => format!("Profile: {}", profile.name),
            blog_name => snapshot.blog_name,
            site_url => snapshot.site_url,
            options => snapshot.options,
            nav_menu => snapshot.nav_menu,
            current_user => user,
            login_url => login_url,
            logout_url => logout_url,
            active_tab => "profile",
            breadcrumbs => vec![
                Breadcrumb { label: "Forum".into(), url: Some("/forum/".into()) },
                Breadcrumb { label: format!("Profile: {}", profile.name), url: None },
            ],
            profile => profile,
            csrf_ban => csrf_ban,
            csrf_perms => csrf_perms,
        },
    )
}

async fn history_view(
    State(state): State<AppState>,
    headers: HeaderMap,
    uri: OriginalUri,
    Path(slug): Path<String>,
    Query(q): Query<PageQuery>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    if !permissions::can_enter_forum(&snapshot, user.as_ref()) {
        return login_redirect(&snapshot, &uri);
    }
    if !permissions::can_view_profile(&snapshot, user.as_ref()) {
        return html_response(
            StatusCode::FORBIDDEN,
            "Profiles are hidden from guests.".to_owned(),
        );
    }
    let profile =
        match forum_reads::load_profile(&state.db, &snapshot, &slug, user.as_ref(), Vec::new())
            .await
        {
            Ok(Some(p)) => p,
            Ok(None) => return html_response(StatusCode::NOT_FOUND, "User not found.".to_owned()),
            Err(_) => {
                return html_response(
                    StatusCode::INTERNAL_SERVER_ERROR,
                    "Failed to load profile.".to_owned(),
                );
            }
        };
    let accessible = permissions::accessible_category_ids(&snapshot, user.as_ref());
    let page = q.part.unwrap_or(1).max(1);
    let data = match forum_reads::load_history(
        &state.db,
        &snapshot,
        &accessible,
        profile,
        user.as_ref(),
        page,
    )
    .await
    {
        Ok(d) => d,
        Err(_) => {
            return html_response(
                StatusCode::INTERNAL_SERVER_ERROR,
                "Failed to load post history.".to_owned(),
            );
        }
    };
    let pagination = Pagination::new(
        &format!("/forum/history/{}/", data.profile.slug),
        data.page,
        data.total_pages,
    );
    let (login_url, logout_url) = base_urls(&state, &snapshot, &uri);
    render_template(
        "history.html",
        context! {
            page_title => format!("Post History: {}", data.profile.name),
            blog_name => snapshot.blog_name,
            site_url => snapshot.site_url,
            options => snapshot.options,
            nav_menu => snapshot.nav_menu,
            current_user => user,
            login_url => login_url,
            logout_url => logout_url,
            active_tab => "profile",
            breadcrumbs => vec![
                Breadcrumb { label: "Forum".into(), url: Some("/forum/".into()) },
                Breadcrumb { label: data.profile.name.clone(), url: Some(format!("/forum/profile/{}/", data.profile.slug)) },
                Breadcrumb { label: "Post History".into(), url: None },
            ],
            data => data,
            pagination => pagination,
        },
    )
}

async fn reports_view(
    State(state): State<AppState>,
    headers: HeaderMap,
    uri: OriginalUri,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    if !user.as_ref().is_some_and(|u| u.is_moderator) {
        return html_response(
            StatusCode::FORBIDDEN,
            "Moderator access required.".to_owned(),
        );
    }
    let reports = forum_reads::load_reports(&state.db)
        .await
        .unwrap_or_default();
    let csrf_mod = state.auth.csrf_token(user.as_ref(), "mod");
    let (login_url, logout_url) = base_urls(&state, &snapshot, &uri);
    render_template(
        "mod_queue.html",
        context! {
            page_title => "Reported Posts",
            blog_name => snapshot.blog_name,
            site_url => snapshot.site_url,
            options => snapshot.options,
            nav_menu => snapshot.nav_menu,
            current_user => user,
            login_url => login_url,
            logout_url => logout_url,
            active_tab => "reports",
            breadcrumbs => vec![
                Breadcrumb { label: "Forum".into(), url: Some("/forum/".into()) },
                Breadcrumb { label: "Reports".into(), url: None },
            ],
            heading => "Reported Posts",
            queue_type => "reports",
            reports => reports,
            csrf_mod => csrf_mod,
        },
    )
}

async fn unapproved_view(
    State(state): State<AppState>,
    headers: HeaderMap,
    uri: OriginalUri,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    if !user.as_ref().is_some_and(|u| u.is_moderator) {
        return html_response(
            StatusCode::FORBIDDEN,
            "Moderator access required.".to_owned(),
        );
    }
    let topics = forum_reads::load_unapproved_topics(&state.db)
        .await
        .unwrap_or_default();
    let csrf_mod = state.auth.csrf_token(user.as_ref(), "mod");
    let (login_url, logout_url) = base_urls(&state, &snapshot, &uri);
    render_template(
        "mod_queue.html",
        context! {
            page_title => "Unapproved Topics",
            blog_name => snapshot.blog_name,
            site_url => snapshot.site_url,
            options => snapshot.options,
            nav_menu => snapshot.nav_menu,
            current_user => user,
            login_url => login_url,
            logout_url => logout_url,
            active_tab => "unapproved",
            breadcrumbs => vec![
                Breadcrumb { label: "Forum".into(), url: Some("/forum/".into()) },
                Breadcrumb { label: "Unapproved".into(), url: None },
            ],
            heading => "Unapproved Topics",
            queue_type => "unapproved",
            topics => topics,
            csrf_mod => csrf_mod,
        },
    )
}

async fn add_topic_form(
    State(state): State<AppState>,
    headers: HeaderMap,
    uri: OriginalUri,
    Path(forum_id): Path<i64>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    if !permissions::can_enter_forum(&snapshot, user.as_ref()) {
        return login_redirect(&snapshot, &uri);
    }
    let Some(forum) = forum_reads::find_forum_by_slug_or_id(&state.db, &forum_id.to_string())
        .await
        .ok()
        .flatten()
    else {
        return html_response(StatusCode::NOT_FOUND, "Forum not found.".to_owned());
    };
    if !permissions::can_create_topic(&snapshot, forum.parent_id, &forum.status, user.as_ref()) {
        return html_response(
            StatusCode::FORBIDDEN,
            "You cannot create topics in this forum.".to_owned(),
        );
    }
    let csrf = state.auth.csrf_token(user.as_ref(), "post");
    let (login_url, logout_url) = base_urls(&state, &snapshot, &uri);
    render_template(
        "editor.html",
        context! {
            page_title => format!("New Topic in {}", forum.name),
            blog_name => snapshot.blog_name,
            site_url => snapshot.site_url,
            options => snapshot.options,
            nav_menu => snapshot.nav_menu,
            current_user => user,
            login_url => login_url,
            logout_url => logout_url,
            active_tab => "overview",
            breadcrumbs => vec![
                Breadcrumb { label: "Forum".into(), url: Some("/forum/".into()) },
                Breadcrumb { label: forum.name.clone(), url: Some(format!("/forum/forum/{}/", forum.slug)) },
                Breadcrumb { label: "New Topic".into(), url: None },
            ],
            mode => "topic",
            heading => format!("New Topic in {}", forum.name),
            form_action => format!("/forum/addtopic/{}/", forum.id),
            csrf_token => csrf,
            show_title => true,
            initial_title => "",
            initial_body => "",
            can_upload => permissions::can_upload(&snapshot, user.as_ref()),
            can_poll => permissions::can_create_poll(&snapshot, user.as_ref()),
            submit_label => "Create Topic",
            cancel_url => format!("/forum/forum/{}/", forum.slug),
            error => Option::<String>::None,
        },
    )
}

async fn parse_post_multipart(
    mut multipart: Multipart,
    snapshot: &SiteSnapshot,
    allow_uploads: bool,
) -> Result<(HashMap<String, String>, Vec<UploadedFile>), String> {
    let mut fields = HashMap::new();
    let mut files = Vec::new();
    while let Some(field) = multipart
        .next_field()
        .await
        .map_err(|e| format!("Invalid upload payload: {e}"))?
    {
        let name = field.name().unwrap_or_default().to_owned();
        if let Some(raw_filename) = field.file_name().map(str::to_owned) {
            if !allow_uploads || raw_filename.trim().is_empty() {
                continue;
            }
            if files.len() >= snapshot.options.uploads_maximum_number {
                continue;
            }
            let Some(clean) = content::sanitize_upload_filename(
                &raw_filename,
                &snapshot.options.allowed_filetypes,
            ) else {
                return Err(format!("File type not allowed: {raw_filename}"));
            };
            let data = field
                .bytes()
                .await
                .map_err(|e| format!("Failed reading upload: {e}"))?;
            if data.is_empty() {
                continue;
            }
            if data.len() > snapshot.options.uploads_maximum_size_bytes {
                return Err(format!("File too large: {clean}"));
            }
            files.push(UploadedFile {
                filename: clean,
                bytes: data.to_vec(),
            });
        } else {
            let val = field.text().await.unwrap_or_default();
            fields.insert(name, val);
        }
    }
    Ok((fields, files))
}

async fn add_topic_submit(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(forum_id): Path<i64>,
    multipart: Multipart,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    let Some(u) = user else {
        return StatusCode::FORBIDDEN.into_response();
    };
    let Some(forum) = forum_reads::find_forum_by_slug_or_id(&state.db, &forum_id.to_string())
        .await
        .ok()
        .flatten()
    else {
        return StatusCode::NOT_FOUND.into_response();
    };
    if !permissions::can_create_topic(&snapshot, forum.parent_id, &forum.status, Some(&u)) {
        return StatusCode::FORBIDDEN.into_response();
    }

    let allow_uploads = permissions::can_upload(&snapshot, Some(&u));
    let (fields, uploads) = match parse_post_multipart(multipart, &snapshot, allow_uploads).await {
        Ok(v) => v,
        Err(msg) => return html_response(StatusCode::BAD_REQUEST, msg),
    };
    let csrf = fields.get("csrf_token").map(String::as_str).unwrap_or("");
    if !state.auth.verify_csrf(Some(&u), "post", csrf) {
        return StatusCode::FORBIDDEN.into_response();
    }

    let subject = fields.get("subject").map(String::as_str).unwrap_or("");
    let message = fields.get("message").map(String::as_str).unwrap_or("");
    let can_poll = permissions::can_create_poll(&snapshot, Some(&u));
    let poll_title = if can_poll {
        fields.get("poll_title").map(String::as_str)
    } else {
        None
    };
    let poll_options: Vec<String> = fields
        .get("poll_options")
        .map(|raw| raw.lines().map(|l| l.trim().to_owned()).collect())
        .unwrap_or_default();
    let poll_multiple = fields.get("poll_multiple").is_some_and(|v| v == "1");

    match forum_writes::create_topic(
        &state.db,
        &snapshot,
        state.wp_root.as_deref(),
        forum.id,
        &forum.status,
        u.id,
        u.is_moderator,
        subject,
        message,
        poll_title,
        &poll_options,
        poll_multiple,
        &uploads,
    )
    .await
    {
        Ok(created) => {
            state.invalidate_read_caches().await;
            state.notifier.spawn(NotifyEvent::Topic, created.topic_id);
            Redirect::to(&format!("/forum/topic/{}/", created.topic_slug)).into_response()
        }
        Err(WriteError::RateLimited(secs)) => html_response(
            StatusCode::TOO_MANY_REQUESTS,
            format!("Please wait {secs} seconds before posting again."),
        ),
        Err(WriteError::InvalidInput(msg)) => html_response(StatusCode::BAD_REQUEST, msg),
        Err(_) => html_response(
            StatusCode::INTERNAL_SERVER_ERROR,
            "Failed to create topic.".to_owned(),
        ),
    }
}

async fn add_post_submit(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(topic_id): Path<i64>,
    multipart: Multipart,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    let Some(u) = user else {
        return StatusCode::FORBIDDEN.into_response();
    };
    let Some(topic) =
        forum_reads::load_topic_view(&state.db, &snapshot, &topic_id.to_string(), 1, Some(&u))
            .await
            .ok()
            .flatten()
    else {
        return StatusCode::NOT_FOUND.into_response();
    };
    if !topic.can_reply {
        return StatusCode::FORBIDDEN.into_response();
    }

    let (fields, uploads) = match parse_post_multipart(multipart, &snapshot, topic.can_upload).await
    {
        Ok(v) => v,
        Err(msg) => return html_response(StatusCode::BAD_REQUEST, msg),
    };
    let csrf = fields.get("csrf_token").map(String::as_str).unwrap_or("");
    if !state.auth.verify_csrf(Some(&u), "post", csrf) {
        return StatusCode::FORBIDDEN.into_response();
    }
    let message = fields.get("message").map(String::as_str).unwrap_or("");

    match forum_writes::create_post(
        &state.db,
        &snapshot,
        state.wp_root.as_deref(),
        topic.id,
        topic.forum_id,
        u.id,
        u.is_moderator,
        message,
        &uploads,
    )
    .await
    {
        Ok(post_id) => {
            state.invalidate_read_caches().await;
            state.notifier.spawn(NotifyEvent::Post, post_id);
            let new_pages = ((topic.total_posts + 1 + snapshot.options.posts_per_page - 1)
                / snapshot.options.posts_per_page.max(1))
            .max(1);
            let target = if new_pages > 1 {
                format!(
                    "/forum/topic/{}/?part={new_pages}#postid-{post_id}",
                    topic.slug
                )
            } else {
                format!("/forum/topic/{}/#postid-{post_id}", topic.slug)
            };
            Redirect::to(&target).into_response()
        }
        Err(WriteError::RateLimited(secs)) => html_response(
            StatusCode::TOO_MANY_REQUESTS,
            format!("Please wait {secs} seconds before posting again."),
        ),
        Err(WriteError::InvalidInput(msg)) => html_response(StatusCode::BAD_REQUEST, msg),
        Err(_) => html_response(
            StatusCode::INTERNAL_SERVER_ERROR,
            "Failed to create reply.".to_owned(),
        ),
    }
}

async fn load_post_meta(
    state: &AppState,
    post_id: i64,
) -> Option<(i64, i64, String, String, String, String, i64, i64)> {
    let p_tbl = state.db.table("forum_posts");
    let t_tbl = state.db.table("forum_topics");
    let date_expr = state.db.date_text("p.date");
    let row = crate::db::raw_query(format!(
        "SELECT p.parent_id AS topic_id, p.author_id, p.text, {date_expr} AS post_date, \
                t.name AS topic_name, t.slug AS topic_slug, t.parent_id AS forum_id, \
                (SELECT MIN(p2.id) FROM {p_tbl} p2 WHERE p2.parent_id = p.parent_id) AS first_id \
         FROM {p_tbl} p INNER JOIN {t_tbl} t ON t.id = p.parent_id WHERE p.id = ? LIMIT 1"
    ))
    .bind(post_id)
    .fetch_optional(&state.db.pool)
    .await
    .ok()??;
    Some((
        row.try_get("topic_id").ok()?,
        row.try_get("author_id").unwrap_or(0),
        crate::content::strip_slashes(
            &row.try_get::<Option<String>, _>("text")
                .ok()
                .flatten()
                .unwrap_or_default(),
        ),
        row.try_get("post_date").unwrap_or_default(),
        crate::content::strip_slashes(&row.try_get::<String, _>("topic_name").unwrap_or_default()),
        row.try_get("topic_slug").unwrap_or_default(),
        row.try_get("forum_id").unwrap_or(0),
        row.try_get("first_id").unwrap_or(0),
    ))
}

async fn edit_post_form(
    State(state): State<AppState>,
    headers: HeaderMap,
    uri: OriginalUri,
    Path(post_id): Path<i64>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    let Some((_, author_id, body, pdate, topic_name, topic_slug, _, first_id)) =
        load_post_meta(&state, post_id).await
    else {
        return html_response(StatusCode::NOT_FOUND, "Post not found.".to_owned());
    };
    if !permissions::can_edit_post(&snapshot, author_id, &pdate, user.as_ref()) {
        return html_response(
            StatusCode::FORBIDDEN,
            "You cannot edit this post.".to_owned(),
        );
    }
    let csrf = state.auth.csrf_token(user.as_ref(), "post");
    let (login_url, logout_url) = base_urls(&state, &snapshot, &uri);
    render_template(
        "editor.html",
        context! {
            page_title => "Edit Post",
            blog_name => snapshot.blog_name,
            site_url => snapshot.site_url,
            options => snapshot.options,
            nav_menu => snapshot.nav_menu,
            current_user => user,
            login_url => login_url,
            logout_url => logout_url,
            active_tab => "overview",
            breadcrumbs => vec![
                Breadcrumb { label: "Forum".into(), url: Some("/forum/".into()) },
                Breadcrumb { label: topic_name.clone(), url: Some(format!("/forum/topic/{topic_slug}/")) },
                Breadcrumb { label: "Edit Post".into(), url: None },
            ],
            mode => "edit",
            heading => "Edit Post",
            form_action => format!("/forum/editpost/{post_id}/"),
            csrf_token => csrf,
            show_title => post_id == first_id,
            initial_title => topic_name,
            initial_body => body,
            can_upload => false,
            can_poll => false,
            submit_label => "Save Changes",
            cancel_url => format!("/forum/topic/{topic_slug}/#postid-{post_id}"),
            error => Option::<String>::None,
        },
    )
}

async fn edit_post_submit(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(post_id): Path<i64>,
    multipart: Multipart,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    let Some(u) = user else {
        return StatusCode::FORBIDDEN.into_response();
    };
    let Some((topic_id, author_id, _, pdate, _, topic_slug, _, first_id)) =
        load_post_meta(&state, post_id).await
    else {
        return StatusCode::NOT_FOUND.into_response();
    };
    if !permissions::can_edit_post(&snapshot, author_id, &pdate, Some(&u)) {
        return StatusCode::FORBIDDEN.into_response();
    }
    let (fields, _) = match parse_post_multipart(multipart, &snapshot, false).await {
        Ok(v) => v,
        Err(msg) => return html_response(StatusCode::BAD_REQUEST, msg),
    };
    let csrf = fields.get("csrf_token").map(String::as_str).unwrap_or("");
    if !state.auth.verify_csrf(Some(&u), "post", csrf) {
        return StatusCode::FORBIDDEN.into_response();
    }
    let body = fields.get("message").map(String::as_str).unwrap_or("");
    let title = fields.get("subject").map(String::as_str);
    match forum_writes::edit_post(
        &state.db,
        post_id,
        topic_id,
        post_id == first_id,
        u.id,
        title,
        body,
    )
    .await
    {
        Ok(()) => {
            state.invalidate_read_caches().await;
            Redirect::to(&format!("/forum/topic/{topic_slug}/#postid-{post_id}")).into_response()
        }
        Err(WriteError::InvalidInput(msg)) => html_response(StatusCode::BAD_REQUEST, msg),
        Err(_) => StatusCode::INTERNAL_SERVER_ERROR.into_response(),
    }
}

async fn delete_post_submit(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(post_id): Path<i64>,
    Form(form): Form<CsrfOnlyForm>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    let Some(u) = user else {
        return StatusCode::FORBIDDEN.into_response();
    };
    if !state.auth.verify_csrf(Some(&u), "mod", &form.csrf_token) {
        return StatusCode::FORBIDDEN.into_response();
    }
    let Some((_, author_id, _, pdate, _, topic_slug, _, first_id)) =
        load_post_meta(&state, post_id).await
    else {
        return StatusCode::NOT_FOUND.into_response();
    };
    if post_id == first_id || !permissions::can_delete_post(&snapshot, author_id, &pdate, Some(&u))
    {
        return StatusCode::FORBIDDEN.into_response();
    }
    let _ = forum_writes::delete_post(&state.db, post_id).await;
    state.invalidate_read_caches().await;
    Redirect::to(&format!("/forum/topic/{topic_slug}/")).into_response()
}

async fn delete_topic_submit(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(topic_id): Path<i64>,
    Form(form): Form<CsrfOnlyForm>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    let Some(u) = user else {
        return StatusCode::FORBIDDEN.into_response();
    };
    if !state.auth.verify_csrf(Some(&u), "mod", &form.csrf_token) {
        return StatusCode::FORBIDDEN.into_response();
    }
    let Some(topic) =
        forum_reads::load_topic_view(&state.db, &snapshot, &topic_id.to_string(), 1, Some(&u))
            .await
            .ok()
            .flatten()
    else {
        return StatusCode::NOT_FOUND.into_response();
    };
    if !topic.can_delete_topic {
        return StatusCode::FORBIDDEN.into_response();
    }
    let _ = forum_writes::delete_topic(&state.db, topic_id).await;
    state.invalidate_read_caches().await;
    Redirect::to(&format!("/forum/forum/{}/", topic.forum_slug)).into_response()
}

async fn toggle_sticky_submit(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(topic_id): Path<i64>,
    Form(form): Form<CsrfOnlyForm>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    let Some(u) = user.filter(|u| u.is_moderator) else {
        return StatusCode::FORBIDDEN.into_response();
    };
    if !state.auth.verify_csrf(Some(&u), "mod", &form.csrf_token) {
        return StatusCode::FORBIDDEN.into_response();
    }
    let Some(topic) =
        forum_reads::load_topic_view(&state.db, &snapshot, &topic_id.to_string(), 1, Some(&u))
            .await
            .ok()
            .flatten()
    else {
        return StatusCode::NOT_FOUND.into_response();
    };
    let next = if topic.sticky > 0 { 0 } else { 1 };
    let _ = forum_writes::set_topic_flag(&state.db, topic_id, "sticky", next).await;
    state.invalidate_read_caches().await;
    Redirect::to(&format!("/forum/topic/{}/", topic.slug)).into_response()
}

async fn toggle_close_submit(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(topic_id): Path<i64>,
    Form(form): Form<CsrfOnlyForm>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    let Some(u) = user.filter(|u| u.is_moderator) else {
        return StatusCode::FORBIDDEN.into_response();
    };
    if !state.auth.verify_csrf(Some(&u), "mod", &form.csrf_token) {
        return StatusCode::FORBIDDEN.into_response();
    }
    let Some(topic) =
        forum_reads::load_topic_view(&state.db, &snapshot, &topic_id.to_string(), 1, Some(&u))
            .await
            .ok()
            .flatten()
    else {
        return StatusCode::NOT_FOUND.into_response();
    };
    let next = i64::from(!topic.closed);
    let _ = forum_writes::set_topic_flag(&state.db, topic_id, "closed", next).await;
    state.invalidate_read_caches().await;
    Redirect::to(&format!("/forum/topic/{}/", topic.slug)).into_response()
}

async fn approve_topic_submit(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(topic_id): Path<i64>,
    Form(form): Form<CsrfOnlyForm>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    let Some(u) = user.filter(|u| u.is_moderator) else {
        return StatusCode::FORBIDDEN.into_response();
    };
    if !state.auth.verify_csrf(Some(&u), "mod", &form.csrf_token) {
        return StatusCode::FORBIDDEN.into_response();
    }
    if forum_writes::set_topic_flag(&state.db, topic_id, "approved", 1)
        .await
        .is_ok()
    {
        state.notifier.spawn(NotifyEvent::Approve, topic_id);
    }
    state.invalidate_read_caches().await;
    if let Some(topic) =
        forum_reads::load_topic_view(&state.db, &snapshot, &topic_id.to_string(), 1, Some(&u))
            .await
            .ok()
            .flatten()
    {
        return Redirect::to(&format!("/forum/topic/{}/", topic.slug)).into_response();
    }
    Redirect::to("/forum/unapproved/").into_response()
}

async fn move_topic_form(
    State(state): State<AppState>,
    headers: HeaderMap,
    uri: OriginalUri,
    Path(topic_id): Path<i64>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    let Some(u) = user.filter(|u| u.is_moderator) else {
        return StatusCode::FORBIDDEN.into_response();
    };
    let Some(topic) =
        forum_reads::load_topic_view(&state.db, &snapshot, &topic_id.to_string(), 1, Some(&u))
            .await
            .ok()
            .flatten()
    else {
        return StatusCode::NOT_FOUND.into_response();
    };
    let f_tbl = state.db.table("forum_forums");
    let rows = crate::db::raw_query(format!(
        "SELECT id, name FROM {f_tbl} ORDER BY parent_id, sort, id"
    ))
    .fetch_all(&state.db.pool)
    .await
    .unwrap_or_default();
    let target_forums: Vec<forum_reads::SearchableForum> = rows
        .into_iter()
        .map(|r| forum_reads::SearchableForum {
            id: r.try_get("id").unwrap_or(0),
            label: crate::content::strip_slashes(
                &r.try_get::<String, _>("name").unwrap_or_default(),
            ),
        })
        .collect();
    let csrf = state.auth.csrf_token(Some(&u), "mod");
    let (login_url, logout_url) = base_urls(&state, &snapshot, &uri);
    render_template(
        "editor.html",
        context! {
            page_title => format!("Move Topic: {}", topic.name),
            blog_name => snapshot.blog_name,
            site_url => snapshot.site_url,
            options => snapshot.options,
            nav_menu => snapshot.nav_menu,
            current_user => Some(u),
            login_url => login_url,
            logout_url => logout_url,
            active_tab => "overview",
            breadcrumbs => vec![
                Breadcrumb { label: "Forum".into(), url: Some("/forum/".into()) },
                Breadcrumb { label: topic.name.clone(), url: Some(format!("/forum/topic/{}/", topic.slug)) },
                Breadcrumb { label: "Move".into(), url: None },
            ],
            mode => "move",
            heading => format!("Move Topic: {}", topic.name),
            form_action => format!("/forum/movetopic/{topic_id}/"),
            csrf_token => csrf,
            target_forums => target_forums,
            current_forum_id => topic.forum_id,
            cancel_url => format!("/forum/topic/{}/", topic.slug),
            error => Option::<String>::None,
        },
    )
}

#[derive(Deserialize)]
struct MoveForm {
    csrf_token: String,
    target_forum_id: i64,
}

async fn move_topic_submit(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(topic_id): Path<i64>,
    Form(form): Form<MoveForm>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    let Some(u) = user.filter(|u| u.is_moderator) else {
        return StatusCode::FORBIDDEN.into_response();
    };
    if !state.auth.verify_csrf(Some(&u), "mod", &form.csrf_token) {
        return StatusCode::FORBIDDEN.into_response();
    }
    let _ = forum_writes::move_topic(&state.db, topic_id, form.target_forum_id).await;
    state.invalidate_read_caches().await;
    if let Some(topic) =
        forum_reads::load_topic_view(&state.db, &snapshot, &topic_id.to_string(), 1, Some(&u))
            .await
            .ok()
            .flatten()
    {
        return Redirect::to(&format!("/forum/topic/{}/", topic.slug)).into_response();
    }
    Redirect::to("/forum/").into_response()
}

async fn vote_poll_submit(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(topic_id): Path<i64>,
    body: Bytes,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    let Some(u) = user.filter(|u| !u.is_banned) else {
        return StatusCode::FORBIDDEN.into_response();
    };
    let mut csrf = String::new();
    let mut options = Vec::new();
    for (k, v) in url::form_urlencoded::parse(&body) {
        if k == "csrf_token" {
            csrf = v.into_owned();
        } else if k == "option_id"
            && let Ok(id) = v.parse::<i64>()
        {
            options.push(id);
        }
    }
    if !state.auth.verify_csrf(Some(&u), "poll", &csrf) {
        return StatusCode::FORBIDDEN.into_response();
    }
    let Some(topic) =
        forum_reads::load_topic_view(&state.db, &snapshot, &topic_id.to_string(), 1, Some(&u))
            .await
            .ok()
            .flatten()
    else {
        return StatusCode::NOT_FOUND.into_response();
    };
    let _ = forum_writes::vote_poll(&state.db, topic_id, u.id, &options).await;
    Redirect::to(&format!("/forum/topic/{}/", topic.slug)).into_response()
}

async fn report_post_submit(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(post_id): Path<i64>,
    Form(form): Form<CsrfOnlyForm>,
) -> Response {
    let (_snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    let Some(u) = user.filter(|u| !u.is_banned) else {
        return StatusCode::FORBIDDEN.into_response();
    };
    if !state.auth.verify_csrf(Some(&u), "report", &form.csrf_token) {
        return StatusCode::FORBIDDEN.into_response();
    }
    let _ = forum_writes::report_post(&state.db, post_id, u.id).await;
    if let Some((_, _, _, _, _, slug, _, _)) = load_post_meta(&state, post_id).await {
        return Redirect::to(&format!("/forum/topic/{slug}/#postid-{post_id}")).into_response();
    }
    Redirect::to("/forum/").into_response()
}

async fn dismiss_report_submit(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(post_id): Path<i64>,
    Form(form): Form<CsrfOnlyForm>,
) -> Response {
    let (_snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    let Some(u) = user.filter(|u| u.is_moderator) else {
        return StatusCode::FORBIDDEN.into_response();
    };
    if !state.auth.verify_csrf(Some(&u), "mod", &form.csrf_token) {
        return StatusCode::FORBIDDEN.into_response();
    }
    let _ = forum_writes::dismiss_report(&state.db, post_id).await;
    Redirect::to("/forum/reports/").into_response()
}

async fn toggle_ban_submit(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(target_uid): Path<i64>,
    Form(form): Form<CsrfOnlyForm>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    let Some(u) = user.filter(|u| u.is_forum_admin && u.id != target_uid) else {
        return StatusCode::FORBIDDEN.into_response();
    };
    if !state.auth.verify_csrf(Some(&u), "ban", &form.csrf_token) {
        return StatusCode::FORBIDDEN.into_response();
    }
    let Some(target) = forum_reads::load_profile(
        &state.db,
        &snapshot,
        &target_uid.to_string(),
        Some(&u),
        Vec::new(),
    )
    .await
    .ok()
    .flatten() else {
        return StatusCode::NOT_FOUND.into_response();
    };
    if !target.can_ban {
        return StatusCode::FORBIDDEN.into_response();
    }
    let _ = forum_writes::set_user_ban(&state.db, target_uid, !target.is_banned).await;
    state.auth.invalidate_all_users().await;
    Redirect::to(&format!("/forum/profile/{}/", target.slug)).into_response()
}

async fn grant_permissions_submit(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(target_uid): Path<i64>,
    Form(form): Form<CsrfOnlyForm>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    let Some(u) = user.filter(|u| u.is_site_admin && target_uid > 0 && u.id != target_uid) else {
        return html_response(
            StatusCode::FORBIDDEN,
            "You cannot grant permissions to this user.".to_owned(),
        );
    };
    if !state.auth.verify_csrf(Some(&u), "perms", &form.csrf_token) {
        return html_response(
            StatusCode::FORBIDDEN,
            "You cannot grant permissions to this user.".to_owned(),
        );
    }
    match forum_writes::grant_member_permissions(&state.db, &snapshot, target_uid).await {
        Ok(group_term_id) => {
            state.auth.invalidate_all_users().await;
            state.invalidate_read_caches().await;
            if state.wp_root.is_some() {
                forum_writes::invalidate_wp_redis_user_cache(target_uid, group_term_id).await;
            }
            let target = format!(
                "{}/wp-admin/user-edit.php?user_id={target_uid}&updated=1",
                snapshot.site_url
            );
            with_engine_header(
                (StatusCode::SEE_OTHER, [(header::LOCATION, target)]).into_response(),
            )
        }
        Err(forum_writes::GrantPermissionsError::Denied) => html_response(
            StatusCode::FORBIDDEN,
            "You cannot grant permissions to this user.".to_owned(),
        ),
        Err(forum_writes::GrantPermissionsError::Unavailable) => html_response(
            StatusCode::CONFLICT,
            "The APDA member roles or forum group are unavailable.".to_owned(),
        ),
        Err(forum_writes::GrantPermissionsError::Failed) => html_response(
            StatusCode::INTERNAL_SERVER_ERROR,
            "Could not save all member permissions. You can retry from the topic.".to_owned(),
        ),
    }
}

#[derive(Deserialize)]
struct ReactRequest {
    post_id: i64,
    reaction: String,
}

async fn react_api(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<ReactRequest>,
) -> Response {
    let (snapshot, user) = match resolve_context(&state, &headers).await {
        Ok(v) => v,
        Err(r) => return r,
    };
    let Some(u) = user.filter(|u| !u.is_banned) else {
        return (
            StatusCode::FORBIDDEN,
            Json(json!({ "status": "error", "message": "Login required." })),
        )
            .into_response();
    };
    let csrf = headers
        .get("x-csrf-token")
        .and_then(|v| v.to_str().ok())
        .unwrap_or("");
    if !state.auth.verify_csrf(Some(&u), "react", csrf) {
        return (
            StatusCode::FORBIDDEN,
            Json(json!({ "status": "error", "message": "Invalid CSRF token." })),
        )
            .into_response();
    }

    // Verify user has permission to access the post's topic!
    let p_tbl = state.db.table("forum_posts");
    let t_tbl = state.db.table("forum_topics");
    let f_tbl = state.db.table("forum_forums");
    let row = crate::db::raw_query(format!(
        "SELECT p.author_id, t.author_id AS topic_author, t.approved, f.parent_id AS cat_id, f.forum_status \
         FROM {p_tbl} p INNER JOIN {t_tbl} t ON t.id = p.parent_id INNER JOIN {f_tbl} f ON f.id = t.parent_id \
         WHERE p.id = ? LIMIT 1"
    ))
    .bind(req.post_id)
    .fetch_optional(&state.db.pool)
    .await
    .ok()
    .flatten();
    let Some(r) = row else {
        return (
            StatusCode::NOT_FOUND,
            Json(json!({ "status": "error", "message": "Post not found." })),
        )
            .into_response();
    };
    let author_id: i64 = r.try_get("author_id").unwrap_or(0);
    let topic_author: i64 = r.try_get("topic_author").unwrap_or(0);
    let approved = r.try_get::<i64, _>("approved").unwrap_or(1) != 0;
    let cat_id: i64 = r.try_get("cat_id").unwrap_or(0);
    let status: String = r.try_get("forum_status").unwrap_or_default();
    if !permissions::can_access_topic(&snapshot, cat_id, &status, topic_author, approved, Some(&u))
    {
        return (
            StatusCode::FORBIDDEN,
            Json(json!({ "status": "error", "message": "Access denied." })),
        )
            .into_response();
    }

    match reactions::toggle(
        &state.db,
        req.post_id,
        u.id,
        author_id,
        &req.reaction,
        snapshot.options.reactions_show_names,
    )
    .await
    {
        Ok(Some(res)) => with_engine_header((StatusCode::OK, Json(res)).into_response()),
        Ok(None) => (
            StatusCode::BAD_REQUEST,
            Json(json!({ "status": "error", "message": "Unsupported reaction." })),
        )
            .into_response(),
        Err(_) => (
            StatusCode::INTERNAL_SERVER_ERROR,
            Json(json!({ "status": "error", "message": "Reaction update failed." })),
        )
            .into_response(),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn asset_urls_follow_independent_deployments() {
        assert_eq!(
            wordpress_revision("0123456789abcdef0123456789abcdef01234567\n"),
            Some("0123456789ab")
        );
        for invalid in ["", "short", &"x".repeat(40), &"é".repeat(20)] {
            assert_eq!(wordpress_revision(invalid), None);
        }
        assert_ne!(
            asset_key(&["site", "styles"]),
            asset_key(&["site", "new styles"])
        );
    }

    #[test]
    fn forum_count_labels() {
        assert_eq!(count_label(0, "Topic"), "0 Topics");
        assert_eq!(count_label(1, "post"), "1 post");
        assert_eq!(count_label(1_234_567, "view"), "1,234,567 views");
    }

    #[test]
    fn pagination_keeps_filters_and_omits_unavailable_links() {
        let p1 = Pagination::new("/forum/topic/intros/", 1, 93);
        assert_eq!(p1.first_url, None);
        assert_eq!(p1.prev_url, None);
        assert_eq!(p1.next_url.as_deref(), Some("/forum/topic/intros/?part=2"));
        assert_eq!(p1.last_url.as_deref(), Some("/forum/topic/intros/?part=93"));
        assert!(p1.filters.is_empty());

        let mid = Pagination::new("/forum/search/?keywords=a%26b+test&search_in=posts", 47, 93);
        assert_eq!(
            mid.prev_url.as_deref(),
            Some("/forum/search/?keywords=a%26b+test&search_in=posts&part=46")
        );
        assert_eq!(
            mid.filters,
            vec![
                ("keywords".into(), "a&b test".into()),
                ("search_in".into(), "posts".into())
            ]
        );
        let html = TEMPLATES
            .get_template("_pagination.html")
            .unwrap()
            .render(context! {pagination => mid})
            .unwrap();
        assert!(html.contains("Page 47 of 93"));
        assert!(html.contains(r#"name="keywords" value="a&amp;b test""#));
        assert!(html.contains(r#"name="search_in" value="posts""#));
        assert!(html.contains(r#"min="1" max="93""#));

        let last = Pagination::new("/forum/topic/intros/", 93, 93);
        assert_eq!(last.next_url, None);
        assert_eq!(last.last_url, None);
        assert_eq!(
            last.first_url.as_deref(),
            Some("/forum/topic/intros/?part=1")
        );
    }
}
