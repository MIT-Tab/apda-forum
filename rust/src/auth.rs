//! WordPress cookie verification + APDA Unified `.apda.online` SSO + CSRF signing.
//!
//! Supports BOTH:
//! 1. Native WordPress `wordpress_logged_in_<md5(siteurl)>` cookies (exact `wp_validate_auth_cookie()`
//!    verification with `LOGGED_IN_KEY . LOGGED_IN_SALT`, `user_pass` fragment, and `session_tokens`
//!    SHA-256 verifier check).
//! 2. Shared `.apda.online` `apda_sso` HMAC-SHA256 cookies (matching `black-rod/rust/src/sso.rs`
//!    and `scripts/deploy/apda-sso.php`).

use std::time::Duration;

use axum::http::{HeaderMap, header};
use base64::{Engine, engine::general_purpose::URL_SAFE_NO_PAD};
use chrono::Utc;
use md5::{Digest, Md5};
use moka::future::Cache;
use ring::{digest, hmac};
use serde::{Deserialize, Serialize};
use sqlx::Row;
use subtle::ConstantTimeEq;

use crate::{
    db::Db,
    php_serialize::{self, PhpValue},
};

pub const SSO_COOKIE_NAME: &str = "apda_sso";

#[derive(Debug, Clone, Serialize)]
pub struct CurrentUser {
    pub id: i64,
    pub login: String,
    pub nicename: String,
    pub display_name: String,
    pub email: String,
    pub wp_roles: Vec<String>,
    pub forum_role: String,
    pub usergroup_ids: Vec<i64>,
    pub is_site_admin: bool,
    pub is_forum_admin: bool,
    pub is_moderator: bool,
    pub is_banned: bool,
    pub can_edit_posts: bool,
    pub session_key: String,
    pub initial: String,
}

impl CurrentUser {
    pub fn avatar_url(&self, size: u32) -> String {
        gravatar_url(&self.email, size)
    }

    pub fn role_badge(&self) -> &'static str {
        if self.is_banned {
            "Banned"
        } else if self.is_site_admin {
            "Administrator"
        } else if self.is_forum_admin {
            "Forum Administrator"
        } else if self.is_moderator {
            "Moderator"
        } else {
            "Member"
        }
    }
}

pub fn gravatar_url(email: &str, size: u32) -> String {
    let normalized = email.trim().to_ascii_lowercase();
    let hash = hex::encode(Md5::digest(normalized.as_bytes()));
    format!("https://secure.gravatar.com/avatar/{hash}?s={size}&d=mp&r=g")
}

#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct SsoClaims {
    pub v: u8,
    pub uid: i64,
    #[serde(default)]
    pub login: String,
    #[serde(default)]
    pub email: String,
    #[serde(default)]
    pub first: String,
    #[serde(default)]
    pub last: String,
    #[serde(default)]
    pub roles: Vec<String>,
    #[serde(default)]
    pub sid: String,
    #[serde(default)]
    pub iat: i64,
    pub exp: i64,
}

pub struct AuthService {
    wp_logged_in_salt: String,
    sso_secret: Option<Vec<u8>>,
    csrf_secret: Vec<u8>,
    revoked_sids: Cache<String, ()>,
    user_cache: Cache<String, Option<CurrentUser>>,
}

impl AuthService {
    pub fn new(
        wp_logged_in_key: String,
        wp_logged_in_salt: String,
        sso_secret: Option<Vec<u8>>,
        csrf_secret: Vec<u8>,
    ) -> Self {
        Self {
            wp_logged_in_salt: format!("{wp_logged_in_key}{wp_logged_in_salt}"),
            sso_secret,
            csrf_secret,
            revoked_sids: Cache::builder()
                .max_capacity(10_000)
                .time_to_live(Duration::from_secs(14 * 86_400))
                .build(),
            user_cache: Cache::builder()
                .max_capacity(4_096)
                .time_to_live(Duration::from_secs(30))
                .build(),
        }
    }

    pub async fn invalidate_all_users(&self) {
        self.user_cache.invalidate_all();
    }

    pub async fn revoke_sid(&self, sid: &str) {
        if !sid.is_empty() {
            self.revoked_sids.insert(sid.to_owned(), ()).await;
            self.user_cache.invalidate_all();
        }
    }

