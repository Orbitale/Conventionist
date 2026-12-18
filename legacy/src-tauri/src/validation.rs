//! Port of `src/lib/backend/validation.ts` (Symfony constraints of the legacy entities). Every
//! helper appends `Violation`s whose `message` is a `validators.*` i18n key; `collect()` turns
//! them into one `validation_failed` error.

use serde_json::Value;

use crate::args::Args;
use crate::error::{AppError, AppResult, Violation};
use crate::models::Equipment;
use crate::sql::api_to_db_datetime;

pub const MAX_STRING_LENGTH: usize = 255;
pub const MAX_MAP_IMAGE_BYTES: usize = 5 * 1024 * 1024;
pub const MAP_IMAGE_TYPES: [&str; 3] = ["image/jpeg", "image/png", "image/gif"];

pub fn collect(violations: Vec<Violation>) -> AppResult<()> {
    if violations.is_empty() {
        Ok(())
    } else {
        Err(AppError::validation(violations))
    }
}

/// JS `String.length` counts UTF-16 code units.
fn js_length(value: &str) -> usize {
    value.encode_utf16().count()
}

/// JS `WhiteSpace` + `LineTerminator` (what `String.prototype.trim` strips and the regex `\s`
/// matches). Differs from `char::is_whitespace` (Unicode `White_Space`): U+FEFF is JS whitespace
/// but not Unicode whitespace, U+0085 (NEL) is Unicode whitespace but not JS whitespace.
pub fn is_js_whitespace(c: char) -> bool {
    c == '\u{feff}' || (c != '\u{85}' && c.is_whitespace())
}

/// Trims like JS `String.prototype.trim`.
pub fn js_trim(value: &str) -> &str {
    value.trim_matches(is_js_whitespace)
}

pub fn check_length(field: &str, value: &str, violations: &mut Vec<Violation>) {
    if js_length(value) > MAX_STRING_LENGTH {
        violations.push(
            Violation::new(field, "validators.too_long").with_param("max", MAX_STRING_LENGTH),
        );
    }
}

/// `Assert\NotBlank` + VARCHAR(255). Returns the trimmed value (`validators.name_blank` by default).
pub fn required_text(
    payload: &Args,
    field: &str,
    violations: &mut Vec<Violation>,
    message: Option<&str>,
) -> AppResult<String> {
    let value = payload.string(field, Some(""))?;
    Ok(required_text_value(field, &value, violations, message))
}

/// [`required_text`] on an already read string (a typed top-level parameter such as the `name`
/// of `copy_venue`): trimmed, blank → `message` (`validators.name_blank` by default), > 255 →
/// `validators.too_long`.
pub fn required_text_value(
    field: &str,
    value: &str,
    violations: &mut Vec<Violation>,
    message: Option<&str>,
) -> String {
    let value = js_trim(value).to_string();
    if value.is_empty() {
        violations.push(Violation::new(
            field,
            message.unwrap_or("validators.name_blank"),
        ));
    } else {
        check_length(field, &value, violations);
    }
    value
}

/// Optional VARCHAR(255): trimmed, blank → `None`.
pub fn nullable_text(
    payload: &Args,
    field: &str,
    violations: &mut Vec<Violation>,
) -> AppResult<Option<String>> {
    let value = payload.optional_string(field)?.unwrap_or_default();
    let value = js_trim(&value);
    if value.is_empty() {
        return Ok(None);
    }
    check_length(field, value, violations);
    Ok(Some(value.to_string()))
}

/// BR-055 `Email(mode: strict)` (F-26), same rule as the TS `isValidEmail` (COMMANDS.md §1.1):
/// ASCII dot-atom local part (1..64), one `@`, at least two LDH labels (1..63 each, no leading or
/// trailing `-`), whole ≤ 254. Quoted local parts, comments and IP literals are refused.
pub fn is_valid_email(value: &str) -> bool {
    if value.len() > 254 || !value.is_ascii() {
        return false;
    }
    let Some((local, domain)) = value.split_once('@') else {
        return false;
    };
    let atom_char = |c: char| c.is_ascii_alphanumeric() || "!#$%&'*+/=?^_`{|}~-".contains(c);
    let local_ok = local.len() <= 64
        && local
            .split('.')
            .all(|atom| !atom.is_empty() && atom.chars().all(atom_char));
    let label_ok = |label: &str| {
        (1..=63).contains(&label.len())
            && label.chars().all(|c| c.is_ascii_alphanumeric() || c == '-')
            && !label.starts_with('-')
            && !label.ends_with('-')
    };
    let labels: Vec<&str> = domain.split('.').collect();
    local_ok && labels.len() >= 2 && labels.iter().all(|l| label_ok(l))
}

