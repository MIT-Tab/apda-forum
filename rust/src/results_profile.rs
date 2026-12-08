//! Server-side lookup of linked APDA Results / Standings debater profiles
//! (`integrations/integration-results.php` parity).

use std::time::Duration;

use moka::future::Cache;
use reqwest::Client;
use serde::{Deserialize, Serialize};

#[derive(Debug, Clone, Serialize)]
pub struct ResultsDebaterLink {
    pub id: i64,
    pub label: String,
    pub url: String,
}

#[derive(Deserialize)]
struct ApiResponse {
    #[serde(default)]
    debaters: Vec<ApiDebater>,
}

#[derive(Deserialize)]
struct ApiDebater {
    id: i64,
    name: String,
    #[serde(default)]
    school: String,
}

pub struct ResultsProfileClient {
    token: Option<String>,
    endpoint: String,
    http: Client,
    cache: Cache<i64, Vec<ResultsDebaterLink>>,
}

impl ResultsProfileClient {
    pub fn new(token: Option<String>, endpoint: String) -> Self {
        let http = Client::builder()
            .timeout(Duration::from_secs(2))
            .redirect(reqwest::redirect::Policy::none())
            .build()
            .unwrap_or_else(|_| Client::new());
        Self {
            token: token.filter(|t| !t.trim().is_empty()),
            endpoint,
            http,
            cache: Cache::builder()
                .max_capacity(2_048)
                .time_to_live(Duration::from_secs(300))
                .build(),
        }
    }

    pub async fn lookup(&self, wp_user_id: i64) -> Vec<ResultsDebaterLink> {
        let Some(token) = self.token.as_deref() else {
            return Vec::new();
        };
        if let Some(hit) = self.cache.get(&wp_user_id).await {
            return hit;
        }

        let mut links = Vec::new();
        let resp = self
            .http
            .post(&self.endpoint)
            .bearer_auth(token)
            .json(&serde_json::json!({ "wordpress_user_id": wp_user_id }))
            .send()
            .await;

        if let Ok(r) = resp
            && r.status().is_success()
            && let Ok(bytes) = r.bytes().await
            && bytes.len() <= 262_144
            && let Ok(parsed) = serde_json::from_slice::<ApiResponse>(&bytes)
        {
            for d in parsed.debaters {
                if d.id <= 0 || d.name.trim().is_empty() {
                    continue;
                }
                let label = if d.school.trim().is_empty() {
                    d.name
                } else {
                    format!("{} ({})", d.name, d.school.trim())
                };
                links.push(ResultsDebaterLink {
                    id: d.id,
                    label,
                    url: format!("https://results.apda.online/core/debaters/{}", d.id),
                });
            }
        }

        self.cache.insert(wp_user_id, links.clone()).await;
        links
    }
}