    pub fn verify_revoke_sig(&self, ts: i64, sid: &str, sig_hex: &str, now: i64) -> bool {
        let Some(secret) = self.sso_secret.as_deref() else {
            return false;
        };
        if sid.is_empty() || (now - ts).abs() > 180 {
            return false;
        }
        let Ok(sig_bytes) = hex::decode(sig_hex) else {
            return false;
        };
        let key = hmac::Key::new(hmac::HMAC_SHA256, secret);
        let msg = format!("revoke|{ts}|{sid}");
        hmac::verify(&key, msg.as_bytes(), &sig_bytes).is_ok()
    }

    pub fn csrf_token(&self, user: Option<&CurrentUser>, action: &str) -> String {
        let uid = user.map_or(0, |u| u.id);
        let sk = user.map_or("anon", |u| u.session_key.as_str());
        let bucket = Utc::now().timestamp() / 43_200; // 12h window
        sign_csrf(&self.csrf_secret, uid, sk, action, bucket)
    }

    pub fn verify_csrf(&self, user: Option<&CurrentUser>, action: &str, token: &str) -> bool {
        if token.len() != 64 {
            return false;
        }
        let uid = user.map_or(0, |u| u.id);
        let sk = user.map_or("anon", |u| u.session_key.as_str());
        let bucket = Utc::now().timestamp() / 43_200;
        let cur = sign_csrf(&self.csrf_secret, uid, sk, action, bucket);
        let prev = sign_csrf(&self.csrf_secret, uid, sk, action, bucket - 1);
        bool::from(token.as_bytes().ct_eq(cur.as_bytes()))
            || bool::from(token.as_bytes().ct_eq(prev.as_bytes()))
    }

    pub fn logout_url(&self, site_url: &str, return_to: &str) -> String {
        if let Some(secret) = self.sso_secret.as_deref() {
            let ts = Utc::now().timestamp();
            let key = hmac::Key::new(hmac::HMAC_SHA256, secret);
            let msg = format!("logout|{ts}|{return_to}");
            let sig = hex::encode(hmac::sign(&key, msg.as_bytes()).as_ref());
            let q = url::form_urlencoded::Serializer::new(String::new())
                .append_pair("apda_sso", "logout")
                .append_pair("ts", &ts.to_string())
                .append_pair("sig", &sig)
                .append_pair("redirect_to", return_to)
                .finish();
            return format!("{site_url}/?{q}");
        }
        let q = url::form_urlencoded::Serializer::new(String::new())
            .append_pair("action", "logout")
            .append_pair("redirect_to", return_to)
            .finish();
        format!("{site_url}/wp-login.php?{q}")
    }

    /// Resolve the authenticated WordPress user from request cookies.
    pub async fn resolve_user(
        &self,
        db: &Db,
        headers: &HeaderMap,
        site_url: &str,
    ) -> Result<Option<CurrentUser>, sqlx::Error> {
        let mut wp_cookie: Option<String> = None;
        let mut sso_cookie: Option<String> = None;

        let expected_wp_cookie = format!(
            "wordpress_logged_in_{}",
            hex::encode(Md5::digest(site_url.as_bytes()))
        );

        for hdr in headers.get_all(header::COOKIE) {
            let Ok(raw) = hdr.to_str() else {
                continue;
            };
            for part in raw.split(';') {
                let Some((name, val)) = part.trim().split_once('=') else {
                    continue;
                };
                if name == SSO_COOKIE_NAME && !val.is_empty() {
                    sso_cookie = Some(val.to_owned());
                } else if (name == expected_wp_cookie || name.starts_with("wordpress_logged_in_"))
                    && !val.is_empty()
                    && wp_cookie.is_none()
                {
                    let decoded = percent_encoding::percent_decode_str(val)
                        .decode_utf8_lossy()
                        .into_owned();
                    wp_cookie = Some(decoded);
                }
            }
        }

        let now = Utc::now().timestamp();

        // 1. Try signed `apda_sso` cookie first when APDA_SSO_SECRET is configured.
        if let (Some(secret), Some(raw_sso)) = (self.sso_secret.as_deref(), sso_cookie.as_deref())
            && let Some(claims) = verify_sso_cookie(secret, raw_sso, now)
            && !self.is_revoked(&claims.sid)
        {
            let cache_key = format!("sso:{}:{}", claims.uid, claims.sid);
            if let Some(hit) = self.user_cache.get(&cache_key).await {
                return Ok(hit);
            }
            let loaded = load_user_by_id(db, claims.uid, &claims.sid).await?;
            self.user_cache.insert(cache_key, loaded.clone()).await;
            return Ok(loaded);
        }

        // 2. Fallback / native WordPress `wordpress_logged_in_*` verification.
        if let Some(raw_wp) = wp_cookie.as_deref()
            && !self.wp_logged_in_salt.is_empty()
            && let Some(parsed) = parse_wp_logged_in_cookie(raw_wp)
            && parsed.expiration > now
        {
            let cache_key = format!(
                "wp:{}:{}:{}",
                parsed.username,
                parsed.expiration,
                &parsed.hmac[..parsed.hmac.len().min(16)]
            );
            if let Some(hit) = self.user_cache.get(&cache_key).await {
                return Ok(hit);
            }
            let verified =
                verify_wp_logged_in_cookie(db, &parsed, &self.wp_logged_in_salt, now).await?;
            self.user_cache.insert(cache_key, verified.clone()).await;
            return Ok(verified);
        }

        Ok(None)
    }