/// `Assert\Email(mode: 'strict')` on a nullable field.
pub fn validate_email(field: &str, value: Option<&str>, violations: &mut Vec<Violation>) {
    if let Some(v) = value {
        if !is_valid_email(v) {
            violations.push(Violation::new(field, "validators.email_invalid"));
        }
    }
}

#[derive(Debug, Clone, PartialEq)]
pub struct MapImage {
    pub image: String,
    pub width: i64,
    pub height: i64,
    pub mime_type: String,
}

/// Port of `validateMapImage`: data URL of a JPEG/PNG/GIF ≤ 5 MB whose bytes match the declared
/// type; dimensions read from the header when possible, else the client's ones (F-29).
pub fn validate_map_image(
    image: Option<&str>,
    width: Option<i64>,
    height: Option<i64>,
    violations: &mut Vec<Violation>,
) -> Option<MapImage> {
    let image = image.filter(|i| !i.is_empty())?;
    let parsed = image.strip_prefix("data:").and_then(|rest| {
        let (mime, data) = rest.split_once(";base64,")?;
        let mime_ok = mime
            .strip_prefix("image/")
            .is_some_and(|t| !t.is_empty() && t.chars().all(|c| c.is_ascii_lowercase()));
        let body = data.trim_end_matches('=');
        let padding = data.len() - body.len();
        let data_ok = !body.is_empty()
            && padding <= 2
            && body
                .chars()
                .all(|c| c.is_ascii_alphanumeric() || c == '+' || c == '/');
        (mime_ok && data_ok).then_some((mime, data, padding))
    });
    let Some((mime, data, padding)) = parsed.filter(|(m, _, _)| MAP_IMAGE_TYPES.contains(m)) else {
        violations.push(Violation::new("map_image", "validators.image_invalid"));
        return None;
    };
    let bytes = (data.len() * 3 / 4).saturating_sub(padding);
    if bytes > MAX_MAP_IMAGE_BYTES {
        violations.push(
            Violation::new("map_image", "validators.image_too_large").with_param("max", "5 MB"),
        );
        return None;
    }
    // F-29: the decoded bytes must match the declared type; the header's dimensions win over the
    // ones measured by the client.
    let header = decode_base64_prefix(data, 64 * 1024);
    if !header.as_deref().is_some_and(|h| has_image_magic(mime, h)) {
        violations.push(Violation::new("map_image", "validators.image_invalid"));
        return None;
    }
    let (width, height) = match header.as_deref().and_then(|h| image_size(mime, h)) {
        Some((w, h)) => (Some(w), Some(h)),
        None => (width, height),
    };
    match (width, height) {
        (Some(w), Some(h)) if w >= 1 && h >= 1 => Some(MapImage {
            image: image.to_string(),
            width: w,
            height: h,
            mime_type: mime.to_string(),
        }),
        _ => {
            violations.push(Violation::new(
                "map_image",
                "validators.map_dimensions_invalid",
            ));
            None
        }
    }
}

