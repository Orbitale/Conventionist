//! Loader of `database/fixtures/*.json` (format: `database/fixtures/README.md`), port of
//! `src/lib/backend/fixtures.ts` with exactly the same value conversions and placeholders.

use chrono::{Duration, NaiveDateTime, NaiveTime};
use rusqlite::types::Value as SqlValue;
use rusqlite::{params_from_iter, Connection};
use serde::Deserialize;
use serde_json::{Map, Value};

use crate::error::{AppError, AppResult};
use crate::sql::{format_db_datetime, json_to_sql};

pub const DEMO_FIXTURES_JSON: &str = include_str!("../../database/fixtures/demo.json");

#[derive(Debug, Clone, Deserialize)]
pub struct FixtureTable {
    pub table: String,
    pub rows: Vec<Map<String, Value>>,
}

#[derive(Debug, Clone, Deserialize)]
pub struct FixtureFile {
    pub version: i64,
    pub tables: Vec<FixtureTable>,
}

pub fn demo_fixtures() -> AppResult<FixtureFile> {
    serde_json::from_str(DEMO_FIXTURES_JSON).map_err(|e| {
        eprintln!("[conventionist] database/fixtures/demo.json is invalid: {e}");
        AppError::internal()
    })
}

/// `"$today+Nd HH:MM:SS"` / `"$today-Nd HH:MM:SS"`.
fn relative_date(value: &str, now: &NaiveDateTime) -> Option<NaiveDateTime> {
    let rest = value.strip_prefix("$today")?;
    let sign = match rest.chars().next()? {
        '+' => 1,
        '-' => -1,
        _ => return None,
    };
    let (days, time) = rest[1..].split_once("d ")?;
    if days.is_empty() || !days.chars().all(|c| c.is_ascii_digit()) {
        return None;
    }
    let bytes = time.as_bytes();
    if bytes.len() != 8
        || bytes[2] != b':'
        || bytes[5] != b':'
        || !time
            .char_indices()
            .all(|(i, c)| i == 2 || i == 5 || c.is_ascii_digit())
    {
        return None;
    }
    let days: i64 = days.parse().ok()?;
    let time = NaiveTime::parse_from_str(time, "%H:%M:%S").ok()?;
    Some((now.date() + Duration::days(sign * days)).and_time(time))
}

pub fn resolve_fixture_value(value: &Value, now: &NaiveDateTime) -> SqlValue {
    if let Value::String(s) = value {
        if s == "$now" {
            return SqlValue::Text(format_db_datetime(now));
        }
        if let Some(date) = relative_date(s, now) {
            return SqlValue::Text(format_db_datetime(&date));
        }
    }
    json_to_sql(value)
}

fn assert_identifier(name: &str) -> AppResult<&str> {
    let mut chars = name.chars();
    let valid = chars
        .next()
        .is_some_and(|c| c.is_ascii_lowercase() || c == '_')
        && chars.all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || c == '_');
    if valid {
        Ok(name)
    } else {
        eprintln!("[conventionist] invalid identifier in fixtures: {name:?}");
        Err(AppError::internal())
    }
}

/// Inserts the fixtures (the caller owns the transaction).
pub fn load_fixtures(
    conn: &Connection,
    fixtures: &FixtureFile,
    now: &NaiveDateTime,
) -> AppResult<()> {
    for table in &fixtures.tables {
        let name = assert_identifier(&table.table)?;
        for row in &table.rows {
            let columns = row
                .keys()
                .map(|c| assert_identifier(c))
                .collect::<AppResult<Vec<_>>>()?;
            let sql = format!(
                "INSERT INTO {name} ({}) VALUES ({})",
                columns.join(", "),
                vec!["?"; columns.len()].join(", ")
            );
            conn.execute(
                &sql,
                params_from_iter(row.values().map(|v| resolve_fixture_value(v, now))),
            )?;
        }
    }
    Ok(())
}

