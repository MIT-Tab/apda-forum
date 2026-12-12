//! Safe WordPress-compatible post HTML formatting, spoiler/mention rendering,
//! timestamp formatting, slug generation, and upload filename sanitization.

use std::sync::LazyLock;

use chrono::{NaiveDateTime, Utc};
use regex::Regex;

static SCRIPT_STYLE_RE: LazyLock<Regex> = LazyLock::new(|| {
    Regex::new(
        r"(?is)<script\b[^>]*>.*?</script>|<style\b[^>]*>.*?</style>|<object\b[^>]*>.*?</object>|<embed\b[^>]*>.*?</embed>|<form\b[^>]*>.*?</form>|</?(?:script|style|object|embed|form|input|button|textarea|select|meta|link|base)\b[^>]*/?>",
    )
    .unwrap()
});
static EVENT_ATTR_RE: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r#"(?i)\s+on[a-z]+\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+)"#).unwrap());
static JS_URI_RE: LazyLock<Regex> = LazyLock::new(|| {
    Regex::new(
        r#"(?i)(href|src)\s*=\s*(["'])\s*(?:javascript|vbscript|data:text/html)[^"']*(["'])"#,
    )
    .unwrap()
});
static IFRAME_RE: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r"(?is)<iframe\b[^>]*>.*?</iframe>|<iframe\b[^>]*/?>").unwrap());
static SPOILER_RE: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r"(?is)\[spoiler\](.*?)\[/spoiler\]").unwrap());
static YOUTUBE_LINE_RE: LazyLock<Regex> = LazyLock::new(|| {
    Regex::new(r"(?m)^(?:https?://(?:www\.)?(?:youtube\.com/watch\?v=|youtu\.be/)([A-Za-z0-9_-]{11})(?:[^\s<]*)?)$").unwrap()
});
static TAG_STRIP_RE: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"(?is)<[^>]+>").unwrap());
static HAS_BLOCK_HTML_RE: LazyLock<Regex> = LazyLock::new(|| {
    Regex::new(r"(?i)<(?:p|div|blockquote|ul|ol|li|pre|table|h[1-6]|br)\b").unwrap()
});

/// Unescape WordPress/PHP `addslashes()` sequences (`\'`, `\"`, `\\`, `\0`) matching PHP `stripslashes()`.
/// Legacy Asgaros Forum posts and topic titles were stored with `wp_magic_quotes()` slashes and
/// unslashed on every render via PHP `stripslashes()`.
pub fn strip_slashes(raw: &str) -> String {
    if !raw.contains('\\') {
        return raw.to_owned();
    }
    let mut out = String::with_capacity(raw.len());
    let mut chars = raw.chars();
    while let Some(c) = chars.next() {
        if c == '\\' {
            if let Some(next) = chars.next() {
                match next {
                    '\'' | '"' | '\\' => out.push(next),
                    '0' => {}
                    other => {
                        out.push('\\');
                        out.push(other);
                    }
                }
            } else {
                out.push('\\');
            }
        } else {
            out.push(c);
        }
    }
    out
}

/// Render stored WordPress post text to safe HTML for display.
pub fn render_post_html(raw: &str, enable_spoilers: bool, hide_spoilers: bool) -> String {
    let mut s = strip_slashes(raw).replace("\r\n", "\n").replace('\r', "\n");

    // Strip dangerous executable/interactive tags and JS URIs while preserving safe WP HTML.
    s = SCRIPT_STYLE_RE.replace_all(&s, "").into_owned();
    s = IFRAME_RE.replace_all(&s, "").into_owned();
    s = EVENT_ATTR_RE.replace_all(&s, "").into_owned();
    s = JS_URI_RE.replace_all(&s, "$1=$2#$3").into_owned();

    // Auto-embed standalone YouTube URLs on their own line (WordPress oEmbed parity).
    s = YOUTUBE_LINE_RE
        .replace_all(
            &s,
            r#"<div class="af-embed"><iframe src="https://www.youtube-nocookie.com/embed/$1" loading="lazy" allowfullscreen title="YouTube video"></iframe></div>"#,
        )
        .into_owned();

    // Render [spoiler]...[/spoiler] tags.
    if enable_spoilers {
        s = SPOILER_RE
            .replace_all(&s, |caps: &regex::Captures<'_>| {
                if hide_spoilers {
                    r#"<div class="af-spoiler-locked"><em>Spoiler hidden for guests.</em></div>"#
                        .to_owned()
                } else {
                    format!(
                        r#"<details class="af-spoiler"><summary>Spoiler</summary><div class="af-spoiler-body">{}</div></details>"#,
                        &caps[1]
                    )
                }
            })
            .into_owned();
    }

    // Apply WordPress `wpautop`-style paragraph & line-break conversion when post isn't already wrapped.
    if !HAS_BLOCK_HTML_RE.is_match(&s) {
        let mut paragraphs = Vec::new();
        for chunk in s.split("\n\n") {
            let trimmed = chunk.trim();
            if !trimmed.is_empty() {
                paragraphs.push(format!("<p>{}</p>", trimmed.replace('\n', "<br>")));
            }
        }
        s = paragraphs.join("\n");
    } else {
        // WordPress stores many posts with raw newlines between paragraphs alongside <blockquote>/<a>.
        let mut out = Vec::new();
        for block in s.split("\n\n") {
            let trimmed = block.trim();
            if trimmed.is_empty() {
                continue;
            }
            if trimmed.starts_with('<') {
                out.push(trimmed.to_owned());
            } else {
                out.push(format!("<p>{}</p>", trimmed.replace('\n', "<br>")));
            }
        }
        s = out.join("\n");
    }

    s
}