/// Decodes the first `max_bytes` bytes of a base64 string (enough for the image headers), like the
/// TS `atob(base64.slice(0, ceil(max_bytes / 3) * 4))`: `None` where `atob` would throw (a length
/// of 4n+1 once the padding of a 4n-long input is removed, or a `=` anywhere else).
fn decode_base64_prefix(base64: &str, max_bytes: usize) -> Option<Vec<u8>> {
    let chunk = &base64.as_bytes()[..base64.len().min(max_bytes.div_ceil(3) * 4)];
    let mut chunk = chunk;
    if chunk.len().is_multiple_of(4) {
        for _ in 0..2 {
            if let Some(rest) = chunk.strip_suffix(b"=") {
                chunk = rest;
            }
        }
    }
    if chunk.len() % 4 == 1 {
        return None;
    }
    let sextet = |c: u8| -> Option<u32> {
        Some(match c {
            b'A'..=b'Z' => c - b'A',
            b'a'..=b'z' => c - b'a' + 26,
            b'0'..=b'9' => c - b'0' + 52,
            b'+' => 62,
            b'/' => 63,
            _ => return None,
        } as u32)
    };
    let mut bytes = Vec::with_capacity(chunk.len() / 4 * 3 + 2);
    for group in chunk.chunks(4) {
        let mut acc = 0u32;
        for &c in group {
            acc = (acc << 6) | sextet(c)?;
        }
        acc <<= 6 * (4 - group.len() as u32);
        let decoded = [(acc >> 16) as u8, (acc >> 8) as u8, acc as u8];
        bytes.extend_from_slice(&decoded[..group.len() - 1]);
    }
    Some(bytes)
}

const PNG_MAGIC: [u8; 8] = [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a];

/// The decoded bytes start with the magic number of the declared MIME type (F-29).
pub fn has_image_magic(mime: &str, bytes: &[u8]) -> bool {
    match mime {
        "image/png" => bytes.starts_with(&PNG_MAGIC),
        "image/gif" => bytes.starts_with(b"GIF87a") || bytes.starts_with(b"GIF89a"),
        "image/jpeg" => bytes.starts_with(&[0xff, 0xd8, 0xff]),
        _ => false,
    }
}

/// `(width, height)` read from the image header (PNG IHDR, GIF logical screen, JPEG SOFn), or
/// `None` when the header is truncated. Same algorithm as the TS `imageSize` (COMMANDS.md §3.1).
pub fn image_size(mime: &str, bytes: &[u8]) -> Option<(i64, i64)> {
    let u16be = |i: usize| i64::from(u16::from_be_bytes([bytes[i], bytes[i + 1]]));
    let u16le = |i: usize| i64::from(u16::from_le_bytes([bytes[i], bytes[i + 1]]));
    let u32be = |i: usize| {
        i64::from(u32::from_be_bytes([
            bytes[i],
            bytes[i + 1],
            bytes[i + 2],
            bytes[i + 3],
        ]))
    };
    match mime {
        "image/png" => {
            // Signature (8) + IHDR length (4) + "IHDR" (4) + width (4) + height (4).
            (bytes.len() >= 24 && &bytes[12..16] == b"IHDR").then(|| (u32be(16), u32be(20)))
        }
        "image/gif" => (bytes.len() >= 10).then(|| (u16le(6), u16le(8))),
        "image/jpeg" => {
            let mut offset = 2;
            while offset + 4 <= bytes.len() {
                if bytes[offset] != 0xff {
                    return None;
                }
                let marker = bytes[offset + 1];
                if marker == 0xff {
                    offset += 1; // fill byte
                    continue;
                }
                if marker == 0xd8 || marker == 0x01 || (0xd0..=0xd7).contains(&marker) {
                    offset += 2; // markers without a length
                    continue;
                }
                let length = u16be(offset + 2) as usize;
                let is_sof =
                    (0xc0..=0xcf).contains(&marker) && ![0xc4, 0xc8, 0xcc].contains(&marker);
                if is_sof {
                    return (offset + 9 <= bytes.len())
                        .then(|| (u16be(offset + 7), u16be(offset + 5)));
                }
                if marker == 0xd9 || marker == 0xda || length < 2 {
                    return None;
                }
                offset += 2 + length;
            }
            None
        }
        _ => None,
    }
}

/// Runs `validate` and prefixes the `field` of the violations it adds (nested payloads).
pub fn with_prefix<T>(
    prefix: &str,
    violations: &mut Vec<Violation>,
    validate: impl FnOnce(&mut Vec<Violation>) -> AppResult<T>,
) -> AppResult<T> {
    let mut local = Vec::new();
    let result = validate(&mut local)?;
    violations.extend(local.into_iter().map(|mut v| {
        v.field = format!("{prefix}{}", v.field);
        v
    }));
    Ok(result)
}

