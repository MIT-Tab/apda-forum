//! Environment and WordPress configuration loading.
//!
//! Supports both explicit environment variables (`DATABASE_URL`, `WP_TABLE_PREFIX`,
//! `WP_LOGGED_IN_KEY`, `WP_LOGGED_IN_SALT`, `APDA_SSO_SECRET`) and direct read-only
//! parsing of WordPress's `wp-config.php` + `/etc/default/apda-sso` so operators
//! never duplicate database credentials or auth salts.

use std::{
    collections::HashMap,
    env, fs,
    path::{Path, PathBuf},
};

use regex::Regex;

#[derive(Debug, Clone)]
pub struct RuntimeConfig {
    pub bind: String,
    pub database_url: String,
    pub table_prefix: String,
    pub site_url: String,
    pub wp_root: Option<PathBuf>,
    pub wp_logged_in_key: String,
    pub wp_logged_in_salt: String,
    pub wp_nonce_key: String,
    pub wp_nonce_salt: String,
    pub sso_secret: Option<Vec<u8>>,
    pub sso_cookie_domain: Option<String>,
    pub results_profile_token: Option<String>,
    pub results_profile_endpoint: String,
    pub csrf_secret: Vec<u8>,
    /// Signed WordPress callback that sends Asgaros mail for Rust-created content.
    pub notify_endpoint: Option<String>,
}

#[derive(Default)]
struct WpConfigValues {
    defines: HashMap<String, String>,
    table_prefix: Option<String>,
}