/// Produce a clean plain-text excerpt for search snippets, activity previews, and quotes.
pub fn plain_excerpt(raw: &str, max_chars: usize) -> String {
    let unslashed = strip_slashes(raw);
    let stripped = TAG_STRIP_RE.replace_all(&unslashed, " ");
    let collapsed = stripped
        .replace("&nbsp;", " ")
        .replace("&amp;", "&")
        .replace("&lt;", "<")
        .replace("&gt;", ">")
        .replace("&quot;", "\"")
        .replace("&#039;", "'")
        .split_whitespace()
        .collect::<Vec<_>>()
        .join(" ");
    if collapsed.chars().count() <= max_chars {
        collapsed
    } else {
        let mut out: String = collapsed.chars().take(max_chars).collect();
        out.push('…');
        out
    }
}

/// Format a MySQL `YYYY-MM-DD HH:MM:SS` timestamp as a human-friendly relative string (matching Asgaros).
pub fn format_relative_time(date_str: &str) -> String {
    let Ok(dt) = NaiveDateTime::parse_from_str(date_str.trim(), "%Y-%m-%d %H:%M:%S") else {
        return date_str.to_owned();
    };
    let now = Utc::now().naive_utc();
    let diff = (now - dt).num_seconds();
    if diff < 0 {
        return dt.format("%b %-d, %Y").to_string();
    }
    if diff < 60 {
        return "just now".to_owned();
    }
    if diff < 3600 {
        let m = diff / 60;
        return if m == 1 {
            "1 minute ago".to_owned()
        } else {
            format!("{m} minutes ago")
        };
    }
    if diff < 86_400 {
        let h = diff / 3600;
        return if h == 1 {
            "1 hour ago".to_owned()
        } else {
            format!("{h} hours ago")
        };
    }
    if diff < 86_400 * 30 {
        let d = diff / 86_400;
        return if d == 1 {
            "1 day ago".to_owned()
        } else {
            format!("{d} days ago")
        };
    }
    dt.format("%b %-d, %Y").to_string()
}

pub fn format_full_time(date_str: &str) -> String {
    NaiveDateTime::parse_from_str(date_str.trim(), "%Y-%m-%d %H:%M:%S")
        .map(|dt| dt.format("%B %-d, %Y, %-I:%M %p").to_string())
        .unwrap_or_else(|_| date_str.to_owned())
}

/// Generate a WordPress-compatible URL slug from a topic title.
pub fn slugify(input: &str) -> String {
    let mut out = String::with_capacity(input.len());
    let mut last_dash = true;
    for ch in input.chars() {
        if ch.is_ascii_alphanumeric() {
            out.push(ch.to_ascii_lowercase());
            last_dash = false;
        } else if !last_dash {
            out.push('-');
            last_dash = true;
        }
    }
    let trimmed = out.trim_matches('-').to_owned();
    if trimmed.is_empty() {
        "topic".to_owned()
    } else {
        trimmed.chars().take(180).collect()
    }
}

/// WordPress stores non-ASCII slugs percent-encoded with lowercase hex
/// (`sanitize_title` -> `utf8_uri_encode`), e.g. `中国` becomes `%e4%b8%ad%e5%9b%bd`.
/// Axum's `Path` extractor hands handlers the decoded text, so lookups must also
/// try this stored form. Returns `None` when the slug is plain ASCII.
pub fn wp_stored_slug(decoded: &str) -> Option<String> {
    if decoded.is_ascii() {
        return None;
    }
    let mut out = String::with_capacity(decoded.len() * 3);
    for b in decoded.bytes() {
        if b.is_ascii() {
            out.push(char::from(b));
        } else {
            out.push_str(&format!("%{b:02x}"));
        }
    }
    Some(out)
}