fn safe_int(value: &Value) -> Option<i64> {
    const MAX_SAFE: f64 = 9_007_199_254_740_991.0;
    let f = value.as_f64()?;
    (f.fract() == 0.0 && f.abs() <= MAX_SAFE).then_some(f as i64)
}

/// Optional non-negative integer: `null`/missing → `None`; numbers that are not integers ≥ 0 →
/// `validators.integer_invalid`; other JSON types → `invalid_params`.
pub fn optional_positive_integer(
    payload: &Args,
    field: &str,
    violations: &mut Vec<Violation>,
) -> AppResult<Option<i64>> {
    match payload.value(field) {
        None | Some(Value::Null) => Ok(None),
        Some(v) if !v.is_number() => payload.optional_integer(field),
        Some(v) => match safe_int(v).filter(|i| *i >= 0) {
            Some(i) => Ok(Some(i)),
            None => {
                violations.push(Violation::new(field, "validators.integer_invalid"));
                Ok(None)
            }
        },
    }
}

/// Integer ≥ `min`: `validators.integer_min` with `{min}`.
pub fn integer_at_least(
    payload: &Args,
    field: &str,
    min: i64,
    violations: &mut Vec<Violation>,
    fallback: Option<i64>,
) -> AppResult<i64> {
    let value = match payload.value(field) {
        None => fallback.map(Value::from),
        Some(v) => Some(v.clone()),
    };
    let Some(Value::Number(number)) = value else {
        return payload.integer(field, None);
    };
    let as_value = Value::Number(number.clone());
    match safe_int(&as_value) {
        Some(i) if i >= min => Ok(i),
        other => {
            violations.push(Violation::new(field, "validators.integer_min").with_param("min", min));
            Ok(other.unwrap_or_else(|| number.as_f64().unwrap_or_default() as i64))
        }
    }
}

/// Equipment map (BR-037): `{ name: quantity }`, names trimmed and non-blank (≤ 255), quantities
/// integers ≥ 0, otherwise `validators.equipment_invalid`. Missing/null → `{}`; a non-object →
/// `invalid_params`.
pub fn equipment(
    payload: &Args,
    field: &str,
    violations: &mut Vec<Violation>,
) -> AppResult<Equipment> {
    let map = match payload.value(field) {
        None | Some(Value::Null) => return Ok(Equipment::new()),
        Some(Value::Object(map)) => map,
        // `object()` fails on non-objects with the TS `invalid_params` message.
        Some(_) => return payload.object(field).map(|_| Equipment::new()),
    };
    let mut result = Equipment::new();
    let mut valid = true;
    for (name, quantity) in map {
        let key = js_trim(name);
        match safe_int(quantity).filter(|q| *q >= 0 && quantity.is_number()) {
            Some(q) if !key.is_empty() && js_length(key) <= MAX_STRING_LENGTH => {
                result.insert(key.to_string(), Value::from(q));
            }
            _ => valid = false,
        }
    }
    if !valid {
        violations.push(Violation::new(field, "validators.equipment_invalid"));
    }
    Ok(result)
}

/// Required datetime `YYYY-MM-DDTHH:mm[:ss]`: the DB form, or `None` after adding a violation:
/// missing, `null`, `""` or blank → `validators.datetime_blank` (QUIRKS-1 Q-21), unparsable →
/// `validators.datetime_invalid`. A non-string (other than null) → `invalid_params`.
pub fn required_datetime(
    payload: &Args,
    field: &str,
    violations: &mut Vec<Violation>,
) -> AppResult<Option<String>> {
    let text = match payload.value(field) {
        None | Some(Value::Null) => None,
        Some(Value::String(s)) => Some(s.as_str()),
        Some(_) => {
            payload.string(field, None)?;
            None
        }
    };
    Ok(required_datetime_value(field, text, violations))
}

