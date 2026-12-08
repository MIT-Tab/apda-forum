//! Database abstraction over MySQL (production WordPress) and SQLite (unit/integration tests).

use sqlx::{
    Any, AnyPool, AssertSqlSafe,
    any::AnyArguments,
    query::{Query, QueryScalar},
};

/// Construct a dynamic SQL query where table prefixes and placeholders are strictly validated.
pub fn raw_query(sql: impl Into<String>) -> Query<'static, Any, AnyArguments> {
    sqlx::query(AssertSqlSafe(sql.into()))
}

/// Construct a dynamic scalar SQL query where table prefixes and placeholders are strictly validated.
pub fn raw_scalar<O>(sql: impl Into<String>) -> QueryScalar<'static, Any, O, AnyArguments>
where
    (O,): for<'r> sqlx::FromRow<'r, sqlx::any::AnyRow>,
{
    sqlx::query_scalar(AssertSqlSafe(sql.into()))
}

#[derive(Debug, Clone)]
pub struct Db {
    pub pool: AnyPool,
    pub prefix: String,
    pub is_mysql: bool,
}

impl Db {
    pub fn new(pool: AnyPool, prefix: impl Into<String>, is_mysql: bool) -> Self {
        let prefix = sanitize_prefix(&prefix.into());
        Self {
            pool,
            prefix,
            is_mysql,
        }
    }

    pub fn table(&self, suffix: &str) -> String {
        format!("{}{suffix}", self.prefix)
    }

    /// Cast a DATETIME / TEXT column to a string in both MySQL and SQLite for `sqlx::Any`.
    pub fn date_text(&self, expr: &str) -> String {
        if self.is_mysql {
            format!("CAST({expr} AS CHAR)")
        } else {
            format!("CAST({expr} AS TEXT)")
        }
    }

    /// Return the last inserted auto-increment ID on the given transaction/connection.
    pub fn last_insert_id_sql(&self) -> &'static str {
        if self.is_mysql {
            "SELECT CAST(LAST_INSERT_ID() AS SIGNED)"
        } else {
            "SELECT last_insert_rowid()"
        }
    }
}

fn sanitize_prefix(raw: &str) -> String {
    let cleaned: String = raw
        .chars()
        .filter(|c| c.is_ascii_alphanumeric() || *c == '_')
        .collect();
    if cleaned.is_empty() {
        "wp_".to_owned()
    } else {
        cleaned
    }
}