/// Sanitize an uploaded filename (WordPress `sanitize_file_name` parity, no path traversal).
pub fn sanitize_upload_filename(raw: &str, allowed_exts: &[String]) -> Option<String> {
    let base = raw.rsplit(['/', '\\']).next()?.trim();
    if base.is_empty() || base.starts_with('.') {
        return None;
    }
    let (stem, ext) = base.rsplit_once('.')?;
    let ext_lower = ext.to_ascii_lowercase();
    if !allowed_exts.iter().any(|e| e == &ext_lower) {
        return None;
    }
    let clean_stem: String = stem
        .chars()
        .map(|c| {
            if c.is_ascii_alphanumeric() || matches!(c, '-' | '_') {
                c
            } else {
                '-'
            }
        })
        .collect();
    let clean_stem = clean_stem.trim_matches('-');
    let clean_stem = if clean_stem.is_empty() {
        "upload"
    } else {
        clean_stem
    };
    let clean_stem: String = clean_stem.chars().take(100).collect();
    Some(format!("{clean_stem}.{ext_lower}"))
}

pub fn is_image_filename(name: &str) -> bool {
    name.rsplit_once('.').is_some_and(|(_, ext)| {
        matches!(
            ext.to_ascii_lowercase().as_str(),
            "jpg" | "jpeg" | "png" | "gif" | "webp" | "bmp"
        )
    })
}

/// Compute Asgaros Forum reputation badge tier (0..=5) from post count.
pub fn reputation_level(post_count: i64, thresholds: [i64; 5]) -> usize {
    let mut level = 0;
    for t in thresholds {
        if post_count >= t {
            level += 1;
        }
    }
    level
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn wp_stored_slug_matches_wordpress_percent_encoding() {
        assert_eq!(wp_stored_slug("plain-ascii-slug"), None);
        assert_eq!(
            wp_stored_slug("gw-fall-proams-2026-中国-🇨🇳").as_deref(),
            Some("gw-fall-proams-2026-%e4%b8%ad%e5%9b%bd-%f0%9f%87%a8%f0%9f%87%b3")
        );
        assert_eq!(
            wp_stored_slug("mds-spring-2026-απδα").as_deref(),
            Some("mds-spring-2026-%ce%b1%cf%80%ce%b4%ce%b1")
        );
    }

    #[test]
    fn sanitizes_xss_and_renders_spoilers() {
        let html = render_post_html(
            r#"Hello <script>alert(1)</script><a href="javascript:evil()" onclick="boom()">x</a> [spoiler]Secret[/spoiler]"#,
            true,
            false,
        );
        assert!(!html.contains("<script"));
        assert!(!html.contains("onclick="));
        assert!(!html.contains("javascript:"));
        assert!(html.contains(r#"<details class="af-spoiler">"#));
        assert!(html.contains("Secret"));
    }

    #[test]
    fn unescapes_wordpress_magic_quote_slashes() {
        assert_eq!(
            strip_slashes(r#"It\'s a \"great\" debate with \\ slash and \alpha"#),
            r#"It's a "great" debate with \ slash and \alpha"#
        );
        let html = render_post_html(
            r#"Don\'t miss <a href=\"https://apda.online\" onclick=\"evil()\">APDA\'s site</a>!"#,
            true,
            false,
        );
        assert!(html.contains(r#"Don't miss <a href="https://apda.online">APDA's site</a>!"#));
        assert!(!html.contains(r"\'"));
        assert!(!html.contains(r#"\""#));
        assert!(!html.contains("onclick"));

        let ex = plain_excerpt(r#"It\'s \"quoted\" <b>APDA\'s</b> post"#, 80);
        assert_eq!(ex, r#"It's "quoted" APDA's post"#);
    }

    #[test]
    fn validates_upload_filenames_and_slugs() {
        let allowed = vec!["png".into(), "pdf".into()];
        assert_eq!(
            sanitize_upload_filename("../../my file (1).PDF", &allowed).as_deref(),
            Some("my-file--1.pdf")
        );
        assert!(sanitize_upload_filename("shell.php", &allowed).is_none());
        assert_eq!(
            slugify("Columbia BIPOC 2026: Merry Knicksmas!"),
            "columbia-bipoc-2026-merry-knicksmas"
        );
    }
}