/// [`required_datetime`] on an already read value (typed top-level parameters such as the
/// `startsAt` of `create_time_slot_from_calendar`): `None` (missing or `null`) or blank →
/// `validators.datetime_blank`, unparsable → `validators.datetime_invalid`.
pub fn required_datetime_value(
    field: &str,
    value: Option<&str>,
    violations: &mut Vec<Violation>,
) -> Option<String> {
    let text = js_trim(value.unwrap_or(""));
    if text.is_empty() {
        violations.push(Violation::new(field, "validators.datetime_blank"));
        return None;
    }
    let parsed = api_to_db_datetime(text);
    if parsed.is_none() {
        violations.push(Violation::new(field, "validators.datetime_invalid"));
    }
    parsed
}

/// BR-006: both sides get a violation when `starts_at >= ends_at` (DB datetimes compare as text).
pub fn validate_date_range(
    starts_at: Option<&str>,
    ends_at: Option<&str>,
    violations: &mut Vec<Violation>,
) {
    if let (Some(s), Some(e)) = (starts_at, ends_at) {
        if s >= e {
            violations.push(Violation::new("starts_at", "validators.starts_before_ends"));
            violations.push(Violation::new("ends_at", "validators.ends_after_starts"));
        }
    }
}

/// Optional id reference: missing, `null` or `""` → `None`.
pub fn optional_id(payload: &Args, field: &str) -> AppResult<Option<String>> {
    Ok(normalize_id(payload.optional_string(field)?))
}

/// Optional id filter of a command parameter: trimmed, blank → `None` (same rule as
/// [`optional_id`]).
pub fn normalize_id(value: Option<String>) -> Option<String> {
    value
        .map(|v| js_trim(&v).to_string())
        .filter(|v| !v.is_empty())
}