    fn is_revoked(&self, sid: &str) -> bool {
        !sid.is_empty() && self.revoked_sids.contains_key(sid)
    }
}

fn sign_csrf(secret: &[u8], uid: i64, session_key: &str, action: &str, bucket: i64) -> String {
    let key = hmac::Key::new(hmac::HMAC_SHA256, secret);
    let msg = format!("csrf|{uid}|{session_key}|{action}|{bucket}");
    hex::encode(hmac::sign(&key, msg.as_bytes()).as_ref())
}

pub fn mint_sso_cookie(secret: &[u8], claims: &SsoClaims) -> String {
    let json = serde_json::to_vec(claims).unwrap_or_default();
    let payload_b64 = URL_SAFE_NO_PAD.encode(json);
    let key = hmac::Key::new(hmac::HMAC_SHA256, secret);
    let sig = hmac::sign(&key, payload_b64.as_bytes());
    let sig_b64 = URL_SAFE_NO_PAD.encode(sig.as_ref());
    format!("{payload_b64}.{sig_b64}")
}

pub fn verify_sso_cookie(secret: &[u8], raw: &str, now: i64) -> Option<SsoClaims> {
    let (payload_b64, sig_b64) = raw.split_once('.')?;
    let sig = URL_SAFE_NO_PAD.decode(sig_b64).ok()?;
    let key = hmac::Key::new(hmac::HMAC_SHA256, secret);
    hmac::verify(&key, payload_b64.as_bytes(), &sig).ok()?;
    let payload = URL_SAFE_NO_PAD.decode(payload_b64).ok()?;
    let claims: SsoClaims = serde_json::from_slice(&payload).ok()?;
    if claims.v != 1 || claims.uid <= 0 || claims.exp <= now {
        return None;
    }
    Some(claims)
}

struct WpCookieParts<'a> {
    username: &'a str,
    expiration: i64,
    token: &'a str,
    hmac: &'a str,
}

fn parse_wp_logged_in_cookie(raw: &str) -> Option<WpCookieParts<'_>> {
    let mut parts = raw.split('|');
    let username = parts.next()?;
    let exp_str = parts.next()?;
    let token = parts.next()?;
    let hmac = parts.next()?;
    if parts.next().is_some() || username.is_empty() || token.is_empty() || hmac.is_empty() {
        return None;
    }
    let expiration = exp_str.parse::<i64>().ok()?;
    Some(WpCookieParts {
        username,
        expiration,
        token,
        hmac,
    })
}

/// Pure-Rust HMAC-MD5 (RFC 2104) matching PHP `hash_hmac('md5', $data, $key)` used by WordPress `wp_hash()`.
pub fn hmac_md5_hex(key: &[u8], data: &[u8]) -> String {
    let mut key_block = [0u8; 64];
    if key.len() > 64 {
        let hashed = Md5::digest(key);
        key_block[..16].copy_from_slice(&hashed);
    } else {
        key_block[..key.len()].copy_from_slice(key);
    }
    let mut ipad = [0x36u8; 64];
    let mut opad = [0x5cu8; 64];
    for i in 0..64 {
        ipad[i] ^= key_block[i];
        opad[i] ^= key_block[i];
    }
    let mut inner = Md5::new();
    inner.update(ipad);
    inner.update(data);
    let inner_hash = inner.finalize();

    let mut outer = Md5::new();
    outer.update(opad);
    outer.update(inner_hash);
    hex::encode(outer.finalize())
}

