//! Pure-Rust parser and serializer for PHP's `serialize()` / `unserialize()` format.
//!
//! WordPress stores forum options, user capabilities, session tokens, category
//! usergroup access lists, and post upload lists in PHP-serialized strings.

use std::collections::BTreeMap;

#[derive(Debug, Clone, PartialEq)]
pub enum PhpValue {
    Null,
    Bool(bool),
    Int(i64),
    Float(f64),
    String(String),
    Array(Vec<(PhpValue, PhpValue)>),
}

impl PhpValue {
    pub fn as_str(&self) -> Option<&str> {
        match self {
            Self::String(s) => Some(s.as_str()),
            _ => None,
        }
    }

    pub fn as_i64(&self) -> Option<i64> {
        match self {
            Self::Int(i) => Some(*i),
            Self::String(s) => s.trim().parse::<i64>().ok(),
            Self::Bool(b) => Some(i64::from(*b)),
            _ => None,
        }
    }

    pub fn as_bool(&self) -> Option<bool> {
        match self {
            Self::Bool(b) => Some(*b),
            Self::Int(i) => Some(*i != 0),
            Self::String(s) => match s.trim().to_ascii_lowercase().as_str() {
                "1" | "true" | "yes" | "on" => Some(true),
                "" | "0" | "false" | "no" | "off" => Some(false),
                _ => None,
            },
            Self::Null => Some(false),
            Self::Float(f) => Some(*f != 0.0),
            Self::Array(entries) => Some(!entries.is_empty()),
        }
    }

    pub fn as_array(&self) -> Option<&[(PhpValue, PhpValue)]> {
        match self {
            Self::Array(entries) => Some(entries.as_slice()),
            _ => None,
        }
    }

    pub fn get(&self, key: &str) -> Option<&PhpValue> {
        let entries = self.as_array()?;
        entries.iter().find_map(|(k, v)| match k {
            PhpValue::String(ks) if ks == key => Some(v),
            _ => None,
        })
    }

    pub fn as_string_map(&self) -> BTreeMap<String, &PhpValue> {
        let mut out = BTreeMap::new();
        if let Some(entries) = self.as_array() {
            for (k, v) in entries {
                let key = match k {
                    PhpValue::String(s) => s.clone(),
                    PhpValue::Int(i) => i.to_string(),
                    _ => continue,
                };
                out.insert(key, v);
            }
        }
        out
    }

    pub fn as_string_vec(&self) -> Vec<String> {
        let Some(entries) = self.as_array() else {
            return Vec::new();
        };
        entries
            .iter()
            .filter_map(|(_, v)| match v {
                PhpValue::String(s) => Some(s.clone()),
                PhpValue::Int(i) => Some(i.to_string()),
                _ => None,
            })
            .collect()
    }

    pub fn as_i64_vec(&self) -> Vec<i64> {
        let Some(entries) = self.as_array() else {
            return Vec::new();
        };
        entries.iter().filter_map(|(_, v)| v.as_i64()).collect()
    }
}

pub fn unserialize(input: &str) -> Option<PhpValue> {
    let bytes = input.as_bytes();
    let mut pos = 0;
    let val = parse_value(bytes, &mut pos, 0)?;
    Some(val)
}

fn parse_value(bytes: &[u8], pos: &mut usize, depth: usize) -> Option<PhpValue> {
    if depth > 32 || *pos >= bytes.len() {
        return None;
    }
    let tag = bytes[*pos];
    *pos += 1;
    match tag {
        b'N' => {
            expect_byte(bytes, pos, b';')?;
            Some(PhpValue::Null)
        }
        b'b' => {
            expect_byte(bytes, pos, b':')?;
            let b = *bytes.get(*pos)?;
            *pos += 1;
            expect_byte(bytes, pos, b';')?;
            match b {
                b'0' => Some(PhpValue::Bool(false)),
                b'1' => Some(PhpValue::Bool(true)),
                _ => None,
            }
        }
        b'i' => {
            expect_byte(bytes, pos, b':')?;
            let raw = take_until(bytes, pos, b';')?;
            let n = std::str::from_utf8(raw).ok()?.parse::<i64>().ok()?;
            Some(PhpValue::Int(n))
        }
        b'd' => {
            expect_byte(bytes, pos, b':')?;
            let raw = take_until(bytes, pos, b';')?;
            let n = std::str::from_utf8(raw).ok()?.parse::<f64>().ok()?;
            Some(PhpValue::Float(n))
        }
        b's' => {
            expect_byte(bytes, pos, b':')?;
            let len_raw = take_until(bytes, pos, b':')?;
            let len = std::str::from_utf8(len_raw).ok()?.parse::<usize>().ok()?;
            expect_byte(bytes, pos, b'"')?;
            if *pos + len > bytes.len() {
                return None;
            }
            let content = &bytes[*pos..*pos + len];
            *pos += len;
            expect_byte(bytes, pos, b'"')?;
            expect_byte(bytes, pos, b';')?;
            Some(PhpValue::String(
                String::from_utf8_lossy(content).into_owned(),
            ))
        }
        b'a' => {
            expect_byte(bytes, pos, b':')?;
            let count_raw = take_until(bytes, pos, b':')?;
            let count = std::str::from_utf8(count_raw).ok()?.parse::<usize>().ok()?;
            if count > 100_000 {
                return None;
            }
            expect_byte(bytes, pos, b'{')?;
            let mut entries = Vec::with_capacity(count.min(256));
            for _ in 0..count {
                let k = parse_value(bytes, pos, depth + 1)?;
                let v = parse_value(bytes, pos, depth + 1)?;
                entries.push((k, v));
            }
            expect_byte(bytes, pos, b'}')?;
            Some(PhpValue::Array(entries))
        }
        b'O' => {
            // Skip PHP object safely as an associative array of its properties.
            expect_byte(bytes, pos, b':')?;
            let name_len_raw = take_until(bytes, pos, b':')?;
            let name_len = std::str::from_utf8(name_len_raw)
                .ok()?
                .parse::<usize>()
                .ok()?;
            expect_byte(bytes, pos, b'"')?;
            if *pos + name_len > bytes.len() {
                return None;
            }
            *pos += name_len;
            expect_byte(bytes, pos, b'"')?;
            expect_byte(bytes, pos, b':')?;
            let count_raw = take_until(bytes, pos, b':')?;
            let count = std::str::from_utf8(count_raw).ok()?.parse::<usize>().ok()?;
            if count > 100_000 {
                return None;
            }
            expect_byte(bytes, pos, b'{')?;
            let mut entries = Vec::with_capacity(count.min(64));
            for _ in 0..count {
                let k = parse_value(bytes, pos, depth + 1)?;
                let v = parse_value(bytes, pos, depth + 1)?;
                entries.push((k, v));
            }
            expect_byte(bytes, pos, b'}')?;
            Some(PhpValue::Array(entries))
        }
        _ => None,
    }
}

