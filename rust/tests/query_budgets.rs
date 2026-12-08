//! SQL query budget tests (mirroring `MIT-Tab/black-rod/rust/tests/query_budgets.rs`)
//! ensuring O(1) statement counts with zero N+1 regressions as forums, topics, and posts scale.

use std::sync::{
    Arc, Once,
    atomic::{AtomicUsize, Ordering},
};

use apda_forum::{
    AppState, app,
    auth::{SsoClaims, mint_sso_cookie},
    db::{Db, install_sqlite_schema, raw_query},
};
use axum::{
    body::Body,
    http::{Request, StatusCode, header},
};
use sqlx::{
    Connection,
    any::{AnyPoolOptions, install_default_drivers},
};
use tower::ServiceExt;
use tracing::{
    Event, Metadata, Subscriber,
    span::{Attributes, Id, Record},
};

const TEST_SSO_SECRET: &[u8] = b"0123456789abcdef0123456789abcdef";
static INIT_DRIVERS: Once = Once::new();

struct StatementCounter(Arc<AtomicUsize>);

impl Subscriber for StatementCounter {
    fn enabled(&self, metadata: &Metadata<'_>) -> bool {
        metadata.target() == "sqlx::query"
    }

    fn event(&self, event: &Event<'_>) {
        if self.enabled(event.metadata()) {
            self.0.fetch_add(1, Ordering::Relaxed);
        }
    }

