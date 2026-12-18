//! Users: the current user, the creators pickers and the accounts created by the public forms
//! (port of the user parts of `src/lib/backend/commands/*.ts`; legacy `src/Entity/User.php`).

use chrono::NaiveDateTime;
use rusqlite::{params, Connection, Row};
use serde::{Deserialize, Serialize};

use crate::error::{AppResult, Violation};
use crate::models::{Id, Ref};
use crate::permissions::is_admin;
use crate::search::search_terms;
use crate::sql::{all, exists, format_db_datetime, new_id};
use crate::validation::js_trim;

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct CurrentUser {
    pub id: Id,
    pub username: String,
    pub email: String,
    pub roles: Vec<String>,
    pub locale: String,
    pub timezone: String,
    pub is_admin: bool,
}

/// Fewest characters (trimmed search) before `list_user_options` suggests users to an admin.
pub const OPTIONS_MIN_SEARCH: usize = 2;

/// `{ id, name: "username (email)" }` (User::__toString, BR-050) of `SELECT id, username, email`.
pub fn label_ref(row: &Row) -> rusqlite::Result<Ref> {
    let username: String = row.get(1)?;
    let email: String = row.get(2)?;
    Ok(Ref {
        id: row.get(0)?,
        name: format!("{username} ({email})"),
    })
}

/// Creators picker (D-3 / OQ-004, QUIRKS-1 Q-22): admins get up to 10 suggestions once they typed
/// at least 2 characters (list search rules on username and e-mail), by username; other users
/// must type an exact username or e-mail (case-insensitive) and get at most that user.
pub fn options(conn: &Connection, user: &CurrentUser, search: &str) -> AppResult<Vec<Ref>> {
    let search = js_trim(search);
    if is_admin(Some(user)) {
        if search.chars().count() < OPTIONS_MIN_SEARCH || search_terms(search).is_empty() {
            return Ok(Vec::new());
        }
        return all(
            conn,
            "SELECT id, username, email FROM users
             WHERE search_match(?1, username, email)
             ORDER BY username COLLATE NOCASE, id LIMIT 10",
            [search],
            label_ref,
        );
    }
    if search.is_empty() {
        return Ok(Vec::new());
    }
    all(
        conn,
        "SELECT id, username, email FROM users
         WHERE username = ?1 COLLATE NOCASE OR email = ?1 COLLATE NOCASE
         ORDER BY username, id LIMIT 1",
        [search],
        label_ref,
    )
}

/// Validates the `creator_ids` of a payload (existing users, `validators.user_not_found`
/// otherwise) and returns the final list: trimmed, de-duplicated, and a non-admin author is always
/// included (BR-024; OQ-007: also on update).
pub fn resolve_creator_ids(
    conn: &Connection,
    user: &CurrentUser,
    ids: &[String],
    violations: &mut Vec<Violation>,
) -> AppResult<Vec<String>> {
    let mut unique: Vec<String> = Vec::new();
    for id in ids {
        let id = js_trim(id);
        if !id.is_empty() && !unique.iter().any(|u| u == id) {
            unique.push(id.to_string());
        }
    }
    for id in &unique {
        if !exists(conn, "SELECT 1 FROM users WHERE id = ?1", [id])? {
            violations.push(Violation::new("creator_ids", "validators.user_not_found"));
            break;
        }
    }
    if !is_admin(Some(user)) && !unique.contains(&user.id) {
        unique.push(user.id.clone());
    }
    Ok(unique)
}

/// Whether a user has this e-mail (case-insensitive).
pub fn email_exists(conn: &Connection, email: &str) -> AppResult<bool> {
    exists(
        conn,
        "SELECT 1 FROM users WHERE email = ?1 COLLATE NOCASE",
        [email],
    )
}

/// The e-mail of the user is confirmed (BR-011).
pub fn email_confirmed(conn: &Connection, user_id: &str) -> AppResult<bool> {
    exists(
        conn,
        "SELECT 1 FROM users WHERE id = ?1 AND email_confirmed_at IS NOT NULL",
        [user_id],
    )
}

/// BR-030 / OQ-019: creates the account of an unknown e-mail given in a public form, without
/// password nor confirmed e-mail. Its username is the local part of the e-mail (at most 170
/// UTF-16 units), made unique with `-1`, `-2`...
pub fn create_for_email(
    conn: &Connection,
    email: &str,
    locale: &str,
    now: &NaiveDateTime,
) -> AppResult<String> {
    let local = truncate_utf16(email.split('@').next().unwrap_or_default(), 170);
    let base = if local.is_empty() { "user" } else { local };
    let mut username = base.to_string();
    let mut i = 1;
    while exists(
        conn,
        "SELECT 1 FROM users WHERE username = ?1 COLLATE NOCASE",
        [&username],
    )? {
        username = format!("{base}-{i}");
        i += 1;
    }
    let id = new_id();
    conn.execute(
        "INSERT INTO users (id, username, email, roles, password, password_set, email_confirmed_at,
             locale, created_at, updated_at)
         VALUES (?1, ?2, ?3, '[]', '', 0, NULL, ?4, ?5, ?5)",
        params![id, username, email, locale, format_db_datetime(now)],
    )?;
    Ok(id)
}

/// The longest prefix of `value` that fits in `max` UTF-16 code units: the length the TS
/// `String.prototype.slice` counts in (a character outside the BMP counts for 2). A surrogate pair
/// that would be cut is dropped whole (TS would keep its lone high surrogate, which is not valid
/// UTF-8 and cannot be stored as is).
pub fn truncate_utf16(value: &str, max: usize) -> &str {
    let mut units = 0;
    for (index, c) in value.char_indices() {
        units += c.len_utf16();
        if units > max {
            return &value[..index];
        }
    }
    value
}

#[cfg(test)]
mod tests {
    use super::truncate_utf16;

    #[test]
    fn truncates_in_utf16_code_units_like_js_slice() {
        assert_eq!(truncate_utf16("abc", 170), "abc");
        assert_eq!(truncate_utf16("abcdef", 3), "abc");
        // BMP characters count for one unit, even when they take several UTF-8 bytes.
        assert_eq!(truncate_utf16("éàü", 2), "éà");
        let long_bmp = "é".repeat(200);
        assert_eq!(truncate_utf16(&long_bmp, 170).chars().count(), 170);
        // Astral characters count for two units (`"😀".length === 2` in JS).
        let emojis = "😀".repeat(100);
        assert_eq!(truncate_utf16(&emojis, 170).chars().count(), 85);
        // A pair that would be cut is dropped whole.
        assert_eq!(truncate_utf16("a😀", 2), "a");
    }
}
