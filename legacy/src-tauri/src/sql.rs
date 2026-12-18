//! Small SQL helpers shared by the entities (port of `src/lib/backend/sql.ts`): running a query,
//! and converting SQLite storage to the JSON shapes of `src/lib/types.ts`.

use chrono::NaiveDateTime;
use rusqlite::types::Value as SqlValue;
use rusqlite::{Connection, OptionalExtension, Params, Row};
use serde_json::Value;

use crate::error::{AppError, AppResult};
use crate::models::Equipment;

/// Every row of a query.
pub fn all<T, P: Params>(
    conn: &Connection,
    sql: &str,
    params: P,
    map: impl FnMut(&Row) -> rusqlite::Result<T>,
) -> AppResult<Vec<T>> {
    let mut stmt = conn.prepare(sql)?;
    let rows = stmt
        .query_map(params, map)?
        .collect::<Result<Vec<_>, _>>()?;
    Ok(rows)
}

/// The row of a query, `not_found` when there is none.
pub fn one<T, P: Params>(
    conn: &Connection,
    sql: &str,
    params: P,
    map: impl FnOnce(&Row) -> rusqlite::Result<T>,
) -> AppResult<T> {
    conn.query_row(sql, params, map)
        .optional()?
        .ok_or_else(AppError::not_found)
}

/// The query returns at least one row.
pub fn exists<P: Params>(conn: &Connection, sql: &str, params: P) -> AppResult<bool> {
    Ok(conn
        .query_row(sql, params, |_| Ok(()))
        .optional()?
        .is_some())
}

/// The integer of a `SELECT COUNT(*) ...`.
pub fn count<P: Params>(conn: &Connection, sql: &str, params: P) -> AppResult<i64> {
    Ok(conn.query_row(sql, params, |r| r.get(0))?)
}

/// A DB datetime column, in its API form `YYYY-MM-DDTHH:MM:SS`.
pub fn api_datetime(row: &Row, column: &str) -> rusqlite::Result<String> {
    Ok(db_to_api_datetime(&row.get::<_, String>(column)?))
}

pub const DB_DATETIME: &str = "%Y-%m-%d %H:%M:%S";

/// Local wall-clock datetime as stored in SQLite: `YYYY-MM-DD HH:MM:SS`.
pub fn format_db_datetime(date: &NaiveDateTime) -> String {
    date.format(DB_DATETIME).to_string()
}

/// `YYYY-MM-DDTHH:mm[:ss]` (API, `T` or space) → `YYYY-MM-DD HH:MM:SS` (DB), `None` when invalid.
pub fn api_to_db_datetime(value: &str) -> Option<String> {
    parse_api_datetime(value).map(|d| format_db_datetime(&d))
}

pub fn parse_api_datetime(value: &str) -> Option<NaiveDateTime> {
    let bytes = value.as_bytes();
    // Same shape as the TS regex `^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(?::(\d{2}))?$`.
    if !(bytes.len() == 16 || bytes.len() == 19) || !(bytes[10] == b'T' || bytes[10] == b' ') {
        return None;
    }
    let normalised = format!(
        "{} {}{}",
        &value[..10],
        &value[11..16],
        if value.len() == 16 {
            ":00"
        } else {
            &value[16..]
        }
    );
    let digits_ok = normalised
        .char_indices()
        .all(|(i, c)| matches!(i, 4 | 7 | 10 | 13 | 16) || c.is_ascii_digit());
    if !digits_ok {
        return None;
    }
    NaiveDateTime::parse_from_str(&normalised, DB_DATETIME).ok()
}

pub fn parse_db_datetime(value: &str) -> Option<NaiveDateTime> {
    NaiveDateTime::parse_from_str(value, DB_DATETIME).ok()
}

/// `YYYY-MM-DD HH:MM:SS` (DB) → `YYYY-MM-DDTHH:MM:SS` (API).
pub fn db_to_api_datetime(value: &str) -> String {
    value.replacen(' ', "T", 1)
}

/// A nullable DB datetime (`checked_in_at`...), in its API form.
pub fn nullable_api_datetime(value: Option<String>) -> Option<String> {
    value.map(|v| db_to_api_datetime(&v))
}

pub fn new_id() -> String {
    uuid::Uuid::new_v4().to_string()
}

/// Splits a `GROUP_CONCAT(..., ',')` of ids; ids never contain commas.
pub fn split_ids(value: Option<String>) -> Vec<String> {
    match value {
        Some(v) if !v.is_empty() => v.split(',').map(str::to_string).collect(),
        _ => Vec::new(),
    }
}

/// Decodes an equipment JSON column (`{}` when invalid, like the TS `parseJson` fallback).
pub fn parse_equipment(value: &str) -> Equipment {
    serde_json::from_str(value).unwrap_or_default()
}

pub fn equipment_json(value: &Equipment) -> String {
    serde_json::to_string(value).unwrap_or_else(|_| "{}".to_string())
}

/// Converts a JSON value to an SQL value (fixtures).
pub fn json_to_sql(value: &Value) -> SqlValue {
    match value {
        Value::Null => SqlValue::Null,
        Value::Bool(b) => SqlValue::Integer(i64::from(*b)),
        Value::Number(n) => match n.as_i64() {
            Some(i) => SqlValue::Integer(i),
            None => SqlValue::Real(n.as_f64().unwrap_or_default()),
        },
        Value::String(s) => SqlValue::Text(s.clone()),
        other => SqlValue::Text(other.to_string()),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn converts_api_datetimes() {
        assert_eq!(
            api_to_db_datetime("2026-03-01T08:30"),
            Some("2026-03-01 08:30:00".into())
        );
        assert_eq!(
            api_to_db_datetime("2026-03-01T08:30:15"),
            Some("2026-03-01 08:30:15".into())
        );
        assert_eq!(
            api_to_db_datetime("2026-03-01 08:30:15"),
            Some("2026-03-01 08:30:15".into())
        );
        assert_eq!(api_to_db_datetime("2026-02-30T08:30"), None);
        assert_eq!(api_to_db_datetime("2026-03-01"), None);
        assert_eq!(api_to_db_datetime("2026-03-01T8:30"), None);
        assert_eq!(api_to_db_datetime("2026-03-01T08:30:15Z"), None);
        assert_eq!(api_to_db_datetime("2026-03-01T08:3a"), None);
        assert_eq!(
            db_to_api_datetime("2026-03-01 08:30:00"),
            "2026-03-01T08:30:00"
        );
    }

    #[test]
    fn splits_ids() {
        assert_eq!(split_ids(Some("a,b".into())), vec!["a", "b"]);
        assert!(split_ids(Some(String::new())).is_empty());
        assert!(split_ids(None).is_empty());
    }
}
