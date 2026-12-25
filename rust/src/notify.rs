//! Subscription, @mention and approval-queue mail for content written by this service.
//!
//! WordPress keeps the mail templates, subscriber filters and SMTP setup, so instead of
//! reimplementing them here, a successful insert calls the signed
//! `asgaros-forum/v1/rust-notify` REST route (`includes/forum-notifications.php`), which runs
//! the same Asgaros functions as the PHP editor path. The signature follows the
//! PHP<->Rust logout revocation pattern (`scripts/deploy/apda-sso.php`): HMAC-SHA256 with
//! the shared APDA SSO secret over `notify|{ts}|{event}|{id}`.
//!
//! Delivery runs in a background task, so a slow or failing mail setup never delays or
//! fails the user's post. WordPress claims each notification once, so retries are safe.

use std::{sync::Arc, time::Duration};

use reqwest::{Client, StatusCode};
use ring::hmac;

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum NotifyEvent {
    /// A new topic (subscriber mail, or the approval-queue mail while unapproved).
    Topic,
    /// A new reply.
    Post,
    /// A moderator approved a topic.
    Approve,
}

impl NotifyEvent {
    pub fn as_str(self) -> &'static str {
        match self {
            Self::Topic => "topic",
            Self::Post => "post",
            Self::Approve => "approve",
        }
    }
}

/// Hex HMAC-SHA256 matching `AsgarosForumNotifications::rust_notify_signature()`.
pub fn sign_notify(secret: &[u8], ts: i64, event: NotifyEvent, id: i64) -> String {
    let key = hmac::Key::new(hmac::HMAC_SHA256, secret);
    let msg = format!("notify|{ts}|{}|{id}", event.as_str());
    hex::encode(hmac::sign(&key, msg.as_bytes()).as_ref())
}

enum Attempt {
    Done,
    Retry,
    GiveUp,
}

pub struct WpNotifier {
    endpoint: Option<String>,
    secret: Option<Vec<u8>>,
    http: Client,
    retry_delays: Vec<Duration>,
}

impl WpNotifier {
    pub fn new(endpoint: Option<String>, secret: Option<Vec<u8>>) -> Self {
        let http = Client::builder()
            // WordPress sends the mails synchronously before it answers.
            .timeout(Duration::from_secs(60))
            .redirect(reqwest::redirect::Policy::none())
            .build()
            .unwrap_or_else(|_| Client::new());
        Self {
            endpoint: endpoint.filter(|e| !e.trim().is_empty()),
            secret,
            http,
            // Covers a WordPress restart or a short deploy window.
            retry_delays: vec![
                Duration::from_secs(2),
                Duration::from_secs(15),
                Duration::from_secs(60),
                Duration::from_secs(300),
            ],
        }
    }

    pub fn with_retry_delays(mut self, delays: Vec<Duration>) -> Self {
        self.retry_delays = delays;
        self
    }

    pub fn is_enabled(&self) -> bool {
        self.endpoint.is_some() && self.secret.is_some()
    }

    /// Queue a notification without waiting for it.
    pub fn spawn(self: &Arc<Self>, event: NotifyEvent, id: i64) {
        if !self.is_enabled() || id <= 0 {
            return;
        }
        let notifier = Arc::clone(self);
        tokio::spawn(async move {
            notifier.deliver(event, id).await;
        });
    }

    /// Deliver with retries. Returns true once WordPress accepted the callback.
    pub async fn deliver(&self, event: NotifyEvent, id: i64) -> bool {
        let mut delays = self.retry_delays.iter();
        loop {
            match self.attempt(event, id).await {
                Attempt::Done => return true,
                Attempt::GiveUp => {
                    eprintln!(
                        "forum notify: WordPress rejected {} {id}; not retrying",
                        event.as_str()
                    );
                    return false;
                }
                Attempt::Retry => match delays.next() {
                    Some(delay) => tokio::time::sleep(*delay).await,
                    None => {
                        eprintln!(
                            "forum notify: giving up on {} {id} after retries",
                            event.as_str()
                        );
                        return false;
                    }
                },
            }
        }
    }

    async fn attempt(&self, event: NotifyEvent, id: i64) -> Attempt {
        let (Some(endpoint), Some(secret)) = (self.endpoint.as_deref(), self.secret.as_deref())
        else {
            return Attempt::GiveUp;
        };
        // Sign each attempt afresh: WordPress only accepts recent timestamps.
        let ts = chrono::Utc::now().timestamp();
        let body = url::form_urlencoded::Serializer::new(String::new())
            .append_pair("event", event.as_str())
            .append_pair("id", &id.to_string())
            .append_pair("ts", &ts.to_string())
            .append_pair("sig", &sign_notify(secret, ts, event, id))
            .finish();
        let resp = self
            .http
            .post(endpoint)
            .header(
                reqwest::header::CONTENT_TYPE,
                "application/x-www-form-urlencoded",
            )
            .body(body)
            .send()
            .await;
        match resp {
            Ok(r) if r.status().is_success() => Attempt::Done,
            Ok(r)
                if r.status().is_server_error()
                    || r.status() == StatusCode::REQUEST_TIMEOUT
                    || r.status() == StatusCode::TOO_MANY_REQUESTS =>
            {
                Attempt::Retry
            }
            Ok(_) => Attempt::GiveUp,
            Err(_) => Attempt::Retry,
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn signature_matches_the_php_route() {
        // Same vector as php: hash_hmac('sha256', 'notify|1800000000|post|42', $secret).
        assert_eq!(
            sign_notify(
                b"rust-notify-test-secret-0123456789abcdef",
                1_800_000_000,
                NotifyEvent::Post,
                42
            ),
            "937f9fae3532cb383aeeab916e21d2da0c20c15cd7ffc1b939ad9f4bbb823b74"
        );
    }

    #[test]
    fn disabled_without_endpoint_or_secret() {
        assert!(!WpNotifier::new(None, Some(b"x".repeat(32))).is_enabled());
        assert!(!WpNotifier::new(Some("http://127.0.0.1:1/".into()), None).is_enabled());
        assert!(!WpNotifier::new(Some("  ".into()), Some(b"x".repeat(32))).is_enabled());
        assert!(
            WpNotifier::new(Some("http://127.0.0.1:1/".into()), Some(b"x".repeat(32))).is_enabled()
        );
    }
}
