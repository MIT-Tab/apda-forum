pub mod auth;
pub mod content;
pub mod db;
pub mod environment;
pub mod forum_reads;
pub mod forum_writes;
pub mod notify;
pub mod options;
pub mod permissions;
pub mod php_serialize;
pub mod reactions;
mod read_markers;
pub mod results_profile;
pub mod web;

use std::{
    path::{Path, PathBuf},
    sync::Arc,
    time::Duration,
};

use axum::Router;
use moka::future::Cache;

use crate::{
    auth::AuthService,
    db::Db,
    environment::RuntimeConfig,
    forum_reads::{ForumViewData, MembersData, OverviewData},
    notify::WpNotifier,
    options::SiteSnapshot,
    results_profile::ResultsProfileClient,
};

pub const COMMAND_HELP: &str = "\
APDA Forum Rust service

Usage:
  apda-forum [serve]          Start the HTTP server (default: 127.0.0.1:9093)
  apda-forum verify-release   Verify release artifacts and templates
  apda-forum health           Check database connectivity and exit
  apda-forum --help           Show this message
";

#[derive(Clone)]
pub struct AppState {
    pub db: Db,
    pub site_url: String,
    pub wp_root: Option<PathBuf>,
    pub auth: Arc<AuthService>,
    pub results_profiles: Arc<ResultsProfileClient>,
    pub notifier: Arc<WpNotifier>,
    pub snapshot_cache: Cache<&'static str, SiteSnapshot>,
    pub overview_cache: Cache<String, OverviewData>,
    pub forum_cache: Cache<String, Option<ForumViewData>>,
    pub members_cache: Cache<String, MembersData>,
    readers: read_markers::ReaderCache,
    pub count_views_async: bool,
}

impl AppState {
    pub fn from_config(db: Db, cfg: &RuntimeConfig) -> Self {
        Self {
            db,
            site_url: cfg.site_url.clone(),
            wp_root: cfg.wp_root.clone(),
            auth: Arc::new(AuthService::new(
                cfg.wp_logged_in_key.clone(),
                cfg.wp_logged_in_salt.clone(),
                cfg.sso_secret.clone(),
                cfg.csrf_secret.clone(),
            )),
            results_profiles: Arc::new(ResultsProfileClient::new(
                cfg.results_profile_token.clone(),
                cfg.results_profile_endpoint.clone(),
            )),
            notifier: Arc::new(WpNotifier::new(
                cfg.notify_endpoint.clone(),
                cfg.sso_secret.clone(),
            )),
            snapshot_cache: Cache::builder()
                .max_capacity(4)
                .time_to_live(Duration::from_secs(60))
                .build(),
            overview_cache: Cache::builder()
                .max_capacity(128)
                .time_to_live(Duration::from_secs(30))
                .build(),
            forum_cache: Cache::builder()
                .max_capacity(512)
                .time_to_live(Duration::from_secs(30))
                .build(),
            members_cache: Cache::builder()
                .max_capacity(64)
                .time_to_live(Duration::from_secs(60))
                .build(),
            readers: Default::default(),
            count_views_async: true,
        }
    }

    pub fn for_tests(db: Db) -> Self {
        Self {
            db,
            site_url: "https://apda.online".to_owned(),
            wp_root: None,
            auth: Arc::new(AuthService::new(
                "test-logged-in-key".to_owned(),
                "test-logged-in-salt".to_owned(),
                Some(b"0123456789abcdef0123456789abcdef".to_vec()),
                b"test-csrf-secret-0123456789abcdef".to_vec(),
            )),
            results_profiles: Arc::new(ResultsProfileClient::new(
                None,
                "https://results.apda.online/api/private/forum-profiles/".to_owned(),
            )),
            notifier: Arc::new(WpNotifier::new(None, None)),
            snapshot_cache: Cache::builder()
                .max_capacity(4)
                .time_to_live(Duration::from_secs(60))
                .build(),
            overview_cache: Cache::builder()
                .max_capacity(128)
                .time_to_live(Duration::from_secs(30))
                .build(),
            forum_cache: Cache::builder()
                .max_capacity(512)
                .time_to_live(Duration::from_secs(30))
                .build(),
            members_cache: Cache::builder()
                .max_capacity(64)
                .time_to_live(Duration::from_secs(60))
                .build(),
            readers: Default::default(),
            count_views_async: false,
        }
    }

    pub async fn site_snapshot(&self) -> Result<SiteSnapshot, sqlx::Error> {
        if let Some(hit) = self.snapshot_cache.get(&"site").await {
            return Ok(hit);
        }
        let loaded = options::load_site_snapshot(&self.db, &self.site_url).await?;
        self.snapshot_cache.insert("site", loaded.clone()).await;
        Ok(loaded)
    }

    pub async fn invalidate_read_caches(&self) {
        self.overview_cache.invalidate_all();
        self.forum_cache.invalidate_all();
    }
}

pub fn app(state: AppState) -> Router {
    web::router(state)
}

/// Verify that a staged release directory has a valid executable and revision marker.
pub fn verify_release(root: &Path) -> Result<(), Box<dyn std::error::Error>> {
    let bin = root.join("apda-forum");
    if !bin.is_file() {
        return Err("Missing apda-forum executable in release directory".into());
    }
    let rev = root.join("revision");
    if rev.is_file() {
        let text = std::fs::read_to_string(&rev)?;
        let trimmed = text.trim();
        if trimmed.len() != 40 || !trimmed.bytes().all(|b| b.is_ascii_hexdigit()) {
            return Err("Invalid revision marker in release directory".into());
        }
    }
    Ok(())
}