fn expect_byte(bytes: &[u8], pos: &mut usize, expected: u8) -> Option<()> {
    if *bytes.get(*pos)? == expected {
        *pos += 1;
        Some(())
    } else {
        None
    }
}

fn take_until<'a>(bytes: &'a [u8], pos: &mut usize, delim: u8) -> Option<&'a [u8]> {
    let start = *pos;
    while *pos < bytes.len() {
        if bytes[*pos] == delim {
            let slice = &bytes[start..*pos];
            *pos += 1;
            return Some(slice);
        }
        *pos += 1;
    }
    None
}

pub fn serialize(value: &PhpValue) -> String {
    let mut out = String::new();
    write_serialized(value, &mut out);
    out
}

fn write_serialized(value: &PhpValue, out: &mut String) {
    match value {
        PhpValue::Null => out.push_str("N;"),
        PhpValue::Bool(b) => out.push_str(if *b { "b:1;" } else { "b:0;" }),
        PhpValue::Int(i) => {
            out.push_str("i:");
            out.push_str(&i.to_string());
            out.push(';');
        }
        PhpValue::Float(f) => {
            out.push_str("d:");
            out.push_str(&f.to_string());
            out.push(';');
        }
        PhpValue::String(s) => {
            out.push_str("s:");
            out.push_str(&s.len().to_string());
            out.push_str(":\"");
            out.push_str(s);
            out.push_str("\";");
        }
        PhpValue::Array(entries) => {
            out.push_str("a:");
            out.push_str(&entries.len().to_string());
            out.push_str(":{");
            for (k, v) in entries {
                write_serialized(k, out);
                write_serialized(v, out);
            }
            out.push('}');
        }
    }
}

pub fn serialize_string_list(items: &[String]) -> String {
    let entries = items
        .iter()
        .enumerate()
        .map(|(i, s)| (PhpValue::Int(i as i64), PhpValue::String(s.clone())))
        .collect();
    serialize(&PhpValue::Array(entries))
}

pub fn serialize_int_map(map: &BTreeMap<i64, String>) -> String {
    let entries = map
        .iter()
        .map(|(k, v)| (PhpValue::Int(*k), PhpValue::String(v.clone())))
        .collect();
    serialize(&PhpValue::Array(entries))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parses_wordpress_capabilities_and_usergroups() {
        let caps = unserialize(r#"a:2:{s:13:"administrator";b:1;s:19:"private_side_viewer";b:1;}"#)
            .unwrap();
        assert_eq!(
            caps.get("administrator").and_then(PhpValue::as_bool),
            Some(true)
        );
        assert_eq!(
            caps.get("private_side_viewer").and_then(PhpValue::as_bool),
            Some(true)
        );

        let groups = unserialize(r#"a:3:{i:0;s:1:"6";i:1;s:1:"7";i:2;s:1:"8";}"#).unwrap();
        assert_eq!(groups.as_i64_vec(), vec![6, 7, 8]);
    }

    #[test]
    fn roundtrips_utf8_uploads_and_unread_map() {
        let files = vec!["case-brief.pdf".to_owned(), "héllo-🎉.png".to_owned()];
        let encoded = serialize_string_list(&files);
        let decoded = unserialize(&encoded).unwrap();
        assert_eq!(decoded.as_string_vec(), files);

        let mut unread = BTreeMap::new();
        unread.insert(42, "2026-12-08 01:00:00".to_owned());
        let enc_map = serialize_int_map(&unread);
        let dec_map = unserialize(&enc_map).unwrap();
        assert_eq!(dec_map.as_array().unwrap().len(), 1);
    }

    #[test]
    fn rejects_malformed_or_deeply_nested_payloads() {
        assert!(unserialize("s:999:\"short\";").is_none());
        assert!(unserialize("a:1000000:{}").is_none());
        assert!(unserialize("garbage").is_none());
    }
}