/// Required id reference: missing/blank → `validators.required`.
pub fn required_id(
    payload: &Args,
    field: &str,
    violations: &mut Vec<Violation>,
) -> AppResult<String> {
    match optional_id(payload, field)? {
        Some(id) => Ok(id),
        None => {
            violations.push(Violation::new(field, "validators.required"));
            Ok(String::new())
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// Same cases as `validation.test.ts` "isValidEmail (BR-055 strict, F-26)".
    #[test]
    fn emails() {
        for email in [
            "a@b.co",
            "first.last+tag@example.com",
            "o'hara@sub.example.org",
            "local-admin@conventionist.localhost",
            "x@a-b.c",
            "first.last@sub.example.com",
        ] {
            assert!(is_valid_email(email), "{email} should be valid");
        }
        let long_local = format!("{}@x.y", "a".repeat(65));
        let long_label = format!("a@{}.y", "b".repeat(64));
        let long_total = format!("a@{}.fr", vec!["b".repeat(60); 5].join("."));
        for email in [
            "a\"b@x.y",
            "a b@x.y",
            "a@b",
            ".a@x.y",
            "a.@x.y",
            "a..b@x.y",
            "a@-x.y",
            "a@x-.y",
            "a@x..y",
            "a@@x.y",
            "é@x.y",
            "\u{feff}a@x.y",
            "a@[127.0.0.1]",
            "@b.c",
            "a\u{85}b@c.de",
            &long_local,
            &long_label,
            &long_total,
        ] {
            assert!(!is_valid_email(email), "{email} should be invalid");
        }
        assert!(is_valid_email(&format!("{}@x.y", "a".repeat(64))));
    }

    #[test]
    fn trims_like_javascript() {
        assert_eq!(js_trim("\u{feff}\t a b \u{a0}\u{3000}\n"), "a b");
        assert_eq!(js_trim("\u{85}a\u{85}"), "\u{85}a\u{85}");
        assert!(is_js_whitespace('\u{200a}'));
        assert!(!is_js_whitespace('\u{200b}'));
    }

    fn data_url(mime: &str, bytes: &[u8]) -> String {
        const ALPHABET: &[u8] = b"ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";
        let mut out = String::new();
        for chunk in bytes.chunks(3) {
            let b = [
                chunk[0],
                *chunk.get(1).unwrap_or(&0),
                *chunk.get(2).unwrap_or(&0),
            ];
            let n = (u32::from(b[0]) << 16) | (u32::from(b[1]) << 8) | u32::from(b[2]);
            for i in 0..4 {
                if i <= chunk.len() {
                    out.push(ALPHABET[(n >> (18 - 6 * i) & 63) as usize] as char);
                } else {
                    out.push('=');
                }
            }
        }
        format!("data:{mime};base64,{out}")
    }

    const PNG_1X1: &str = "data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=";
    /// GIF header, 300x200 (little-endian).
    const GIF: [u8; 13] = [
        b'G', b'I', b'F', b'8', b'9', b'a', 0x2c, 0x01, 0xc8, 0x00, 0, 0, 0,
    ];
    /// JPEG: SOI, APP0 (length 4), SOF0 with height 480 and width 640.
    const JPEG: [u8; 18] = [
        0xff, 0xd8, 0xff, 0xe0, 0x00, 0x04, 0x00, 0x00, 0xff, 0xc0, 0x00, 0x11, 0x08, 0x01, 0xe0,
        0x02, 0x80, 0x03,
    ];

    /// Same cases as `validation.test.ts` "map image headers (F-29)".
    #[test]
    fn map_image_headers() {
        assert!(has_image_magic("image/gif", &GIF));
        assert!(has_image_magic("image/jpeg", &JPEG));
        assert!(!has_image_magic("image/png", &GIF));
        assert!(!has_image_magic("image/jpeg", &GIF));
        assert_eq!(image_size("image/gif", &GIF), Some((300, 200)));
        assert_eq!(image_size("image/jpeg", &JPEG), Some((640, 480)));
        assert_eq!(image_size("image/jpeg", &JPEG[..12]), None);

        let mut v = Vec::new();
        let png = validate_map_image(Some(PNG_1X1), Some(800), Some(600), &mut v).unwrap();
        assert_eq!((png.width, png.height), (1, 1));
        let gif = validate_map_image(Some(&data_url("image/gif", &GIF)), None, None, &mut v);
        assert_eq!(
            gif.map(|m| (m.width, m.height, m.mime_type)),
            Some((300, 200, "image/gif".to_string()))
        );
        assert!(v.is_empty());

        let truncated = data_url("image/jpeg", &[0xff, 0xd8, 0xff]);
        let map = validate_map_image(Some(&truncated), Some(10), Some(20), &mut v).unwrap();
        assert_eq!((map.width, map.height), (10, 20));
        assert!(validate_map_image(Some(&truncated), None, None, &mut v).is_none());
        assert_eq!(
            v,
            vec![Violation::new(
                "map_image",
                "validators.map_dimensions_invalid"
            )]
        );

        let mut v = Vec::new();
        assert!(
            validate_map_image(Some(&data_url("image/png", &GIF)), Some(1), Some(1), &mut v)
                .is_none()
        );
        assert_eq!(
            v,
            vec![Violation::new("map_image", "validators.image_invalid")]
        );
    }

    #[test]
    fn decodes_base64_like_atob() {
        assert_eq!(decode_base64_prefix("QUJD", 10).unwrap(), b"ABC");
        assert_eq!(decode_base64_prefix("QUI=", 10).unwrap(), b"AB");
        assert_eq!(decode_base64_prefix("QUI", 10).unwrap(), b"AB");
        assert_eq!(decode_base64_prefix("QQ==", 10).unwrap(), b"A");
        assert!(decode_base64_prefix("QUJDR", 10).is_none());
        assert!(decode_base64_prefix("QQ=", 10).is_none());
        // Only the prefix is decoded.
        assert_eq!(decode_base64_prefix("QUJDREVG", 3).unwrap(), b"ABC");
    }

    #[test]
    fn map_images() {
        let png = "data:image/png;base64,iVBORw0KGgo=";
        let mut v = Vec::new();
        let map = validate_map_image(Some(png), Some(1), Some(2), &mut v).unwrap();
        assert_eq!(map.mime_type, "image/png");
        assert!(v.is_empty());
        assert!(validate_map_image(None, None, None, &mut v).is_none());
        assert!(validate_map_image(Some(""), None, None, &mut v).is_none());
        assert!(v.is_empty());
        validate_map_image(Some("data:image/svg;base64,AAAA"), Some(1), Some(1), &mut v);
        validate_map_image(Some("nope"), Some(1), Some(1), &mut v);
        validate_map_image(Some(png), None, Some(1), &mut v);
        let big = format!(
            "data:image/png;base64,{}",
            "A".repeat(MAX_MAP_IMAGE_BYTES / 3 * 4 + 8)
        );
        validate_map_image(Some(&big), Some(1), Some(1), &mut v);
        let messages: Vec<_> = v.iter().map(|v| v.message.as_str()).collect();
        assert_eq!(
            messages,
            vec![
                "validators.image_invalid",
                "validators.image_invalid",
                "validators.map_dimensions_invalid",
                "validators.image_too_large"
            ]
        );
    }

    #[test]
    fn nested_helpers() {
        use serde_json::json;
        let v = json!({ "n": -1, "m": 2, "s": "x", "e": { " Chairs ": 2, "": 1, "x": -1 }, "d": "2026-01-01T10:00", "bad": "2026-13-01T10:00", "a": 0 });
        let args = Args::new(&v).unwrap();
        let mut violations = Vec::new();
        assert_eq!(
            optional_positive_integer(&args, "n", &mut violations).unwrap(),
            None
        );
        assert_eq!(
            optional_positive_integer(&args, "m", &mut violations).unwrap(),
            Some(2)
        );
        assert!(optional_positive_integer(&args, "s", &mut violations).is_err());
        let equipment = equipment(&args, "e", &mut violations).unwrap();
        assert_eq!(
            serde_json::to_value(equipment).unwrap(),
            json!({ "Chairs": 2 })
        );
        assert_eq!(
            required_datetime(&args, "d", &mut violations)
                .unwrap()
                .as_deref(),
            Some("2026-01-01 10:00:00")
        );
        assert_eq!(
            required_datetime(&args, "bad", &mut violations).unwrap(),
            None
        );
        assert_eq!(
            integer_at_least(&args, "a", 1, &mut violations, None).unwrap(),
            0
        );
        assert_eq!(
            integer_at_least(&args, "missing", 1, &mut violations, Some(1)).unwrap(),
            1
        );
        assert!(integer_at_least(&args, "s", 1, &mut violations, None).is_err());
        validate_date_range(
            Some("2026-01-01 10:00:00"),
            Some("2026-01-01 10:00:00"),
            &mut violations,
        );
        let prefixed = with_prefix("floors.0.", &mut violations, |local| {
            local.push(Violation::new("name", "validators.name_blank"));
            Ok(())
        });
        assert!(prefixed.is_ok());
        let fields: Vec<_> = violations
            .iter()
            .map(|v| (v.field.as_str(), v.message.as_str()))
            .collect();
        assert_eq!(
            fields,
            vec![
                ("n", "validators.integer_invalid"),
                ("e", "validators.equipment_invalid"),
                ("bad", "validators.datetime_invalid"),
                ("a", "validators.integer_min"),
                ("starts_at", "validators.starts_before_ends"),
                ("ends_at", "validators.ends_after_starts"),
                ("floors.0.name", "validators.name_blank"),
            ]
        );
    }

    #[test]
    fn blank_datetimes_are_reported_as_blank() {
        let v = serde_json::json!({ "n": null, "e": "", "b": "  ", "x": "nope" });
        let args = Args::new(&v).unwrap();
        let mut violations = Vec::new();
        for field in ["missing", "n", "e", "b", "x"] {
            assert_eq!(
                required_datetime(&args, field, &mut violations).unwrap(),
                None
            );
        }
        assert_eq!(
            violations
                .iter()
                .map(|v| (v.field.as_str(), v.message.as_str()))
                .collect::<Vec<_>>(),
            vec![
                ("missing", "validators.datetime_blank"),
                ("n", "validators.datetime_blank"),
                ("e", "validators.datetime_blank"),
                ("b", "validators.datetime_blank"),
                ("x", "validators.datetime_invalid"),
            ]
        );
        let v = serde_json::json!({ "d": 3 });
        assert!(required_datetime(&Args::new(&v).unwrap(), "d", &mut violations).is_err());
    }

    #[test]
    fn lengths_count_utf16_units() {
        let mut v = Vec::new();
        check_length("name", &"é".repeat(255), &mut v);
        assert!(v.is_empty());
        check_length("name", &"é".repeat(256), &mut v);
        assert_eq!(v[0].params.as_ref().unwrap()["max"], 255);
    }
}