/// Install a WordPress + Asgaros Forum (schema 66) compatible SQLite schema for tests.
pub async fn install_sqlite_schema(pool: &AnyPool, prefix: &str) -> Result<(), sqlx::Error> {
    let p = sanitize_prefix(prefix);
    let statements = [
        format!(
            "CREATE TABLE IF NOT EXISTS {p}users (
                ID INTEGER PRIMARY KEY AUTOINCREMENT,
                user_login TEXT NOT NULL DEFAULT '',
                user_pass TEXT NOT NULL DEFAULT '',
                user_nicename TEXT NOT NULL DEFAULT '',
                user_email TEXT NOT NULL DEFAULT '',
                user_url TEXT NOT NULL DEFAULT '',
                user_registered TEXT NOT NULL DEFAULT '2020-01-01 00:00:00',
                display_name TEXT NOT NULL DEFAULT ''
            )"
        ),
        format!(
            "CREATE TABLE IF NOT EXISTS {p}usermeta (
                umeta_id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL DEFAULT 0,
                meta_key TEXT NOT NULL DEFAULT '',
                meta_value TEXT NOT NULL DEFAULT ''
            )"
        ),
        format!(
            "CREATE TABLE IF NOT EXISTS {p}options (
                option_id INTEGER PRIMARY KEY AUTOINCREMENT,
                option_name TEXT NOT NULL UNIQUE,
                option_value TEXT NOT NULL DEFAULT '',
                autoload TEXT NOT NULL DEFAULT 'yes'
            )"
        ),
        format!(
            "CREATE TABLE IF NOT EXISTS {p}posts (
                ID INTEGER PRIMARY KEY AUTOINCREMENT,
                post_author INTEGER NOT NULL DEFAULT 0,
                post_date TEXT NOT NULL DEFAULT '2020-01-01 00:00:00',
                post_content TEXT NOT NULL DEFAULT '',
                post_title TEXT NOT NULL DEFAULT '',
                post_status TEXT NOT NULL DEFAULT 'publish',
                post_name TEXT NOT NULL DEFAULT '',
                post_parent INTEGER NOT NULL DEFAULT 0,
                menu_order INTEGER NOT NULL DEFAULT 0,
                post_type TEXT NOT NULL DEFAULT 'post'
            )"
        ),
        format!(
            "CREATE TABLE IF NOT EXISTS {p}postmeta (
                meta_id INTEGER PRIMARY KEY AUTOINCREMENT,
                post_id INTEGER NOT NULL DEFAULT 0,
                meta_key TEXT NOT NULL DEFAULT '',
                meta_value TEXT NOT NULL DEFAULT ''
            )"
        ),
        format!(
            "CREATE TABLE IF NOT EXISTS {p}terms (
                term_id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL DEFAULT '',
                slug TEXT NOT NULL DEFAULT '',
                term_group INTEGER NOT NULL DEFAULT 0
            )"
        ),
        format!(
            "CREATE TABLE IF NOT EXISTS {p}term_taxonomy (
                term_taxonomy_id INTEGER PRIMARY KEY AUTOINCREMENT,
                term_id INTEGER NOT NULL DEFAULT 0,
                taxonomy TEXT NOT NULL DEFAULT '',
                description TEXT NOT NULL DEFAULT '',
                parent INTEGER NOT NULL DEFAULT 0,
                count INTEGER NOT NULL DEFAULT 0
            )"
        ),
        format!(
            "CREATE TABLE IF NOT EXISTS {p}term_relationships (
                object_id INTEGER NOT NULL DEFAULT 0,
                term_taxonomy_id INTEGER NOT NULL DEFAULT 0,
                term_order INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (object_id, term_taxonomy_id)
            )"
        ),
        format!(
            "CREATE TABLE IF NOT EXISTS {p}termmeta (
                meta_id INTEGER PRIMARY KEY AUTOINCREMENT,
                term_id INTEGER NOT NULL DEFAULT 0,
                meta_key TEXT NOT NULL DEFAULT '',
                meta_value TEXT NOT NULL DEFAULT ''
            )"
        ),
        format!(
            "CREATE TABLE IF NOT EXISTS {p}forum_forums (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL DEFAULT '',
                parent_id INTEGER NOT NULL DEFAULT 0,
                parent_forum INTEGER NOT NULL DEFAULT 0,
                description TEXT NOT NULL DEFAULT '',
                icon TEXT NOT NULL DEFAULT '',
                sort INTEGER NOT NULL DEFAULT 0,
                slug TEXT NOT NULL DEFAULT '',
                forum_status TEXT NOT NULL DEFAULT 'normal'
            )"
        ),
        format!(
            "CREATE TABLE IF NOT EXISTS {p}forum_topics (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                parent_id INTEGER NOT NULL DEFAULT 0,
                views INTEGER NOT NULL DEFAULT 0,
                name TEXT NOT NULL DEFAULT '',
                slug TEXT NOT NULL DEFAULT '',
                author_id INTEGER NOT NULL DEFAULT 0,
                sticky INTEGER NOT NULL DEFAULT 0,
                closed INTEGER NOT NULL DEFAULT 0,
                approved INTEGER NOT NULL DEFAULT 1
            )"
        ),
        format!(
            "CREATE TABLE IF NOT EXISTS {p}forum_posts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                text TEXT,
                parent_id INTEGER NOT NULL DEFAULT 0,
                date TEXT NOT NULL DEFAULT '1000-01-01 00:00:00',
                date_edit TEXT NOT NULL DEFAULT '1000-01-01 00:00:00',
                author_id INTEGER NOT NULL DEFAULT 0,
                author_edit INTEGER NOT NULL DEFAULT 0,
                uploads TEXT,
                forum_id INTEGER NOT NULL DEFAULT 0
            )"
        ),
        format!(
            "CREATE TABLE IF NOT EXISTS {p}forum_reactions (
                post_id INTEGER NOT NULL DEFAULT 0,
                user_id INTEGER NOT NULL DEFAULT 0,
                reaction TEXT NOT NULL DEFAULT '',
                author_id INTEGER NOT NULL DEFAULT 0,
                datestamp TEXT NOT NULL DEFAULT '1000-01-01 00:00:00',
                PRIMARY KEY (post_id, user_id, reaction)
            )"
        ),
        format!(
            "CREATE TABLE IF NOT EXISTS {p}forum_polls (
                id INTEGER PRIMARY KEY,
                title TEXT NOT NULL DEFAULT '',
                multiple INTEGER NOT NULL DEFAULT 0
            )"
        ),
        format!(
            "CREATE TABLE IF NOT EXISTS {p}forum_polls_options (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                poll_id INTEGER NOT NULL DEFAULT 0,
                title TEXT NOT NULL DEFAULT ''
            )"
        ),
        format!(
            "CREATE TABLE IF NOT EXISTS {p}forum_polls_votes (
                poll_id INTEGER NOT NULL DEFAULT 0,
                option_id INTEGER NOT NULL DEFAULT 0,
                user_id INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (poll_id, option_id, user_id)
            )"
        ),
        format!(
            "CREATE TABLE IF NOT EXISTS {p}forum_reports (
                post_id INTEGER NOT NULL DEFAULT 0,
                reporter_id INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (post_id, reporter_id)
            )"
        ),
        format!(
            "CREATE TABLE IF NOT EXISTS {p}forum_ads (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL DEFAULT '',
                code TEXT,
                active INTEGER NOT NULL DEFAULT 0,
                locations TEXT
            )"
        ),
    ];

    for sql in statements {
        raw_query(sql).execute(pool).await?;
    }
    Ok(())
}