/// Compute the exact WordPress `wp_generate_auth_cookie()` HMAC-SHA256 value.
pub fn compute_wp_auth_hmac(
    username: &str,
    pass_frag: &str,
    expiration: i64,
    token: &str,
    logged_in_salt: &str,
) -> String {
    let wp_hash_input = format!("{username}|{pass_frag}|{expiration}|{token}");
    let key_hex = hmac_md5_hex(logged_in_salt.as_bytes(), wp_hash_input.as_bytes());
    let signing_key = hmac::Key::new(hmac::HMAC_SHA256, key_hex.as_bytes());
    let msg = format!("{username}|{expiration}|{token}");
    hex::encode(hmac::sign(&signing_key, msg.as_bytes()).as_ref())
}

/// Matches WordPress 6.8+ `wp_generate_auth_cookie()` / `wp_validate_auth_cookie()` `$pass_frag`:
/// - `$P$` (phpass) and `$2y$` (vanilla bcrypt): `substr($user_pass, 8, 4)`
/// - Everything else (including WordPress 6.8 `$wp$2y$...`): `substr($user_pass, -4)`
pub fn wp_pass_frag(user_pass: &str) -> &str {
    if user_pass.starts_with("$P$") || user_pass.starts_with("$2y$") {
        let start = 8.min(user_pass.len());
        let end = 12.min(user_pass.len());
        user_pass.get(start..end).unwrap_or("")
    } else {
        let start = user_pass.len().saturating_sub(4);
        user_pass.get(start..).unwrap_or("")
    }
}

async fn verify_wp_logged_in_cookie(
    db: &Db,
    parts: &WpCookieParts<'_>,
    logged_in_salt: &str,
    now: i64,
) -> Result<Option<CurrentUser>, sqlx::Error> {
    let users = db.table("users");
    let sql = format!("SELECT ID, user_pass FROM {users} WHERE user_login = ? LIMIT 1");
    let Some(row) = crate::db::raw_query(sql)
        .bind(parts.username)
        .fetch_optional(&db.pool)
        .await?
    else {
        return Ok(None);
    };
    let uid: i64 = row.try_get("ID")?;
    let user_pass: String = row.try_get("user_pass").unwrap_or_default();
    let pass_frag = wp_pass_frag(&user_pass);

    let expected = compute_wp_auth_hmac(
        parts.username,
        pass_frag,
        parts.expiration,
        parts.token,
        logged_in_salt,
    );
    if !bool::from(expected.as_bytes().ct_eq(parts.hmac.as_bytes())) {
        return Ok(None);
    }

    // Verify `session_tokens` in `wp_usermeta` (SHA-256 of cookie token must exist & be unexpired).
    let um = db.table("usermeta");
    let st_sql = format!(
        "SELECT meta_value FROM {um} WHERE user_id = ? AND meta_key = 'session_tokens' LIMIT 1"
    );
    let verifier = hex::encode(digest::digest(&digest::SHA256, parts.token.as_bytes()).as_ref());
    let tokens_raw = crate::db::raw_scalar::<String>(st_sql)
        .bind(uid)
        .fetch_optional(&db.pool)
        .await?;
    let valid_session = tokens_raw
        .as_deref()
        .and_then(php_serialize::unserialize)
        .and_then(|arr| arr.get(&verifier).cloned())
        .and_then(|entry| entry.get("expiration").and_then(PhpValue::as_i64))
        .is_some_and(|exp| exp >= now);
    if !valid_session {
        return Ok(None);
    }

    load_user_by_id(db, uid, &verifier[..16]).await
}

