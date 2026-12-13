//! Read history belongs to the viewer, never to the shared forum page cache.
use std::{collections::HashMap, sync::Arc, time::Duration};

use chrono::Utc;
use moka::future::Cache;
use sqlx::Row;
use tokio::sync::Mutex;

use crate::{
    db::{self, Db},
    forum_writes::upsert_usermeta,
    php_serialize::{self, PhpValue},
};

#[derive(Default)]
pub struct ReadMarkers {
    pub cleared: String,
    // Earlier Rust releases saved timestamps. Asgaros stores exact post IDs.
    timestamps: HashMap<i64, String>,
    posts: HashMap<i64, i64>,
}

impl ReadMarkers {
    pub async fn load(db: &Db, uid: i64) -> Result<Self, sqlx::Error> {
        let mut markers = Self::default();
        let rows = db::raw_query(format!(
            "SELECT meta_key, meta_value FROM {} WHERE user_id = ? AND meta_key IN \
             ('asgarosforum_unread_cleared', 'asgarosforum_unread_topics', 'asgarosforum_unread_exclude')",
            db.table("usermeta")
        )).bind(uid).fetch_all(&db.pool).await?;
        for row in rows {
            let key: String = row.try_get("meta_key")?;
            let value: String = row.try_get("meta_value").unwrap_or_default();
            if key == "asgarosforum_unread_cleared" {
                markers.cleared = value.trim().to_owned();
            } else if let Some(PhpValue::Array(entries)) = php_serialize::unserialize(&value) {
                for (topic, marker) in entries {
                    let Some(tid) = topic.as_i64() else { continue };
                    if key == "asgarosforum_unread_exclude" {
                        if let Some(pid) = marker.as_i64() {
                            markers.posts.insert(tid, pid);
                        }
                    } else if let PhpValue::String(date) = marker {
                        markers.timestamps.insert(tid, date);
                    }
                }
            }
        }
        Ok(markers)
    }

    pub fn is_read(&self, tid: i64, pid: i64, date: &str) -> bool {
        (!date.is_empty() && date <= self.cleared.as_str())
            || self.posts.get(&tid).is_some_and(|last| pid <= *last)
            || self
                .timestamps
                .get(&tid)
                .is_some_and(|seen| !date.is_empty() && date <= seen.as_str())
    }

    // Store post IDs so a reply in the same second as the visit still counts as new.
    pub async fn mark_topic(
        &mut self,
        db: &Db,
        uid: i64,
        tid: i64,
        pid: i64,
    ) -> Result<(), sqlx::Error> {
        if pid <= 0 || self.posts.get(&tid).is_some_and(|last| *last >= pid) {
            return Ok(());
        }
        let mut posts = self.posts.clone();
        posts.insert(tid, pid);
        let entries = posts
            .iter()
            .map(|(&topic, &post)| (PhpValue::Int(topic), PhpValue::Int(post)))
            .collect();
        let encoded = php_serialize::serialize(&PhpValue::Array(entries));
        upsert_usermeta(db, uid, "asgarosforum_unread_exclude", &encoded).await?;
        self.posts = posts;
        Ok(())
    }

    pub async fn mark_all(&mut self, db: &Db, uid: i64) -> Result<(), sqlx::Error> {
        let now = Utc::now().format("%Y-%m-%d %H:%M:%S").to_string();
        upsert_usermeta(db, uid, "asgarosforum_unread_cleared", &now).await?;
        self.cleared = now;
        for key in ["asgarosforum_unread_topics", "asgarosforum_unread_exclude"] {
            upsert_usermeta(db, uid, key, "a:0:{}").await?;
        }
        self.timestamps.clear();
        self.posts.clear();
        Ok(())
    }
}

// Serialize updates for a single reader, including opening multiple tabs at once.
#[derive(Clone)]
pub struct ReaderCache(Cache<i64, Arc<Mutex<ReadMarkers>>>);

impl Default for ReaderCache {
    fn default() -> Self {
        Self(
            Cache::builder()
                .max_capacity(1024)
                .time_to_live(Duration::from_secs(30))
                .build(),
        )
    }
}

impl ReaderCache {
    pub async fn get(
        &self,
        db: &Db,
        uid: i64,
    ) -> Result<Arc<Mutex<ReadMarkers>>, Arc<sqlx::Error>> {
        self.0
            .try_get_with(uid, async {
                ReadMarkers::load(db, uid)
                    .await
                    .map(|m| Arc::new(Mutex::new(m)))
            })
            .await
    }
}