fn parse_wp_config(source: &str) -> WpConfigValues {
    let mut out = WpConfigValues::default();
    let define_single =
        Regex::new(r#"define\s*\(\s*['"]([A-Z0-9_]+)['"]\s*,\s*'((?:\\.|[^'\\])*)'\s*\)"#).unwrap();
    let define_double =
        Regex::new(r#"define\s*\(\s*['"]([A-Z0-9_]+)['"]\s*,\s*"((?:\\.|[^"\\])*)"\s*\)"#).unwrap();
    for cap in define_single.captures_iter(source) {
        out.defines
            .insert(cap[1].to_owned(), unescape_php_str(&cap[2], '\''));
    }
    for cap in define_double.captures_iter(source) {
        out.defines
            .insert(cap[1].to_owned(), unescape_php_str(&cap[2], '"'));
    }
    let prefix_re = Regex::new(r#"\$table_prefix\s*=\s*['"]([A-Za-z0-9_]+)['"]\s*;"#).unwrap();
    if let Some(cap) = prefix_re.captures(source) {
        out.table_prefix = Some(cap[1].to_owned());
    }
    out
}

fn unescape_php_str(raw: &str, quote: char) -> String {
    let mut out = String::with_capacity(raw.len());
    let mut chars = raw.chars();
    while let Some(ch) = chars.next() {
        if ch == '\\'
            && let Some(next) = chars.next()
        {
            if next == quote || next == '\\' {
                out.push(next);
            } else {
                out.push('\\');
                out.push(next);
            }
        } else {
            out.push(ch);
        }
    }
    out
}

fn build_mysql_url_from_wp(cfg: &WpConfigValues) -> Option<String> {
    let db_name = cfg.defines.get("DB_NAME")?;
    let db_user = cfg.defines.get("DB_USER")?;
    let db_pass = cfg.defines.get("DB_PASSWORD")?;
    let db_host_raw = cfg
        .defines
        .get("DB_HOST")
        .map(String::as_str)
        .unwrap_or("127.0.0.1");
    let host = if db_host_raw.eq_ignore_ascii_case("localhost") {
        "127.0.0.1"
    } else {
        db_host_raw
    };
    let user_enc =
        percent_encoding::utf8_percent_encode(db_user, percent_encoding::NON_ALPHANUMERIC);
    let pass_enc =
        percent_encoding::utf8_percent_encode(db_pass, percent_encoding::NON_ALPHANUMERIC);
    Some(format!("mysql://{user_enc}:{pass_enc}@{host}/{db_name}"))
}

/// Read key=value pairs from an env file without mutating process env (since unsafe_code = "forbid").
pub fn read_env_file(path: &Path) -> HashMap<String, String> {
    let mut map = HashMap::new();
    let Ok(iter) = dotenvy::from_path_iter(path) else {
        return map;
    };
    for (k, v) in iter.flatten() {
        map.insert(k, v);
    }
    map
}

impl RuntimeConfig {
    /// Load from env + optional `.env` / `/etc/default/apda-sso` without calling `env::set_var`.
    pub fn load() -> Result<Self, Box<dyn std::error::Error>> {
        let mut file_vars = HashMap::new();
        if let Some(p) = env::var_os("DOT_ENV_FILE") {
            file_vars.extend(read_env_file(Path::new(&p)));
        }
        let sso_path = env::var_os("APDA_SSO_ENV_FILE")
            .map(PathBuf::from)
            .unwrap_or_else(|| PathBuf::from("/etc/default/apda-sso"));
        if sso_path.is_file() {
            file_vars.extend(read_env_file(&sso_path));
        }

        let get = |k: &str| -> Option<String> {
            env::var(k)
                .ok()
                .filter(|v| !v.trim().is_empty())
                .or_else(|| file_vars.get(k).cloned().filter(|v| !v.trim().is_empty()))
        };

        let wp_root = get("WP_ROOT").map(PathBuf::from).filter(|p| p.is_dir());
        let wp_config_path = get("WP_CONFIG_PATH")
            .map(PathBuf::from)
            .or_else(|| wp_root.as_ref().map(|r| r.join("wp-config.php")));

        let wp_cfg = match wp_config_path.as_deref() {
            Some(path) if path.is_file() => parse_wp_config(&fs::read_to_string(path)?),
            _ => WpConfigValues::default(),
        };

        let table_prefix = get("WP_TABLE_PREFIX")
            .or(wp_cfg.table_prefix.clone())
            .unwrap_or_else(|| "wp_".to_owned());

        let database_url = match get("DATABASE_URL") {
            Some(v) => v,
            None => build_mysql_url_from_wp(&wp_cfg)
                .ok_or("DATABASE_URL is not set and wp-config.php DB_* constants were not found")?,
        };

        let bind = get("FORUM_RUST_BIND").unwrap_or_else(|| "127.0.0.1:9093".to_owned());
        let site_url = get("WP_SITE_URL")
            .unwrap_or_else(|| "https://apda.online".to_owned())
            .trim_end_matches('/')
            .to_owned();

        let wp_logged_in_key = get("WP_LOGGED_IN_KEY")
            .or_else(|| wp_cfg.defines.get("LOGGED_IN_KEY").cloned())
            .unwrap_or_default();
        let wp_logged_in_salt = get("WP_LOGGED_IN_SALT")
            .or_else(|| wp_cfg.defines.get("LOGGED_IN_SALT").cloned())
            .unwrap_or_default();
        let wp_nonce_key = get("WP_NONCE_KEY")
            .or_else(|| wp_cfg.defines.get("NONCE_KEY").cloned())
            .unwrap_or_default();
        let wp_nonce_salt = get("WP_NONCE_SALT")
            .or_else(|| wp_cfg.defines.get("NONCE_SALT").cloned())
            .unwrap_or_default();

        let sso_secret = get("APDA_SSO_SECRET")
            .map(|s| s.trim().to_owned())
            .filter(|s| s.len() >= 32)
            .map(String::into_bytes);

        let sso_cookie_domain =
            get("APDA_SSO_COOKIE_DOMAIN").or_else(|| Some(".apda.online".to_owned()));

        let mut results_profile_token = get("APDA_RESULTS_PROFILE_TOKEN")
            .or_else(|| wp_cfg.defines.get("APDA_RESULTS_PROFILE_TOKEN").cloned());

        if results_profile_token.is_none()
            && let Some(root) = wp_root.as_deref()
        {
            let results_mu = root.join("wp-content/mu-plugins/apda-results-config.php");
            if results_mu.is_file()
                && let Ok(text) = fs::read_to_string(&results_mu)
            {
                let parsed = parse_wp_config(&text);
                results_profile_token = parsed.defines.get("APDA_RESULTS_PROFILE_TOKEN").cloned();
            }
        }

        let results_profile_endpoint = get("APDA_RESULTS_PROFILE_ENDPOINT").unwrap_or_else(|| {
            "https://results.apda.online/api/private/forum-profiles/".to_owned()
        });

        let csrf_secret = get("FORUM_CSRF_SECRET")
            .filter(|s| s.len() >= 16)
            .map(String::into_bytes)
            .or_else(|| {
                let combined = format!("{wp_nonce_key}{wp_nonce_salt}{wp_logged_in_key}");
                (!combined.is_empty()).then_some(combined.into_bytes())
            })
            .or_else(|| sso_secret.clone())
            .unwrap_or_else(|| b"apda-forum-local-dev-csrf-secret".to_vec());

        // Default to the public site; `FORUM_NOTIFY_URL=off` disables the callback.
        let notify_endpoint = match get("FORUM_NOTIFY_URL") {
            Some(v) if v.trim().eq_ignore_ascii_case("off") => None,
            Some(v) => Some(v.trim().to_owned()),
            None => Some(format!("{site_url}/wp-json/asgaros-forum/v1/rust-notify")),
        };

        Ok(Self {
            bind,
            database_url,
            table_prefix,
            site_url,
            wp_root,
            wp_logged_in_key,
            wp_logged_in_salt,
            wp_nonce_key,
            wp_nonce_salt,
            sso_secret,
            sso_cookie_domain,
            results_profile_token,
            results_profile_endpoint,
            csrf_secret,
            notify_endpoint,
        })
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parses_wp_config_constants_and_prefix() {
        let sample = r#"<?php
define( 'DB_NAME', 'apda_wp' );
define( 'DB_USER', 'wpuser' );
define( "DB_PASSWORD", "p@ss:word/1" );
define( 'DB_HOST', 'localhost' );
define( 'LOGGED_IN_KEY', 'key\'with\'quotes' );
$table_prefix = 'wp_';
"#;
        let parsed = parse_wp_config(sample);
        assert_eq!(parsed.table_prefix.as_deref(), Some("wp_"));
        assert_eq!(
            parsed.defines.get("DB_NAME").map(String::as_str),
            Some("apda_wp")
        );
        assert_eq!(
            parsed.defines.get("LOGGED_IN_KEY").map(String::as_str),
            Some("key'with'quotes")
        );
        let url = build_mysql_url_from_wp(&parsed).unwrap();
        assert!(url.starts_with("mysql://wpuser:p%40ss%3Aword%2F1@127.0.0.1/apda_wp"));
    }
}
