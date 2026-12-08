//! APDA Forum Discord-style compact emoji reactions.
//!
//! Preserves exact parity with `includes/forum-reactions.php`:
//! - 21 stable ASCII reaction keys
//! - Multiple distinct reactions per user per post (`PRIMARY KEY (post_id, user_id, reaction)`)
//! - Flag emojis strictly excluded from both picker and accepted submissions

use std::collections::{BTreeMap, HashMap};

use serde::Serialize;
use sqlx::Row;

use crate::db::Db;

#[derive(Debug, Clone, Copy, Serialize)]
pub struct ReactionDef {
    pub key: &'static str,
    pub emoji: &'static str,
    pub label: &'static str,
}

pub const REACTIONS: &[ReactionDef] = &[
    ReactionDef {
        key: "up",
        emoji: "👍",
        label: "Thumbs up",
    },
    ReactionDef {
        key: "down",
        emoji: "👎",
        label: "Thumbs down",
    },
    ReactionDef {
        key: "heart",
        emoji: "❤️",
        label: "Heart",
    },
    ReactionDef {
        key: "laugh",
        emoji: "😂",
        label: "Laugh",
    },
    ReactionDef {
        key: "celebrate",
        emoji: "🎉",
        label: "Celebrate",
    },
    ReactionDef {
        key: "surprised",
        emoji: "😮",
        label: "Surprised",
    },
    ReactionDef {
        key: "sad",
        emoji: "😢",
        label: "Sad",
    },
    ReactionDef {
        key: "thinking",
        emoji: "🤔",
        label: "Thinking",
    },
    ReactionDef {
        key: "fire",
        emoji: "🔥",
        label: "Fire",
    },
    ReactionDef {
        key: "eyes",
        emoji: "👀",
        label: "Eyes",
    },
    ReactionDef {
        key: "clap",
        emoji: "👏",
        label: "Clap",
    },
    ReactionDef {
        key: "hundred",
        emoji: "💯",
        label: "Hundred",
    },
    ReactionDef {
        key: "grin",
        emoji: "😆",
        label: "Grinning squinting face",
    },
    ReactionDef {
        key: "sob",
        emoji: "😭",
        label: "Loudly crying face",
    },
    ReactionDef {
        key: "diamond",
        emoji: "💎",
        label: "Gem stone",
    },
    ReactionDef {
        key: "speak",
        emoji: "🗣️",
        label: "Speaking head",
    },
    ReactionDef {
        key: "vote",
        emoji: "🗳️",
        label: "Ballot box",
    },
    ReactionDef {
        key: "check",
        emoji: "✅",
        label: "Check mark button",
    },
    ReactionDef {
        key: "cross",
        emoji: "❌",
        label: "Cross mark",
    },
    ReactionDef {
        key: "angry",
        emoji: "😡",
        label: "Angry face",
    },
    ReactionDef {
        key: "skull",
        emoji: "💀",
        label: "Skull",
    },
];

pub fn lookup(key: &str) -> Option<&'static ReactionDef> {
    REACTIONS
        .iter()
        .find(|r| r.key == key && !is_flag_emoji(r.emoji))
}

/// Reject flag emojis (regional indicators, waving/crossed/checkered/triangular flags).
pub fn is_flag_emoji(s: &str) -> bool {
    s.chars().any(|c| {
        matches!(
            c as u32,
            0x26F3 | 0x1F1E6..=0x1F1FF | 0x1F38C | 0x1F3C1 | 0x1F3F3 | 0x1F3F4 | 0x1F6A9
        )
    })
}

#[derive(Debug, Clone, Serialize)]
pub struct ReactionPill {
    pub key: String,
    pub emoji: String,
    pub label: String,
    pub count: usize,
    pub active: bool,
    pub users: Vec<String>,
    pub tooltip: String,
}