pub async fn load_user_by_id(
    db: &Db,
    uid: i64,
    session_key: &str,
) -> Result<Option<CurrentUser>, sqlx::Error> {
    let users = db.table("users");
    let sql = format!(
        "SELECT ID, user_login, user_nicename, display_name, user_email FROM {users} WHERE ID = ? LIMIT 1"
    );
    let Some(row) = crate::db::raw_query(sql)
        .bind(uid)
        .fetch_optional(&db.pool)
        .await?
    else {
        return Ok(None);
    };

    let login: String = row.try_get("user_login").unwrap_or_default();
    let nicename: String = row.try_get("user_nicename").unwrap_or_default();
    let display_raw: String = row.try_get("display_name").unwrap_or_default();
    let display_name = if display_raw.trim().is_empty() {
        login.clone()
    } else {
        display_raw
    };
    let email: String = row.try_get("user_email").unwrap_or_default();

    let cap_key = format!("{}capabilities", db.prefix);
    let um = db.table("usermeta");
    let meta_sql = format!(
        "SELECT meta_key, meta_value FROM {um} \
         WHERE user_id = ? AND meta_key IN (?, 'asgarosforum_role')"
    );
    let meta_rows = crate::db::raw_query(meta_sql)
        .bind(uid)
        .bind(&cap_key)
        .fetch_all(&db.pool)
        .await?;

    let mut wp_roles = Vec::new();
    let mut forum_role = "normal".to_owned();
    for mr in meta_rows {
        let mk: String = mr.try_get("meta_key")?;
        let mv: String = mr.try_get("meta_value").unwrap_or_default();
        if mk == "asgarosforum_role" && !mv.trim().is_empty() {
            forum_role = mv.trim().to_owned();
        } else if mk == cap_key
            && let Some(parsed) = php_serialize::unserialize(&mv)
        {
            for (role, val) in parsed.as_string_map() {
                if val.as_bool().unwrap_or(false) {
                    wp_roles.push(role);
                }
            }
        }
    }

    // Load Asgaros Forum usergroups via `wp_term_relationships` + `wp_term_taxonomy`.
    let tr = db.table("term_relationships");
    let tt = db.table("term_taxonomy");
    let ug_sql = format!(
        "SELECT tt.term_id FROM {tr} tr \
         INNER JOIN {tt} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id \
         WHERE tr.object_id = ? AND tt.taxonomy = 'asgarosforum-usergroup'"
    );
    let usergroup_ids: Vec<i64> = crate::db::raw_scalar(ug_sql)
        .bind(uid)
        .fetch_all(&db.pool)
        .await?;

    let is_site_admin = wp_roles.iter().any(|r| r == "administrator");
    let is_forum_admin = is_site_admin || forum_role == "administrator";
    let is_moderator = is_forum_admin || forum_role == "moderator";
    let is_banned = !is_site_admin && forum_role == "banned";
    let can_edit_posts = wp_roles.iter().any(|r| {
        matches!(
            r.as_str(),
            "administrator" | "editor" | "author" | "contributor"
        )
    });

    let initial = display_name
        .trim()
        .chars()
        .next()
        .map(|c| c.to_uppercase().to_string())
        .unwrap_or_else(|| "A".to_owned());

    Ok(Some(CurrentUser {
        id: uid,
        login,
        nicename: if nicename.is_empty() {
            uid.to_string()
        } else {
            nicename
        },
        display_name,
        email,
        wp_roles,
        forum_role,
        usergroup_ids,
        is_site_admin,
        is_forum_admin,
        is_moderator,
        is_banned,
        can_edit_posts,
        session_key: session_key.to_owned(),
        initial,
    }))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn verifies_and_rejects_sso_cookies() {
        let secret = b"0123456789abcdef0123456789abcdef";
        let now = 1_800_000_000;
        let claims = SsoClaims {
            v: 1,
            uid: 42,
            login: "debater".into(),
            email: "debater@example.edu".into(),
            first: "Ada".into(),
            last: "Lovelace".into(),
            roles: vec!["subscriber".into()],
            sid: "abc123".into(),
            iat: now - 10,
            exp: now + 3600,
        };
        let raw = mint_sso_cookie(secret, &claims);
        let decoded = verify_sso_cookie(secret, &raw, now).unwrap();
        assert_eq!(decoded.uid, 42);
        assert!(verify_sso_cookie(secret, &raw, now + 4000).is_none());
        assert!(verify_sso_cookie(b"wrong-secret-0123456789abcdef0123", &raw, now).is_none());
    }

    #[test]
    fn computes_wordpress_hmac_md5_and_auth_cookie() {
        // Known RFC 2202 test vector for HMAC-MD5:
        let digest = hmac_md5_hex(b"Jefe", b"what do ya want for nothing?");
        assert_eq!(digest, "750c783e6ab0b503eaa86e310a5db738");

        let h1 = compute_wp_auth_hmac("alice", "1234", 1_900_000_000, "tok123", "keysalt");
        let h2 = compute_wp_auth_hmac("alice", "1234", 1_900_000_000, "tok123", "keysalt");
        let h3 = compute_wp_auth_hmac("alice", "9999", 1_900_000_000, "tok123", "keysalt");
        assert_eq!(h1.len(), 64);
        assert_eq!(h1, h2);
        assert_ne!(h1, h3);

        // WordPress 6.8+ pass_frag rules: $P$/$2y$ -> [8..12], $wp$2y$ -> last 4 chars
        assert_eq!(wp_pass_frag("$P$B1234567890abcdef"), "5678");
        assert_eq!(wp_pass_frag("$2y$10$abcdefghijkl"), "bcde");
        assert_eq!(wp_pass_frag("$wp$2y$10$abcdefghijklmnopqrstuvWXYZ"), "WXYZ");
    }
}