/// Deletes every row of the tables listed in the fixtures (children first), then loads them, in
/// one transaction. Users that are not in the fixtures (the local administrator) are kept.
pub fn reset_to_fixtures(
    conn: &mut Connection,
    fixtures: &FixtureFile,
    now: &NaiveDateTime,
) -> AppResult<()> {
    let tx = conn.transaction()?;
    for table in fixtures.tables.iter().rev() {
        let name = assert_identifier(&table.table)?;
        if name == "users" {
            for id in table.rows.iter().filter_map(|row| row.get("id")) {
                let id = match id {
                    Value::String(s) => s.clone(),
                    other => other.to_string(),
                };
                tx.execute("DELETE FROM users WHERE id = ?1", [id])?;
            }
        } else {
            tx.execute(&format!("DELETE FROM {name}"), [])?;
        }
    }
    load_fixtures(&tx, fixtures, now)?;
    tx.commit()?;
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::context::LOCAL_USER_ID;
    use serde_json::json;

    fn now() -> NaiveDateTime {
        NaiveDateTime::parse_from_str("2026-01-15 10:30:00", "%Y-%m-%d %H:%M:%S").unwrap()
    }

    #[test]
    fn resolves_values_like_the_ts_loader() {
        let n = now();
        assert_eq!(resolve_fixture_value(&json!(null), &n), SqlValue::Null);
        assert_eq!(
            resolve_fixture_value(&json!(true), &n),
            SqlValue::Integer(1)
        );
        assert_eq!(
            resolve_fixture_value(&json!(false), &n),
            SqlValue::Integer(0)
        );
        assert_eq!(resolve_fixture_value(&json!(12), &n), SqlValue::Integer(12));
        assert_eq!(resolve_fixture_value(&json!(1.5), &n), SqlValue::Real(1.5));
        assert_eq!(
            resolve_fixture_value(&json!("x"), &n),
            SqlValue::Text("x".into())
        );
        assert_eq!(
            resolve_fixture_value(&json!(["ROLE_ADMIN"]), &n),
            SqlValue::Text("[\"ROLE_ADMIN\"]".into())
        );
        assert_eq!(
            resolve_fixture_value(&json!({"Table": 2, "Chair": 4}), &n),
            SqlValue::Text("{\"Table\":2,\"Chair\":4}".into())
        );
        assert_eq!(
            resolve_fixture_value(&json!("$now"), &n),
            SqlValue::Text("2026-01-15 10:30:00".into())
        );
        assert_eq!(
            resolve_fixture_value(&json!("$today+100d 08:00:00"), &n),
            SqlValue::Text("2026-04-25 08:00:00".into())
        );
        assert_eq!(
            resolve_fixture_value(&json!("$today-15d 23:59:00"), &n),
            SqlValue::Text("2025-12-31 23:59:00".into())
        );
        assert_eq!(
            resolve_fixture_value(&json!("$today+1d 8:00:00"), &n),
            SqlValue::Text("$today+1d 8:00:00".into())
        );
    }

    #[test]
    fn loads_and_resets_the_demo_data() {
        let db = crate::db::open_in_memory().unwrap();
        let mut conn = db.lock().unwrap();
        let fixtures = demo_fixtures().unwrap();
        reset_to_fixtures(&mut conn, &fixtures, &now()).unwrap();
        // Twice: the reset wipes what it loaded, and keeps the local user.
        reset_to_fixtures(&mut conn, &fixtures, &now()).unwrap();
        for table in &fixtures.tables {
            let count: i64 = conn
                .query_row(&format!("SELECT COUNT(*) FROM {}", table.table), [], |r| {
                    r.get(0)
                })
                .unwrap();
            let expected = table.rows.len() as i64 + i64::from(table.table == "users");
            assert_eq!(count, expected, "rows of {}", table.table);
        }
        let local: i64 = conn
            .query_row(
                "SELECT COUNT(*) FROM users WHERE id = ?1",
                [LOCAL_USER_ID],
                |r| r.get(0),
            )
            .unwrap();
        assert_eq!(local, 1);
        let violations: i64 = conn
            .query_row("SELECT COUNT(*) FROM pragma_foreign_key_check", [], |r| {
                r.get(0)
            })
            .unwrap();
        assert_eq!(violations, 0);
    }

    #[test]
    fn rejects_invalid_identifiers() {
        let db = crate::db::open_in_memory().unwrap();
        let conn = db.lock().unwrap();
        let bad: FixtureFile = serde_json::from_value(
            json!({ "version": 1, "tables": [{ "table": "users; DROP", "rows": [{}] }] }),
        )
        .unwrap();
        assert!(load_fixtures(&conn, &bad, &now()).is_err());
    }
}
