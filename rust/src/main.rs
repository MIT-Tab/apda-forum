use std::{
    env,
    net::SocketAddr,
    path::{Path, PathBuf},
    time::Duration,
};

use apda_forum::{AppState, COMMAND_HELP, app, db::Db, environment::RuntimeConfig};
use sqlx::any::{AnyPoolOptions, install_default_drivers};
use tokio::net::TcpListener;

fn release_root() -> std::io::Result<Option<PathBuf>> {
    if let Some(path) = env::var_os("FORUM_RUST_RELEASE_ROOT") {
        return PathBuf::from(path).canonicalize().map(Some);
    }
    let executable = env::current_exe()?.canonicalize()?;
    Ok(executable.parent().map(Path::to_path_buf))
}

fn install_tls_provider() -> Result<(), &'static str> {
    rustls::crypto::aws_lc_rs::default_provider()
        .install_default()
        .map_err(|_| "The TLS provider was already configured.")
}

fn main() -> Result<(), Box<dyn std::error::Error>> {
    let _ = install_tls_provider();
    tokio::runtime::Builder::new_multi_thread()
        .enable_all()
        .build()?
        .block_on(run())
}

async fn run() -> Result<(), Box<dyn std::error::Error>> {
    let mut args = env::args().skip(1);
    let command = args.next().unwrap_or_else(|| "serve".to_owned());
    let rest: Vec<String> = args.collect();

    if matches!(command.as_str(), "--help" | "-h" | "help") {
        print!("{COMMAND_HELP}");
        return Ok(());
    }
    if command == "verify-release" {
        if !rest.is_empty() {
            return Err("Usage: apda-forum verify-release".into());
        }
        let root = release_root()?.ok_or("Could not locate release root")?;
        return apda_forum::verify_release(&root);
    }

    install_default_drivers();
    let cfg = RuntimeConfig::load()?;
    let is_mysql = cfg.database_url.starts_with("mysql://");
    let pool = AnyPoolOptions::new()
        .max_connections(16)
        .min_connections(2)
        .acquire_timeout(Duration::from_secs(5))
        .connect(&cfg.database_url)
        .await?;

    if command == "health" {
        let one: i64 = sqlx::query_scalar("SELECT 1").fetch_one(&pool).await?;
        if one != 1 {
            return Err("Database health check failed".into());
        }
        println!("ok");
        return Ok(());
    }
    if command != "serve" {
        return Err(format!("Unknown command: {command}\n{COMMAND_HELP}").into());
    }

    let db = Db::new(pool, cfg.table_prefix.clone(), is_mysql);
    let state = AppState::from_config(db, &cfg);
    // Warm up site snapshot on boot so the very first user request is instant.
    let _ = state.site_snapshot().await;

    let addr: SocketAddr = cfg.bind.parse()?;
    let listener = TcpListener::bind(addr).await?;
    eprintln!("apda-forum listening on http://{addr}");

    let router = app(state);
    axum::serve(listener, router)
        .with_graceful_shutdown(shutdown_signal())
        .await?;
    Ok(())
}

async fn shutdown_signal() {
    let ctrl_c = async {
        let _ = tokio::signal::ctrl_c().await;
    };
    #[cfg(unix)]
    let terminate = async {
        if let Ok(mut sig) =
            tokio::signal::unix::signal(tokio::signal::unix::SignalKind::terminate())
        {
            sig.recv().await;
        }
    };
    #[cfg(not(unix))]
    let terminate = std::future::pending::<()>();
    tokio::select! {
        _ = ctrl_c => {},
        _ = terminate => {},
    }
}
