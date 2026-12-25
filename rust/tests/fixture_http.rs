//! End-to-end HTTP fixture tests verifying WordPress compatibility, permissions,
//! authentication (WP cookie + APDA SSO), reads, writes, reactions, polls, search,
//! uploads, and moderation.

use std::sync::Once;

use apda_forum::{
    AppState, app,
    auth::{SsoClaims, compute_wp_auth_hmac, mint_sso_cookie},
    db::{Db, install_sqlite_schema, raw_query},
};
use axum::{
    body::Body,
    http::{Request, StatusCode, header},
};
use http_body_util::BodyExt;
use ring::{digest, hmac};
use serde_json::Value;
use sqlx::any::{AnyPoolOptions, install_default_drivers};
use tower::ServiceExt;

const TEST_SSO_SECRET: &[u8] = b"0123456789abcdef0123456789abcdef";

static INIT_DRIVERS: Once = Once::new();

async fn setup_fixture() -> (AppState, tempfile::TempDir) {
    INIT_DRIVERS.call_once(install_default_drivers);
    let pool = AnyPoolOptions::new()
        .max_connections(1)
        .connect("sqlite::memory:")
        .await
        .unwrap();
    install_sqlite_schema(&pool, "wp_").await.unwrap();

    // Seed options: siteurl, blogname, custom login slug, forum options (no rate limit in test)
    let opts = r#"a:8:{s:11:"forum_title";s:5:"Forum";s:8:"location";i:15;s:14:"posts_per_page";i:20;s:15:"topics_per_page";i:20;s:25:"minimum_time_between_posts";i:0;s:16:"enable_reactions";b:1;s:12:"enable_polls";b:1;s:18:"allow_file_uploads";b:1;}"#;
    for (k, v) in [
        ("siteurl", "https://apda.online"),
        ("blogname", "APDA"),
        ("whl_page", "custom-login-slug"),
        ("asgarosforum_options", opts),
    ] {
        raw_query("INSERT INTO wp_options (option_name, option_value) VALUES (?, ?)")
            .bind(k)
            .bind(v)
            .execute(&pool)
            .await
            .unwrap();
    }

    // Restrict /forum/ page (post_id=15) to logged-in WP roles via _mkdo_rcbr_roles
    let rcbr = r#"a:2:{i:0;s:13:"administrator";i:1;s:10:"subscriber";}"#;
    raw_query("INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (15, '_mkdo_rcbr_roles', ?)")
        .bind(rcbr)
        .execute(&pool)
        .await
        .unwrap();

    // Categories: 5=Public (everyone), 9=Private (usergroup 7), 10=Board (usergroup 6)
    for (id, name, slug, order, ug_meta) in [
        (5, "Public Access", "public-access", "1", None),
        (
            9,
            "Private Access",
            "private-access",
            "2",
            Some(r#"a:2:{i:0;s:1:"6";i:1;s:1:"7";}"#),
        ),
        (
            10,
            "Board Access",
            "board-access",
            "3",
            Some(r#"a:1:{i:0;s:1:"6";}"#),
        ),
    ] {
        raw_query("INSERT INTO wp_terms (term_id, name, slug) VALUES (?, ?, ?)")
            .bind(id)
            .bind(name)
            .bind(slug)
            .execute(&pool)
            .await
            .unwrap();
        raw_query("INSERT INTO wp_term_taxonomy (term_taxonomy_id, term_id, taxonomy) VALUES (?, ?, 'asgarosforum-category')")
            .bind(id)
            .bind(id)
            .execute(&pool)
            .await
            .unwrap();
        raw_query("INSERT INTO wp_termmeta (term_id, meta_key, meta_value) VALUES (?, 'order', ?)")
            .bind(id)
            .bind(order)
            .execute(&pool)
            .await
            .unwrap();
        raw_query("INSERT INTO wp_termmeta (term_id, meta_key, meta_value) VALUES (?, 'category_access', 'everyone')")
            .bind(id)
            .execute(&pool)
            .await
            .unwrap();
        if let Some(ug) = ug_meta {
            raw_query("INSERT INTO wp_termmeta (term_id, meta_key, meta_value) VALUES (?, 'usergroups', ?)")
                .bind(id)
                .bind(ug)
                .execute(&pool)
                .await
                .unwrap();
        }
    }

    // Usergroups: 6=APDA Board, 7=APDA Members
    for (id, name, slug, color) in [
        (6, "APDA Board", "apda-board", "#dd3333"),
        (7, "APDA Members", "apda-members", "#1e73be"),
    ] {
        raw_query("INSERT INTO wp_terms (term_id, name, slug) VALUES (?, ?, ?)")
            .bind(id)
            .bind(name)
            .bind(slug)
            .execute(&pool)
            .await
            .unwrap();
        raw_query("INSERT INTO wp_term_taxonomy (term_taxonomy_id, term_id, taxonomy) VALUES (?, ?, 'asgarosforum-usergroup')")
            .bind(100 + id)
            .bind(id)
            .execute(&pool)
            .await
            .unwrap();
        raw_query("INSERT INTO wp_termmeta (term_id, meta_key, meta_value) VALUES (?, 'usergroup-color', ?)")
            .bind(id)
            .bind(color)
            .execute(&pool)
            .await
            .unwrap();
    }

    // Forums across all 3 categories
    for (id, name, slug, cat_id, status) in [
        (3, "General Discussion", "general-discussion", 5, "normal"),
        (4, "Private General", "private-general", 9, "normal"),
        (8, "Board Only", "board-only", 10, "normal"),
    ] {
        raw_query("INSERT INTO wp_forum_forums (id, name, slug, parent_id, parent_forum, sort, forum_status) VALUES (?, ?, ?, ?, 0, 1, ?)")
            .bind(id)
            .bind(name)
            .bind(slug)
            .bind(cat_id)
            .bind(status)
            .execute(&pool)
            .await
            .unwrap();
    }

    // Users:
    // 1 = Admin (WP administrator)
    // 2 = Plain subscriber (only Public Access)
    // 3 = APDA Member (subscriber + usergroup 7 -> Public + Private)
    // 4 = Board Member (subscriber + usergroup 6 -> Public + Private + Board)
    let pass_hash = "$P$B1234567890abcdef1234567890";
    for (id, login, display, cap, ug_ttid) in [
        (
            1,
            "admin",
            "Site Admin",
            r#"a:1:{s:13:"administrator";b:1;}"#,
            None,
        ),
        (
            2,
            "guestsub",
            "Plain Sub",
            r#"a:1:{s:10:"subscriber";b:1;}"#,
            None,
        ),
        (
            3,
            "debater",
            "APDA Debater",
            r#"a:1:{s:10:"subscriber";b:1;}"#,
            Some(107),
        ),
        (
            4,
            "boardrep",
            "Board Rep",
            r#"a:1:{s:10:"subscriber";b:1;}"#,
            Some(106),
        ),
    ] {
        raw_query("INSERT INTO wp_users (ID, user_login, user_pass, user_nicename, user_email, display_name) VALUES (?, ?, ?, ?, ?, ?)")
            .bind(id)
            .bind(login)
            .bind(pass_hash)
            .bind(login)
            .bind(format!("{login}@example.edu"))
            .bind(display)
            .execute(&pool)
            .await
            .unwrap();
        raw_query("INSERT INTO wp_usermeta (user_id, meta_key, meta_value) VALUES (?, 'wp_capabilities', ?)")
            .bind(id)
            .bind(cap)
            .execute(&pool)
            .await
            .unwrap();
        if let Some(ttid) = ug_ttid {
            raw_query(
                "INSERT INTO wp_term_relationships (object_id, term_taxonomy_id) VALUES (?, ?)",
            )
            .bind(id)
            .bind(ttid)
            .execute(&pool)
            .await
            .unwrap();
        }
    }

    // Topics & posts in Public, Private, and Board forums
    for (tid, fid, name, slug, text) in [
        (
            10,
            3,
            "Public Welcome Topic",
            "public-welcome-topic",
            "Welcome to public APDA debate!",
        ),
        (
            20,
            4,
            "Secret Private Thread",
            "secret-private-thread",
            "Private member motion discussion",
        ),
        (
            30,
            8,
            "Board Confidential Agenda",
            "board-confidential-agenda",
            "Board budget confidential item",
        ),
    ] {
        raw_query("INSERT INTO wp_forum_topics (id, parent_id, views, name, slug, author_id, sticky, closed, approved) VALUES (?, ?, 5, ?, ?, 1, 0, 0, 1)")
            .bind(tid)
            .bind(fid)
            .bind(name)
            .bind(slug)
            .execute(&pool)
            .await
            .unwrap();
        raw_query("INSERT INTO wp_forum_posts (id, text, parent_id, date, date_edit, author_id, author_edit, uploads, forum_id) VALUES (?, ?, ?, '2026-12-07 12:00:00', '1000-01-01 00:00:00', 1, 0, '', ?)")
            .bind(tid * 10)
            .bind(text)
            .bind(tid)
            .bind(fid)
            .execute(&pool)
            .await
            .unwrap();
    }

    let tmp = tempfile::tempdir().unwrap();
    let db = Db::new(pool, "wp_", false);
    let mut state = AppState::for_tests(db);
    state.wp_root = Some(tmp.path().to_path_buf());
    (state, tmp)
}

fn sso_cookie_for(uid: i64, sid: &str) -> String {
    let now = chrono::Utc::now().timestamp();
    let raw = mint_sso_cookie(
        TEST_SSO_SECRET,
        &SsoClaims {
            v: 1,
            uid,
            login: format!("u{uid}"),
            email: format!("u{uid}@example.edu"),
            first: String::new(),
            last: String::new(),
            roles: vec![],
            sid: sid.to_owned(),
            iat: now - 10,
            exp: now + 3600,
        },
    );
    format!("apda_sso={raw}")
}

async fn send(
    router: &axum::Router,
    req: Request<Body>,
) -> (StatusCode, axum::http::HeaderMap, String) {
    let resp = router.clone().oneshot(req).await.unwrap();
    let status = resp.status();
    let headers = resp.headers().clone();
    let bytes = resp.into_body().collect().await.unwrap().to_bytes();
    (
        status,
        headers,
        String::from_utf8_lossy(&bytes).into_owned(),
    )
}

#[tokio::test]
async fn signed_in_navigation_separates_site_and_discussion_search() {
    let (state, _tmp) = setup_fixture().await;
    let router = app(state);
    for user in [1, 2] {
        let (status, _, body) = send(
            &router,
            Request::get("/forum/")
                .header(header::COOKIE, sso_cookie_for(user, "sid-navigation"))
                .body(Body::empty())
                .unwrap(),
        )
        .await;
        assert_eq!(status, StatusCode::OK);
        assert_eq!(
            body.matches(r#"name="s" placeholder="Search APDA""#)
                .count(),
            2
        );
        assert_eq!(body.matches(r#"action="/forum/search/""#).count(), 1);
        assert!(
            body.contains(r#"name="keywords" maxlength="200" placeholder="Search discussions""#)
        );
        assert!(!body.contains("forum-navigation-mobile-btn"));
        assert!(body.contains("apda-web.css?ver="));
        let toolbar = body
            .split_once(r#"id="forum-navigation""#)
            .unwrap()
            .1
            .split_once("</nav>")
            .unwrap()
            .0;
        for label in [
            "Forum", "Profile", "Members", "Unread", "Activity", "Log out",
        ] {
            assert!(
                toolbar.contains(&format!(">{label}</a>")),
                "missing {label}"
            );
        }
        assert_eq!(toolbar.contains("Reports"), user == 1);
        assert_eq!(toolbar.contains("Unapproved"), user == 1);
        assert!(body.find(r#"<h1"#).unwrap() < body.find(r#"id="forum-header""#).unwrap());
        assert_eq!(body.matches("<h1").count(), 1);
    }
}

#[tokio::test]
async fn anonymous_redirected_and_wordpress_native_cookie_authenticates() {
    let (state, _tmp) = setup_fixture().await;
    let router = app(state.clone());

    // 1. Anonymous user gets 302 redirect to custom login slug with mkdo-rcbr-no-access
    let (st, hdrs, body) = send(
        &router,
        Request::get("/forum/").body(Body::empty()).unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::FOUND);
    let loc = hdrs.get(header::LOCATION).unwrap().to_str().unwrap();
    assert!(
        loc.contains("/custom-login-slug/?error=mkdo-rcbr-no-access"),
        "loc={loc}"
    );
    assert!(!body.contains("Public Welcome Topic"));

    // 2. Native WordPress `wordpress_logged_in_*` cookie works end-to-end!
    let token = "wp-native-session-token-123";
    let exp = chrono::Utc::now().timestamp() + 3600;
    let verifier = hex::encode(digest::digest(&digest::SHA256, token.as_bytes()).as_ref());
    let session_meta = format!(r#"a:1:{{s:64:"{verifier}";a:1:{{s:10:"expiration";i:{exp};}}}}"#);
    raw_query(
        "INSERT INTO wp_usermeta (user_id, meta_key, meta_value) VALUES (3, 'session_tokens', ?)",
    )
    .bind(session_meta)
    .execute(&state.db.pool)
    .await
    .unwrap();
    // pass_hash = "$P$B1234567890abcdef1234567890" -> pass_frag [8..12] = "5678"
    let mac = compute_wp_auth_hmac(
        "debater",
        "5678",
        exp,
        token,
        "test-logged-in-keytest-logged-in-salt",
    );
    let cookie = format!("wordpress_logged_in_test=debater|{exp}|{token}|{mac}");

    let (st, hdrs, body) = send(
        &router,
        Request::get("/forum/")
            .header(header::COOKIE, cookie)
            .body(Body::empty())
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::OK);
    assert_eq!(hdrs.get("x-forum-engine").unwrap(), "apda-forum-rust");
    assert!(body.contains("Public Access"));
    assert!(body.contains("Private Access"));
    assert!(
        !body.contains("Board Access"),
        "APDA Member must NOT see Board Access"
    );
}

#[tokio::test]
async fn category_isolation_across_overview_topic_activity_search_and_sso_revoke() {
    let (state, _tmp) = setup_fixture().await;
    let router = app(state.clone());

    let plain_cookie = sso_cookie_for(2, "sid-plain");
    let board_cookie = sso_cookie_for(4, "sid-board");

    // Plain subscriber sees Public only — NEVER Private or Board in overview, topic, search, activity
    let (st, _, ov) = send(
        &router,
        Request::get("/forum/")
            .header(header::COOKIE, &plain_cookie)
            .body(Body::empty())
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::OK);
    assert!(ov.contains("General Discussion"));
    assert!(!ov.contains("Private General"));
    assert!(!ov.contains("Board Only"));

    // Direct topic URL to private/board thread returns 404 for plain subscriber
    for secret_path in [
        "/forum/topic/secret-private-thread/",
        "/forum/topic/board-confidential-agenda/",
    ] {
        let (st, _, body) = send(
            &router,
            Request::get(secret_path)
                .header(header::COOKIE, &plain_cookie)
                .body(Body::empty())
                .unwrap(),
        )
        .await;
        assert_eq!(st, StatusCode::NOT_FOUND, "leaked {secret_path}");
        assert!(!body.contains("confidential"));
    }

    // Search cannot leak private or board posts to plain subscriber
    let (st, _, search_html) = send(
        &router,
        Request::get("/forum/search/?keywords=confidential")
            .header(header::COOKIE, &plain_cookie)
            .body(Body::empty())
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::OK);
    assert!(!search_html.contains("Board Confidential Agenda"));

    // Board member CAN find the board topic in default thread-first search (title matches)
    let (st, _, board_search) = send(
        &router,
        Request::get("/forum/search/?keywords=confidential")
            .header(header::COOKIE, &board_cookie)
            .body(Body::empty())
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::OK);
    assert!(board_search.contains("Threads (1)"));
    assert!(board_search.contains(r#"href="/forum/topic/board-confidential-agenda/""#));
    assert!(board_search.contains("search_in=posts"));

    // Body-only keyword ("budget") does NOT match default thread search, only pivots with search_in=posts
    let (st, _, body_default) = send(
        &router,
        Request::get("/forum/search/?keywords=budget")
            .header(header::COOKIE, &board_cookie)
            .body(Body::empty())
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::OK);
    assert!(body_default.contains("Threads (0)"));
    assert!(!body_default.contains("Board Confidential Agenda"));
    assert!(body_default.contains("search_in=posts"));

    let (st, _, body_posts_board) = send(
        &router,
        Request::get("/forum/search/?keywords=budget&search_in=posts")
            .header(header::COOKIE, &board_cookie)
            .body(Body::empty())
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::OK);
    assert!(body_posts_board.contains("Posts (1)"));
    assert!(body_posts_board.contains("Board Confidential Agenda"));
    assert!(
        body_posts_board.contains(r#"href="/forum/topic/board-confidential-agenda/#postid-300""#)
    );

    // Post-body search still enforces category isolation for plain subscriber
    let (st, _, body_posts_plain) = send(
        &router,
        Request::get("/forum/search/?keywords=budget&search_in=posts")
            .header(header::COOKIE, &plain_cookie)
            .body(Body::empty())
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::OK);
    assert!(body_posts_plain.contains("Posts (0)"));
    assert!(!body_posts_plain.contains("Board Confidential Agenda"));

    // Revoking `sid-board` via signed /forum/sso/revoke/ immediately drops access
    let ts = chrono::Utc::now().timestamp();
    let key = hmac::Key::new(hmac::HMAC_SHA256, TEST_SSO_SECRET);
    let sig = hex::encode(hmac::sign(&key, format!("revoke|{ts}|sid-board").as_bytes()).as_ref());
    let (st, _, _) = send(
        &router,
        Request::post("/forum/sso/revoke/")
            .header(header::CONTENT_TYPE, "application/json")
            .body(Body::from(
                serde_json::json!({"ts": ts, "sid": "sid-board", "sig": sig}).to_string(),
            ))
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::OK);

    let (st, _, _) = send(
        &router,
        Request::get("/forum/")
            .header(header::COOKIE, &board_cookie)
            .body(Body::empty())
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::FOUND);
}

#[tokio::test]
async fn full_write_reactions_poll_upload_and_moderation_lifecycle() {
    let (state, tmp) = setup_fixture().await;
    let router = app(state.clone());

    let debater_cookie = sso_cookie_for(3, "sid-debater");
    let admin_cookie = sso_cookie_for(1, "sid-admin");

    // Get CSRF tokens from addtopic form
    let (st, _, form_html) = send(
        &router,
        Request::get("/forum/addtopic/3/")
            .header(header::COOKIE, &debater_cookie)
            .body(Body::empty())
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::OK);
    let csrf_post = extract_input_value(&form_html, "csrf_token").unwrap();

    // 1. Create a new topic with a poll AND an uploaded PNG file
    let boundary = "----apdatestboundary";
    let multipart_body = format!(
        "--{b}\r\nContent-Disposition: form-data; name=\"csrf_token\"\r\n\r\n{csrf_post}\r\n\
         --{b}\r\nContent-Disposition: form-data; name=\"subject\"\r\n\r\nNationals Motion Poll\r\n\
         --{b}\r\nContent-Disposition: form-data; name=\"message\"\r\n\r\nLet's vote on [spoiler]secret case[/spoiler]!\r\n\
         --{b}\r\nContent-Disposition: form-data; name=\"poll_title\"\r\n\r\nBest format?\r\n\
         --{b}\r\nContent-Disposition: form-data; name=\"poll_options\"\r\n\r\nAPDA\nBP\r\n\
         --{b}\r\nContent-Disposition: form-data; name=\"files\"; filename=\"chart.png\"\r\nContent-Type: image/png\r\n\r\nPNGDATA\r\n\
         --{b}--\r\n",
        b = boundary
    );
    let (st, hdrs, _) = send(
        &router,
        Request::post("/forum/addtopic/3/")
            .header(header::COOKIE, &debater_cookie)
            .header(
                header::CONTENT_TYPE,
                format!("multipart/form-data; boundary={boundary}"),
            )
            .body(Body::from(multipart_body))
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::SEE_OTHER);
    let topic_loc = hdrs
        .get(header::LOCATION)
        .unwrap()
        .to_str()
        .unwrap()
        .to_owned();
    assert_eq!(topic_loc, "/forum/topic/nationals-motion-poll/");

    // Load created topic & verify spoiler, poll, upload thumbnail, and reaction picker
    let (st, _, topic_html) = send(
        &router,
        Request::get(&topic_loc)
            .header(header::COOKIE, &debater_cookie)
            .body(Body::empty())
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::OK);
    let trail = topic_html
        .split_once(r#"id="forum-breadcrumbs""#)
        .unwrap()
        .1
        .split_once("</nav>")
        .unwrap()
        .0;
    assert!(trail.contains("General Discussion"));
    assert!(!trail.contains("Nationals Motion Poll"));
    assert!(topic_html.contains(r#"<h1 class="main-title">Nationals Motion Poll</h1>"#));
    assert!(topic_html.contains(r#"<details class="af-spoiler">"#));
    assert!(topic_html.contains("Best format?"));
    assert!(topic_html.contains("chart.png"));

    let post_id: i64 = sqlx::query_scalar("SELECT MAX(id) FROM wp_forum_posts")
        .fetch_one(&state.db.pool)
        .await
        .unwrap();
    assert!(
        tmp.path()
            .join(format!(
                "wp-content/uploads/asgarosforum/{post_id}/chart.png"
            ))
            .is_file()
    );

    // 2. Toggle multiple reactions on the same post + verify flag rejection
    let csrf_react = extract_attr(&topic_html, "data-csrf").unwrap();
    assert!(topic_html.contains(r#"aria-label="Add reaction""#));
    assert!(topic_html.contains(r#"data-react-key="fire""#));
    for (key, active) in [("fire", true), ("heart", true), ("fire", false)] {
        let (st, _, rjson) = send(
            &router,
            Request::post("/forum/api/react")
                .header(header::COOKIE, &debater_cookie)
                .header(header::CONTENT_TYPE, "application/json")
                .header("x-csrf-token", &csrf_react)
                .body(Body::from(
                    serde_json::json!({"post_id": post_id, "reaction": key}).to_string(),
                ))
                .unwrap(),
        )
        .await;
        assert_eq!(st, StatusCode::OK);
        let parsed: Value = serde_json::from_str(&rjson).unwrap();
        assert_eq!(parsed["active"], active);
    }
    // Reload to check the selected reaction survives removing a different one.
    let (_, _, after_reactions) = send(
        &router,
        Request::get(&topic_loc)
            .header(header::COOKIE, &debater_cookie)
            .body(Body::empty())
            .unwrap(),
    )
    .await;
    let pills = after_reactions
        .split_once("<details class=\"af-react-picker\"")
        .unwrap()
        .0;
    assert!(pills.contains(r#"data-react-key="heart""#));
    assert!(pills.contains(r#"aria-pressed="true""#));
    assert!(!pills.contains(r#"data-react-key="fire""#));
    // Reject flag emoji
    let (st, _, _) = send(
        &router,
        Request::post("/forum/api/react")
            .header(header::COOKIE, &debater_cookie)
            .header(header::CONTENT_TYPE, "application/json")
            .header("x-csrf-token", &csrf_react)
            .body(Body::from(
                serde_json::json!({"post_id": post_id, "reaction": "🇺🇸"}).to_string(),
            ))
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::BAD_REQUEST);

    // 3. Vote in the poll
    let poll_opt_id: i64 = sqlx::query_scalar("SELECT MIN(id) FROM wp_forum_polls_options")
        .fetch_one(&state.db.pool)
        .await
        .unwrap();
    let topic_id: i64 =
        sqlx::query_scalar("SELECT id FROM wp_forum_topics WHERE slug = 'nationals-motion-poll'")
            .fetch_one(&state.db.pool)
            .await
            .unwrap();
    let csrf_poll =
        extract_form_csrf(&topic_html, &format!("/forum/poll/{topic_id}/vote")).unwrap();
    let (st, _, _) = send(
        &router,
        Request::post(format!("/forum/poll/{topic_id}/vote"))
            .header(header::COOKIE, &debater_cookie)
            .header(header::CONTENT_TYPE, "application/x-www-form-urlencoded")
            .body(Body::from(format!(
                "csrf_token={csrf_poll}&option_id={poll_opt_id}"
            )))
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::SEE_OTHER);

    // 4. Admin pins & closes topic; legacy URL & assets & healthz work
    let (_, _, admin_topic_html) = send(
        &router,
        Request::get(&topic_loc)
            .header(header::COOKIE, &admin_cookie)
            .body(Body::empty())
            .unwrap(),
    )
    .await;
    let csrf_mod = extract_form_csrf(
        &admin_topic_html,
        &format!("/forum/topic/{topic_id}/sticky"),
    )
    .unwrap();
    let (st, _, _) = send(
        &router,
        Request::post(format!("/forum/topic/{topic_id}/sticky"))
            .header(header::COOKIE, &admin_cookie)
            .header(header::CONTENT_TYPE, "application/x-www-form-urlencoded")
            .body(Body::from(format!("csrf_token={csrf_mod}")))
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::SEE_OTHER);

    for (path, expected_body) in [
        (
            "/forum/assets/apda-nav.css",
            include_str!("../../scripts/deploy/apda-nav/apda-nav.css"),
        ),
        (
            "/forum/assets/apda-nav.js",
            include_str!("../../scripts/deploy/apda-nav/apda-nav.js"),
        ),
    ] {
        let (st, hdrs, body) = send(&router, Request::get(path).body(Body::empty()).unwrap()).await;
        assert_eq!(st, StatusCode::OK, "failed {path}");
        assert!(
            hdrs.get(header::CACHE_CONTROL)
                .unwrap()
                .to_str()
                .unwrap()
                .contains("immutable")
        );
        assert_eq!(body, expected_body, "nav asset drift on {path}");
    }

    let (st, hdrs, _) = send(
        &router,
        Request::get("/forum/assets/fonts/bvp-600.woff2")
            .body(Body::empty())
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::OK);
    assert!(
        hdrs.get(header::CACHE_CONTROL)
            .unwrap()
            .to_str()
            .unwrap()
            .contains("immutable")
    );

    let (st, _, hz) = send(
        &router,
        Request::get("/forum/healthz").body(Body::empty()).unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::OK);
    assert!(hz.contains("apda-forum-rust"));

    // 5. Legacy WordPress-slashed posts & topic titles render cleanly without backslashes
    raw_query("INSERT INTO wp_forum_topics (id, parent_id, views, name, slug, author_id, sticky, closed, approved) VALUES (99, 3, 1, ?, 'legacy-slashes-topic', 1, 0, 0, 1)")
        .bind(r#"APDA\'s \"Legacy\" Thread"#)
        .execute(&state.db.pool)
        .await
        .unwrap();
    raw_query("INSERT INTO wp_forum_posts (id, text, parent_id, date, date_edit, author_id, author_edit, uploads, forum_id) VALUES (990, ?, 99, '2026-12-07 12:00:00', '1000-01-01 00:00:00', 1, 0, '', 3)")
        .bind(r#"It\'s a \"great\" <a href=\"https://apda.online\">debate</a>!"#)
        .execute(&state.db.pool)
        .await
        .unwrap();

    let (st, _, legacy_topic) = send(
        &router,
        Request::get("/forum/topic/legacy-slashes-topic/")
            .header(header::COOKIE, &admin_cookie)
            .body(Body::empty())
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::OK);
    assert!(legacy_topic.contains(r#"It's a "great" <a href="https://apda.online">debate</a>!"#));
    assert!(!legacy_topic.contains(r"\'"));
    assert!(!legacy_topic.contains(r#"\""#));

    // 6. Non-ASCII titles get WordPress percent-encoded slugs; decoded URLs must still resolve
    raw_query("INSERT INTO wp_forum_topics (id, parent_id, views, name, slug, author_id, sticky, closed, approved) VALUES (98, 3, 1, ?, 'gw-fall-proams-2026-%e4%b8%ad%e5%9b%bd-%f0%9f%87%a8%f0%9f%87%b3', 1, 0, 0, 1)")
        .bind("GW Fall ProAms 2026: 中国 🇨🇳")
        .execute(&state.db.pool)
        .await
        .unwrap();
    raw_query("INSERT INTO wp_forum_posts (id, text, parent_id, date, date_edit, author_id, author_edit, uploads, forum_id) VALUES (980, 'Unicode slug topic body', 98, '2026-12-07 12:00:00', '1000-01-01 00:00:00', 1, 0, '', 3)")
        .execute(&state.db.pool)
        .await
        .unwrap();
    for path in [
        "/forum/topic/gw-fall-proams-2026-%e4%b8%ad%e5%9b%bd-%f0%9f%87%a8%f0%9f%87%b3/",
        "/forum/topic/gw-fall-proams-2026-%E4%B8%AD%E5%9B%BD-%F0%9F%87%A8%F0%9F%87%B3/",
    ] {
        let (st, _, unicode_topic) = send(
            &router,
            Request::get(path)
                .header(header::COOKIE, &admin_cookie)
                .body(Body::empty())
                .unwrap(),
        )
        .await;
        assert_eq!(st, StatusCode::OK, "{path}");
        assert!(unicode_topic.contains("Unicode slug topic body"), "{path}");
    }

    let (st, _, legacy_edit) = send(
        &router,
        Request::get("/forum/editpost/990/")
            .header(header::COOKIE, &admin_cookie)
            .body(Body::empty())
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::OK);
    assert!(!legacy_edit.contains(r"\'"));
}

#[tokio::test]
async fn admin_permission_buttons_render_and_grant_member_roles_and_group() {
    let (mut state, _tmp) = setup_fixture().await;
    state.wp_root = None;

    // Register wp_user_roles and a post by non-admin user 2 in topic 10.
    // (setup_fixture already seeds the `apda-members` usergroup as term_id=7, term_taxonomy_id=107.)
    raw_query("INSERT INTO wp_options (option_name, option_value) VALUES ('wp_user_roles', ?)")
        .bind(r#"a:3:{s:13:"administrator";a:0:{}s:10:"subscriber";a:0:{}s:19:"private_side_viewer";a:0:{}}"#)
        .execute(&state.db.pool)
        .await
        .unwrap();
    raw_query("INSERT INTO wp_forum_posts (id, text, parent_id, date, date_edit, author_id, author_edit, uploads, forum_id) VALUES (550, 'New debater intro', 10, '2026-12-07 13:00:00', '1000-01-01 00:00:00', 2, 0, '', 3)")
        .execute(&state.db.pool)
        .await
        .unwrap();
    state.snapshot_cache.invalidate_all();

    let router = app(state.clone());
    let admin_cookie = sso_cookie_for(1, "perm-admin");
    let debater_cookie = sso_cookie_for(2, "perm-debater");

    // 1. Regular member does NOT see Edit perms / Add perms on topic page.
    let (st, _, member_html) = send(
        &router,
        Request::get("/forum/topic/public-welcome-topic/")
            .header(header::COOKIE, &debater_cookie)
            .body(Body::empty())
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::OK);
    assert!(!member_html.contains("apda-add-permissions"));
    assert!(!member_html.contains("apda-edit-permissions"));

    // 2. Site admin sees Edit perms + Add perms on non-admin author (user 2), not Add perms on self (user 1).
    let (st, _, admin_html) = send(
        &router,
        Request::get("/forum/topic/public-welcome-topic/")
            .header(header::COOKIE, &admin_cookie)
            .body(Body::empty())
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::OK);
    assert!(admin_html.contains("apda-edit-permissions"));
    assert!(admin_html.contains("/forum/permissions/grant/2"));
    assert!(!admin_html.contains("/forum/permissions/grant/1"));

    let csrf_perms = extract_form_csrf(&admin_html, "/forum/permissions/grant/2").unwrap();

    // 3. Regular user cannot POST grant endpoint.
    let (st, _, _) = send(
        &router,
        Request::post("/forum/permissions/grant/2")
            .header(header::COOKIE, &debater_cookie)
            .header(header::CONTENT_TYPE, "application/x-www-form-urlencoded")
            .body(Body::from(format!("csrf_token={csrf_perms}")))
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::FORBIDDEN);

    // 4. Site admin cannot grant bundle to admin account (self or another admin).
    let (st, _, _) = send(
        &router,
        Request::post("/forum/permissions/grant/1")
            .header(header::COOKIE, &admin_cookie)
            .header(header::CONTENT_TYPE, "application/x-www-form-urlencoded")
            .body(Body::from(format!("csrf_token={csrf_perms}")))
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::FORBIDDEN);

    // 5. Site admin grants permissions to user 2 -> 303 to WP edit user + saves roles & apda-members group idempotently.
    for _ in 0..2 {
        let (st, hdrs, _) = send(
            &router,
            Request::post("/forum/permissions/grant/2")
                .header(header::COOKIE, &admin_cookie)
                .header(header::CONTENT_TYPE, "application/x-www-form-urlencoded")
                .body(Body::from(format!("csrf_token={csrf_perms}")))
                .unwrap(),
        )
        .await;
        assert_eq!(st, StatusCode::SEE_OTHER);
        assert_eq!(
            hdrs.get(header::LOCATION).unwrap().to_str().unwrap(),
            "https://apda.online/wp-admin/user-edit.php?user_id=2&updated=1"
        );
    }

    let caps: String = sqlx::query_scalar(
        "SELECT meta_value FROM wp_usermeta WHERE user_id = 2 AND meta_key = 'wp_capabilities'",
    )
    .fetch_one(&state.db.pool)
    .await
    .unwrap();
    assert!(caps.contains("\"subscriber\""));
    assert!(caps.contains("\"private_side_viewer\""));

    let grp_count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM wp_term_relationships WHERE object_id = 2 AND term_taxonomy_id = 107",
    )
    .fetch_one(&state.db.pool)
    .await
    .unwrap();
    assert_eq!(grp_count, 1);
}

fn extract_input_value(html: &str, name: &str) -> Option<String> {
    let needle = format!("name=\"{name}\" value=\"");
    let start = html.find(&needle)? + needle.len();
    let end = html[start..].find('"')?;
    Some(html[start..start + end].to_owned())
}

fn extract_attr(html: &str, attr: &str) -> Option<String> {
    let needle = format!("{attr}=\"");
    let start = html.find(&needle)? + needle.len();
    let end = html[start..].find('"')?;
    Some(html[start..start + end].to_owned())
}

fn extract_form_csrf(html: &str, action: &str) -> Option<String> {
    let start = html.find(&format!("action=\"{action}\""))?;
    extract_input_value(&html[start..], "csrf_token")
}

#[tokio::test]
async fn read_status_is_per_reader_and_follows_the_latest_reply() {
    let (state, _tmp) = setup_fixture().await;
    let pool = &state.db.pool;
    let reader = sso_cookie_for(2, "reader");
    let other = sso_cookie_for(3, "other");
    let router = app(state.clone());
    let list = "/forum/forum/general-discussion/";
    let topic = "/forum/topic/public-welcome-topic/";
    let get = |url: &str, cookie: &str| {
        send(
            &router,
            Request::get(url)
                .header(header::COOKIE, cookie)
                .body(Body::empty())
                .unwrap(),
        )
    };

    // Seed one pinned topic and an old timestamp from the previous Rust release.
    raw_query(
        "INSERT INTO wp_forum_topics (id,parent_id,name,slug,author_id,sticky,closed,approved)
               VALUES (11,3,'Tournament registration','registration',1,1,0,1)",
    )
    .execute(pool)
    .await
    .unwrap();
    raw_query(
        "INSERT INTO wp_forum_posts (id,text,parent_id,date,author_id,forum_id)
               VALUES (101,'Registration opens Monday',11,'2024-06-02 12:00:00',1,3)",
    )
    .execute(pool)
    .await
    .unwrap();
    raw_query(
        "INSERT INTO wp_usermeta (user_id, meta_key, meta_value)
               VALUES (2,'asgarosforum_unread_topics',?)",
    )
    .bind(r#"a:1:{i:11;s:19:"2024-06-03 12:00:00";}"#)
    .execute(pool)
    .await
    .unwrap();
    let date = (chrono::Utc::now() - chrono::Duration::minutes(3))
        .format("%Y-%m-%d %H:%M:%S")
        .to_string();
    raw_query("UPDATE wp_forum_posts SET date = ? WHERE id = 100")
        .bind(&date)
        .execute(pool)
        .await
        .unwrap();

    let (st, _, initial) = get(list, &reader).await;
    assert_eq!(st, StatusCode::OK);
    assert!(initial.contains(r#"class="topic-element topic-sticky is-read""#));
    assert!(initial.contains(r#"aria-label="Unread""#));
    assert!(get("/forum/unread/", &reader).await.2.contains(topic));
    send(
        &router,
        Request::get(topic)
            .header(header::COOKIE, &reader)
            .header("sec-purpose", "prefetch")
            .body(Body::empty())
            .unwrap(),
    )
    .await;
    assert!(!get(list, &reader).await.2.contains("topic-element is-read"));

    assert_eq!(get(topic, &reader).await.0, StatusCode::OK);
    let (_, _, after) = get(list, &reader).await;
    assert!(after.contains("topic-element is-read"));
    assert!(!after.contains(r#"aria-label="Unread""#));
    assert!(!get("/forum/unread/", &reader).await.2.contains(topic));
    assert!(!get(list, &other).await.2.contains("is-read"));

    for page in ["/forum/activity/", "/forum/search/?keywords=Welcome"] {
        assert!(
            get(page, &reader).await.2.contains("af-row is-read"),
            "{page}"
        );
        assert!(
            !get(page, &other).await.2.contains("af-row is-read"),
            "{page}"
        );
    }

    // A reply with the same timestamp but a larger post ID must turn the row blue.
    raw_query(
        "INSERT INTO wp_forum_posts (id,text,parent_id,date,author_id,forum_id)
               VALUES (102,'See you there!',10,?,3,3)",
    )
    .bind(&date)
    .execute(pool)
    .await
    .unwrap();
    state.invalidate_read_caches().await;
    assert!(!get(list, &reader).await.2.contains("topic-element is-read"));
    assert!(
        !get("/forum/search/?keywords=Welcome", &reader)
            .await
            .2
            .contains("af-row is-read")
    );
    let (_, _, unread) = get("/forum/unread/", &reader).await;
    assert!(unread.contains(topic));
    let token = extract_form_csrf(&unread, "/forum/markallread/").unwrap();
    let (st, _, _) = send(
        &router,
        Request::post("/forum/markallread/")
            .header(header::COOKIE, &reader)
            .header(header::CONTENT_TYPE, "application/x-www-form-urlencoded")
            .body(Body::from(format!("csrf_token={token}")))
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::SEE_OTHER);
    assert!(get(list, &reader).await.2.contains("topic-element is-read"));
    assert!(
        get("/forum/", &reader)
            .await
            .2
            .contains("forum-poster-topic is-read")
    );
    assert!(
        !get("/forum/", &other)
            .await
            .2
            .contains("forum-poster-topic is-read")
    );
}

#[tokio::test]
async fn rust_writes_call_the_signed_wordpress_notification_route() {
    use std::{
        sync::{
            Arc, Mutex,
            atomic::{AtomicUsize, Ordering},
        },
        time::Duration,
    };

    use apda_forum::notify::{NotifyEvent, WpNotifier, sign_notify};

    // A stand-in for the WordPress `asgaros-forum/v1/rust-notify` route. The first call fails
    // as if WordPress were restarting, so the reply's notification has to be retried.
    let calls: Arc<Mutex<Vec<String>>> = Arc::default();
    let attempts = Arc::new(AtomicUsize::new(0));
    let fake_wp = {
        let calls = Arc::clone(&calls);
        let attempts = Arc::clone(&attempts);
        axum::Router::new().route(
            "/wp-json/asgaros-forum/v1/rust-notify",
            axum::routing::post(move |body: axum::body::Bytes| {
                let calls = Arc::clone(&calls);
                let attempts = Arc::clone(&attempts);
                async move {
                    if attempts.fetch_add(1, Ordering::SeqCst) == 0 {
                        return StatusCode::SERVICE_UNAVAILABLE;
                    }
                    calls
                        .lock()
                        .unwrap()
                        .push(String::from_utf8_lossy(&body).into_owned());
                    StatusCode::OK
                }
            }),
        )
    };
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    let addr = listener.local_addr().unwrap();
    tokio::spawn(async move {
        axum::serve(listener, fake_wp).await.unwrap();
    });

    let (mut state, _tmp) = setup_fixture().await;
    state.notifier = Arc::new(
        WpNotifier::new(
            Some(format!(
                "http://{addr}/wp-json/asgaros-forum/v1/rust-notify"
            )),
            Some(TEST_SSO_SECRET.to_vec()),
        )
        .with_retry_delays(vec![Duration::from_millis(20); 3]),
    );
    let router = app(state.clone());
    let cookie = sso_cookie_for(3, "sid-notify");

    let (st, _, form_html) = send(
        &router,
        Request::get("/forum/addtopic/3/")
            .header(header::COOKIE, &cookie)
            .body(Body::empty())
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::OK);
    let csrf = extract_input_value(&form_html, "csrf_token").unwrap();
    let boundary = "----apdanotifyboundary";
    fn multipart(boundary: &str, fields: &[(&str, &str)]) -> String {
        let mut body = String::new();
        for (name, value) in fields {
            body.push_str(&format!(
                "--{boundary}\r\nContent-Disposition: form-data; name=\"{name}\"\r\n\r\n{value}\r\n"
            ));
        }
        body.push_str(&format!("--{boundary}--\r\n"));
        body
    }
    let wait_for_calls = |n: usize| {
        let calls = Arc::clone(&calls);
        async move {
            for _ in 0..250 {
                if calls.lock().unwrap().len() >= n {
                    return calls.lock().unwrap().clone();
                }
                tokio::time::sleep(Duration::from_millis(20)).await;
            }
            panic!("WordPress notification route was not called {n} time(s)");
        }
    };
    let parse = |raw: &str| -> std::collections::HashMap<String, String> {
        url::form_urlencoded::parse(raw.as_bytes())
            .into_owned()
            .collect()
    };

    // 1. A reply: the post is saved and redirected at once; the notification follows.
    let (st, _, _) = send(
        &router,
        Request::post("/forum/addpost/10/")
            .header(header::COOKIE, &cookie)
            .header(
                header::CONTENT_TYPE,
                format!("multipart/form-data; boundary={boundary}"),
            )
            .body(Body::from(multipart(
                boundary,
                &[
                    ("csrf_token", csrf.as_str()),
                    (
                        "message",
                        "Reply that subscribers should hear about @boardrep",
                    ),
                ],
            )))
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::SEE_OTHER);
    let reply_id: i64 = sqlx::query_scalar("SELECT MAX(id) FROM wp_forum_posts")
        .fetch_one(&state.db.pool)
        .await
        .unwrap();
    let first = parse(&wait_for_calls(1).await[0]);
    assert_eq!(first["event"], "post");
    assert_eq!(first["id"], reply_id.to_string());
    let ts: i64 = first["ts"].parse().unwrap();
    assert_eq!(
        first["sig"],
        sign_notify(TEST_SSO_SECRET, ts, NotifyEvent::Post, reply_id)
    );
    assert_eq!(
        attempts.load(Ordering::SeqCst),
        2,
        "the failed first delivery must be retried"
    );

    // The same author posts again next; age the reply past the 30 s flood limit.
    let earlier = (chrono::Utc::now() - chrono::Duration::minutes(10))
        .format("%Y-%m-%d %H:%M:%S")
        .to_string();
    raw_query("UPDATE wp_forum_posts SET date = ? WHERE id = ?")
        .bind(&earlier)
        .bind(reply_id)
        .execute(&state.db.pool)
        .await
        .unwrap();

    // 2. A new topic notifies about the topic (not its first post).
    let (st, hdrs, _) = send(
        &router,
        Request::post("/forum/addtopic/3/")
            .header(header::COOKIE, &cookie)
            .header(
                header::CONTENT_TYPE,
                format!("multipart/form-data; boundary={boundary}"),
            )
            .body(Body::from(multipart(
                boundary,
                &[
                    ("csrf_token", csrf.as_str()),
                    ("subject", "Notify subscribers topic"),
                    ("message", "Forum subscribers should get this"),
                ],
            )))
            .unwrap(),
    )
    .await;
    assert_eq!(st, StatusCode::SEE_OTHER);
    assert_eq!(
        hdrs.get(header::LOCATION).unwrap(),
        "/forum/topic/notify-subscribers-topic/"
    );
    let topic_id: i64 = sqlx::query_scalar("SELECT MAX(id) FROM wp_forum_topics")
        .fetch_one(&state.db.pool)
        .await
        .unwrap();
    let second = parse(&wait_for_calls(2).await[1]);
    assert_eq!(second["event"], "topic");
    assert_eq!(second["id"], topic_id.to_string());
    let ts: i64 = second["ts"].parse().unwrap();
    assert_eq!(
        second["sig"],
        sign_notify(TEST_SSO_SECRET, ts, NotifyEvent::Topic, topic_id)
    );

    // 3. A notifier that WordPress rejects (bad signature, 403) gives up without retrying.
    let rejecting = WpNotifier::new(
        Some(format!("http://{addr}/wp-json/asgaros-forum/v1/missing")),
        Some(TEST_SSO_SECRET.to_vec()),
    )
    .with_retry_delays(vec![Duration::from_millis(20); 3]);
    assert!(!rejecting.deliver(NotifyEvent::Post, reply_id).await);
}