    fn new_span(&self, _: &Attributes<'_>) -> Id {
        unreachable!("StatementCounter only tracks query events")
    }
    fn record(&self, _: &Id, _: &Record<'_>) {}
    fn record_follows_from(&self, _: &Id, _: &Id) {}
    fn enter(&self, _: &Id) {}
    fn exit(&self, _: &Id) {}
}

#[tokio::test]
async fn forum_views_stay_within_constant_query_budgets() {
    INIT_DRIVERS.call_once(install_default_drivers);
    let count = Arc::new(AtomicUsize::new(0));
    let _guard = tracing::subscriber::set_default(StatementCounter(Arc::clone(&count)));

    let pool = AnyPoolOptions::new()
        .max_connections(1)
        .connect("sqlite::memory:")
        .await
        .unwrap();
    install_sqlite_schema(&pool, "wp_").await.unwrap();

    raw_query("INSERT INTO wp_terms (term_id, name, slug) VALUES (5, 'Public', 'public')")
        .execute(&pool)
        .await
        .unwrap();
    raw_query("INSERT INTO wp_term_taxonomy (term_taxonomy_id, term_id, taxonomy) VALUES (5, 5, 'asgarosforum-category')")
        .execute(&pool)
        .await
        .unwrap();

    // Seed 10 users, 6 forums, 15 topics, 20 posts in topic 1 + reactions on every post
    for u in 1..=10_i64 {
        raw_query("INSERT INTO wp_users (ID, user_login, user_nicename, user_email, display_name) VALUES (?, ?, ?, ?, ?)")
            .bind(u)
            .bind(format!("user{u}"))
            .bind(format!("user{u}"))
            .bind(format!("u{u}@example.edu"))
            .bind(format!("User {u}"))
            .execute(&pool)
            .await
            .unwrap();
    }
    for f in 1..=6_i64 {
        raw_query("INSERT INTO wp_forum_forums (id, name, slug, parent_id, parent_forum, sort, forum_status) VALUES (?, ?, ?, 5, 0, ?, 'normal')")
            .bind(f)
            .bind(format!("Forum {f}"))
            .bind(format!("forum-{f}"))
            .bind(f)
            .execute(&pool)
            .await
            .unwrap();
    }
    let mut pid = 1_i64;
    for t in 1..=15_i64 {
        raw_query("INSERT INTO wp_forum_topics (id, parent_id, views, name, slug, author_id, sticky, closed, approved) VALUES (?, 1, 10, ?, ?, ?, 0, 0, 1)")
            .bind(t)
            .bind(format!("Topic {t}"))
            .bind(format!("topic-{t}"))
            .bind((t % 10) + 1)
            .execute(&pool)
            .await
            .unwrap();
        let posts_here = if t == 1 { 20 } else { 2 };
        for j in 0..posts_here {
            let author = ((t + j) % 10) + 1;
            raw_query("INSERT INTO wp_forum_posts (id, text, parent_id, date, date_edit, author_id, author_edit, uploads, forum_id) VALUES (?, 'Body text', ?, '2026-12-07 12:00:00', '1000-01-01 00:00:00', ?, 0, '', 1)")
                .bind(pid)
                .bind(t)
                .bind(author)
                .execute(&pool)
                .await
                .unwrap();
            raw_query("INSERT INTO wp_forum_reactions (post_id, user_id, reaction, author_id, datestamp) VALUES (?, 1, 'up', ?, '2026-12-07 12:00:00')")
                .bind(pid)
                .bind(author)
                .execute(&pool)
                .await
                .unwrap();
            pid += 1;
        }
    }

    let state = AppState::for_tests(Db::new(pool.clone(), "wp_", false));
    let router = app(state.clone());
    // Warm snapshot + user cache once
    let now = chrono::Utc::now().timestamp();
    let cookie = format!(
        "apda_sso={}",
        mint_sso_cookie(
            TEST_SSO_SECRET,
            &SsoClaims {
                v: 1,
                uid: 1,
                login: "user1".into(),
                email: "u1@example.edu".into(),
                first: String::new(),
                last: String::new(),
                roles: vec![],
                sid: "qb-sid".into(),
                iat: now - 10,
                exp: now + 3600,
            },
        )
    );
    let _ = router
        .clone()
        .oneshot(
            Request::get("/forum/")
                .header(header::COOKIE, &cookie)
                .body(Body::empty())
                .unwrap(),
        )
        .await
        .unwrap();

    // Warm overview hits moka cache: 0 SQL statements!
    pool.acquire().await.unwrap().ping().await.unwrap();
    let before = count.load(Ordering::Relaxed);
    let resp = router
        .clone()
        .oneshot(
            Request::get("/forum/")
                .header(header::COOKIE, &cookie)
                .body(Body::empty())
                .unwrap(),
        )
        .await
        .unwrap();
    assert_eq!(resp.status(), StatusCode::OK);
    pool.acquire().await.unwrap().ping().await.unwrap();
    let warm_overview_sql = count.load(Ordering::Relaxed) - before;
    assert_eq!(
        warm_overview_sql, 0,
        "warm overview should issue 0 SQL queries"
    );

    // Cold overview (cache cleared): O(1) <= 8 queries across 6 forums & 15 topics
    state.invalidate_read_caches().await;
    pool.acquire().await.unwrap().ping().await.unwrap();
    let before = count.load(Ordering::Relaxed);
    let resp = router
        .clone()
        .oneshot(
            Request::get("/forum/")
                .header(header::COOKIE, &cookie)
                .body(Body::empty())
                .unwrap(),
        )
        .await
        .unwrap();
    assert_eq!(resp.status(), StatusCode::OK);
    pool.acquire().await.unwrap().ping().await.unwrap();
    let cold_overview_sql = count.load(Ordering::Relaxed) - before;
    assert!(
        cold_overview_sql <= 8,
        "cold overview used {cold_overview_sql} SQL queries (budget: <= 8)"
    );

    // Cold topic view with 20 posts, 10 distinct authors, and 20 reactions: O(1) <= 12 queries!
    pool.acquire().await.unwrap().ping().await.unwrap();
    let before = count.load(Ordering::Relaxed);
    let resp = router
        .clone()
        .oneshot(
            Request::get("/forum/topic/topic-1/")
                .header(header::COOKIE, &cookie)
                .body(Body::empty())
                .unwrap(),
        )
        .await
        .unwrap();
    assert_eq!(resp.status(), StatusCode::OK);
    pool.acquire().await.unwrap().ping().await.unwrap();
    let topic_sql = count.load(Ordering::Relaxed) - before;
    assert!(
        topic_sql <= 12,
        "20-post topic view used {topic_sql} SQL queries (budget: <= 12, zero N+1)"
    );
}