/// Load all reactions for a batch of post IDs in one indexed query + one user-name lookup.
pub async fn load_for_posts(
    db: &Db,
    post_ids: &[i64],
    current_user_id: Option<i64>,
    show_names: bool,
) -> Result<HashMap<i64, Vec<ReactionPill>>, sqlx::Error> {
    let mut out: HashMap<i64, Vec<ReactionPill>> = HashMap::new();
    if post_ids.is_empty() {
        return Ok(out);
    }

    let placeholders = vec!["?"; post_ids.len()].join(",");
    let sql = format!(
        "SELECT post_id, user_id, reaction FROM {} WHERE post_id IN ({placeholders})",
        db.table("forum_reactions")
    );
    let mut q = crate::db::raw_query(sql);
    for id in post_ids {
        q = q.bind(*id);
    }
    let rows = q.fetch_all(&db.pool).await?;

    // Map post_id -> reaction_key -> Vec<user_id>
    let mut raw: HashMap<i64, BTreeMap<String, Vec<i64>>> = HashMap::new();
    let mut user_ids: Vec<i64> = Vec::new();
    for row in rows {
        let post_id: i64 = row.try_get("post_id")?;
        let user_id: i64 = row.try_get("user_id")?;
        let reaction: String = row.try_get("reaction")?;
        if lookup(&reaction).is_none() {
            continue;
        }
        raw.entry(post_id)
            .or_default()
            .entry(reaction)
            .or_default()
            .push(user_id);
        if show_names && user_id > 0 {
            user_ids.push(user_id);
        }
    }

    let mut names: HashMap<i64, String> = HashMap::new();
    if show_names && !user_ids.is_empty() {
        user_ids.sort_unstable();
        user_ids.dedup();
        let u_ph = vec!["?"; user_ids.len()].join(",");
        let u_sql = format!(
            "SELECT ID, display_name, user_login FROM {} WHERE ID IN ({u_ph})",
            db.table("users")
        );
        let mut uq = crate::db::raw_query(u_sql);
        for uid in &user_ids {
            uq = uq.bind(*uid);
        }
        for row in uq.fetch_all(&db.pool).await? {
            let uid: i64 = row.try_get("ID")?;
            let display: String = row.try_get("display_name").unwrap_or_default();
            let login: String = row.try_get("user_login").unwrap_or_default();
            names.insert(
                uid,
                if !display.trim().is_empty() {
                    display
                } else {
                    login
                },
            );
        }
    }

    for (post_id, map) in raw {
        let mut pills = Vec::new();
        for def in REACTIONS {
            let Some(uids) = map.get(def.key) else {
                continue;
            };
            if uids.is_empty() {
                continue;
            }
            let active = current_user_id.is_some_and(|me| uids.contains(&me));
            let users: Vec<String> = if show_names {
                uids.iter()
                    .filter_map(|uid| names.get(uid).cloned())
                    .collect()
            } else {
                Vec::new()
            };
            let tooltip = if users.is_empty() {
                format!("{} ({})", def.label, uids.len())
            } else if users.len() <= 10 {
                format!("{}: {}", def.label, users.join(", "))
            } else {
                format!(
                    "{}: {} and {} more",
                    def.label,
                    users[..10].join(", "),
                    users.len() - 10
                )
            };
            pills.push(ReactionPill {
                key: def.key.to_owned(),
                emoji: def.emoji.to_owned(),
                label: def.label.to_owned(),
                count: uids.len(),
                active,
                users,
                tooltip,
            });
        }
        out.insert(post_id, pills);
    }

    Ok(out)
}

#[derive(Debug, Clone, Serialize)]
pub struct ToggleResult {
    pub status: &'static str,
    pub post_id: i64,
    pub reaction: String,
    pub active: bool,
    pub pills: Vec<ReactionPill>,
}

pub async fn toggle(
    db: &Db,
    post_id: i64,
    user_id: i64,
    author_id: i64,
    reaction: &str,
    show_names: bool,
) -> Result<Option<ToggleResult>, sqlx::Error> {
    if lookup(reaction).is_none() || is_flag_emoji(reaction) {
        return Ok(None);
    }

    let table = db.table("forum_reactions");
    let exists_sql =
        format!("SELECT COUNT(*) FROM {table} WHERE post_id = ? AND user_id = ? AND reaction = ?");
    let count: i64 = crate::db::raw_scalar(exists_sql)
        .bind(post_id)
        .bind(user_id)
        .bind(reaction)
        .fetch_one(&db.pool)
        .await?;

    let active = if count > 0 {
        let del_sql =
            format!("DELETE FROM {table} WHERE post_id = ? AND user_id = ? AND reaction = ?");
        crate::db::raw_query(del_sql)
            .bind(post_id)
            .bind(user_id)
            .bind(reaction)
            .execute(&db.pool)
            .await?;
        false
    } else {
        let now = chrono::Utc::now().format("%Y-%m-%d %H:%M:%S").to_string();
        let ins_sql = format!(
            "INSERT INTO {table} (post_id, user_id, reaction, author_id, datestamp) VALUES (?, ?, ?, ?, ?)"
        );
        crate::db::raw_query(ins_sql)
            .bind(post_id)
            .bind(user_id)
            .bind(reaction)
            .bind(author_id)
            .bind(now)
            .execute(&db.pool)
            .await?;
        true
    };

    let mut batch = load_for_posts(db, &[post_id], Some(user_id), show_names).await?;
    let pills = batch.remove(&post_id).unwrap_or_default();

    Ok(Some(ToggleResult {
        status: "ok",
        post_id,
        reaction: reaction.to_owned(),
        active,
        pills,
    }))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn excludes_flag_emojis_and_validates_palette() {
        assert_eq!(REACTIONS.len(), 21);
        for r in REACTIONS {
            assert!(!is_flag_emoji(r.emoji), "flag found in palette: {}", r.key);
            assert!(lookup(r.key).is_some());
        }
        assert!(is_flag_emoji("🇺🇸"));
        assert!(is_flag_emoji("🏳️‍🌈"));
        assert!(is_flag_emoji("🏁"));
        assert!(lookup("flag_us").is_none());
    }
}
