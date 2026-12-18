//! Shared contract scenarios (`tests/contract/scenarios/*.json`) run against the Rust
//! commands through the name-based test dispatcher (`conventionist_lib::dispatch::execute`, which
//! calls the `src/commands/*.rs` functions as the session user of each step),
//! exactly like the Vitest runner (`tests/contract/runner.ts`) runs them against the TS
//! commands, with the same modes (`local` user → `Mode::Tauri`, every other user → `Mode::Web`).
//! Format and matcher rules: `tests/contract/README.md` (keep both runners in sync).
//!
//! Scenarios listed under `rust` in `tests/contract/known-failures.json` are expected to fail
//! (documented drift or bug): they are reported, and the test fails if one of them passes, so
//! that the list stays honest.

#![cfg(not(feature = "app"))]

use std::collections::{HashMap, HashSet};
use std::fs;
use std::path::{Path, PathBuf};

use chrono::NaiveDateTime;
use serde_json::{Map, Value};

use conventionist_lib::context::{local_user, Mode, Session};
use conventionist_lib::db::open_in_memory;
use conventionist_lib::dispatch::execute;
use conventionist_lib::entities::users::CurrentUser;
use conventionist_lib::fixtures::{demo_fixtures, load_fixtures, FixtureFile};

const FIXED_NOW: &str = "2026-01-15 10:30:00";

fn contract_dir() -> PathBuf {
    Path::new(env!("CARGO_MANIFEST_DIR")).join("../tests/contract")
}

fn fixed_now() -> NaiveDateTime {
    NaiveDateTime::parse_from_str(FIXED_NOW, "%Y-%m-%d %H:%M:%S").unwrap()
}

struct Scenario {
    file: String,
    name: String,
    value: Value,
}

fn load_scenarios() -> Vec<Scenario> {
    let mut files: Vec<PathBuf> = fs::read_dir(contract_dir().join("scenarios"))
        .expect("cannot read tests/contract/scenarios")
        .map(|e| e.unwrap().path())
        .filter(|p| p.extension().is_some_and(|e| e == "json"))
        .collect();
    files.sort();
    let mut scenarios = Vec::new();
    for path in files {
        let file = path.file_name().unwrap().to_string_lossy().to_string();
        let content: Value = serde_json::from_str(&fs::read_to_string(&path).unwrap())
            .unwrap_or_else(|e| panic!("{file}: invalid JSON: {e}"));
        for scenario in content["scenarios"].as_array().expect("scenarios array") {
            scenarios.push(Scenario {
                file: file.clone(),
                name: scenario["name"]
                    .as_str()
                    .expect("scenario name")
                    .to_string(),
                value: scenario.clone(),
            });
        }
    }
    scenarios
}

fn known_failures() -> HashMap<String, String> {
    let content: Value = serde_json::from_str(
        &fs::read_to_string(contract_dir().join("known-failures.json")).unwrap(),
    )
    .expect("invalid known-failures.json");
    content["rust"]
        .as_object()
        .map(|o| {
            o.iter()
                .map(|(k, v)| (k.clone(), v.as_str().unwrap_or("").to_string()))
                .collect()
        })
        .unwrap_or_default()
}

fn scenario_user(key: &str, fixtures: &FixtureFile) -> Option<CurrentUser> {
    match key {
        "anonymous" => None,
        "local" => Some(local_user()),
        _ => {
            let row = fixtures
                .tables
                .iter()
                .find(|t| t.table == "users")
                .and_then(|t| t.rows.iter().find(|r| r["username"] == key))
                .unwrap_or_else(|| panic!("unknown scenario user {key}"));
            let mut roles = vec!["ROLE_USER".to_string()];
            for role in row["roles"].as_array().unwrap() {
                let role = role.as_str().unwrap().to_string();
                if !roles.contains(&role) {
                    roles.push(role);
                }
            }
            let is_admin = roles.iter().any(|r| r == "ROLE_ADMIN");
            Some(CurrentUser {
                id: row["id"].as_str().unwrap().to_string(),
                username: row["username"].as_str().unwrap().to_string(),
                email: row["email"].as_str().unwrap().to_string(),
                roles,
                locale: row["locale"].as_str().unwrap().to_string(),
                timezone: row["timezone"].as_str().unwrap().to_string(),
                is_admin,
            })
        }
    }
}

// ---------------------------------------------------------------------------------------------
// Matcher (same rules as tests/contract/matcher.ts)

type Results = HashMap<String, Value>;

fn resolve_ref(reference: &str, results: &Results) -> Result<Value, String> {
    let mut parts = reference.split('.');
    let step = parts.next().unwrap_or_default();
    let mut value = results
        .get(step)
        .ok_or_else(|| format!("unknown step \"{step}\" in $ref:{reference}"))?;
    for key in parts {
        value = match value {
            Value::Object(o) => o.get(key),
            Value::Array(a) => key.parse::<usize>().ok().and_then(|i| a.get(i)),
            _ => None,
        }
        .ok_or_else(|| format!("cannot resolve $ref:{reference} (at \"{key}\")"))?;
    }
    Ok(value.clone())
}

fn base64(bytes: &[u8]) -> String {
    const ALPHABET: &[u8] = b"ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";
    let mut out = String::with_capacity(bytes.len().div_ceil(3) * 4);
    for chunk in bytes.chunks(3) {
        let b = [
            chunk[0],
            *chunk.get(1).unwrap_or(&0),
            *chunk.get(2).unwrap_or(&0),
        ];
        let n = (u32::from(b[0]) << 16) | (u32::from(b[1]) << 8) | u32::from(b[2]);
        for i in 0..4 {
            if i <= chunk.len() {
                out.push(ALPHABET[((n >> (18 - 6 * i)) & 63) as usize] as char);
            } else {
                out.push('=');
            }
        }
    }
    out
}

fn data_url(mime: &str, size: usize, dimensions: Option<(u32, u32)>) -> String {
    let mut bytes = vec![0u8; size];
    let signature: &[u8] = match mime {
        "image/png" => &[0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a],
        "image/gif" => &[0x47, 0x49, 0x46, 0x38, 0x39, 0x61],
        "image/jpeg" => &[0xff, 0xd8, 0xff],
        _ => &[],
    };
    for (i, b) in signature.iter().enumerate() {
        if i < size {
            bytes[i] = *b;
        }
    }
    if let Some((width, height)) = dimensions {
        if mime == "image/png" && size >= 24 {
            bytes[8..12].copy_from_slice(&13u32.to_be_bytes());
            bytes[12..16].copy_from_slice(b"IHDR");
            bytes[16..20].copy_from_slice(&width.to_be_bytes());
            bytes[20..24].copy_from_slice(&height.to_be_bytes());
        } else if mime == "image/gif" && size >= 10 {
            bytes[6..8].copy_from_slice(&(width as u16).to_le_bytes());
            bytes[8..10].copy_from_slice(&(height as u16).to_le_bytes());
        }
    }
    format!("data:{mime};base64,{}", base64(&bytes))
}

fn resolve_params(value: &Value, results: &Results) -> Result<Value, String> {
    Ok(match value {
        Value::String(s) if s.starts_with("$ref:") => resolve_ref(&s[5..], results)?,
        Value::Array(a) => Value::Array(
            a.iter()
                .map(|v| resolve_params(v, results))
                .collect::<Result<_, _>>()?,
        ),
        Value::Object(o) if o.len() == 1 && o.contains_key("$repeat") => {
            let text = o["$repeat"][0].as_str().unwrap_or("");
            Value::String(text.repeat(o["$repeat"][1].as_u64().unwrap_or(0) as usize))
        }
        Value::Object(o) if o.len() == 1 && o.contains_key("$dataUrl") => {
            let spec = &o["$dataUrl"];
            Value::String(data_url(
                spec["mime"].as_str().unwrap_or(""),
                spec["bytes"].as_u64().unwrap_or(0) as usize,
                spec["width"]
                    .as_u64()
                    .zip(spec["height"].as_u64())
                    .map(|(w, h)| (w as u32, h as u32)),
            ))
        }
        Value::Object(o) => Value::Object(
            o.iter()
                .map(|(k, v)| Ok((k.clone(), resolve_params(v, results)?)))
                .collect::<Result<Map<_, _>, String>>()?,
        ),
        other => other.clone(),
    })
}

fn show(value: Option<&Value>) -> String {
    match value {
        None => "undefined".into(),
        Some(v) => {
            let text = v.to_string();
            if text.chars().count() > 300 {
                format!("{}…", text.chars().take(300).collect::<String>())
            } else {
                text
            }
        }
    }
}

fn is_uuid(s: &str) -> bool {
    let b = s.as_bytes();
    b.len() == 36
        && b.iter().enumerate().all(|(i, c)| match i {
            8 | 13 | 18 | 23 => *c == b'-',
            _ => c.is_ascii_hexdigit(),
        })
}

fn is_datetime(s: &str) -> bool {
    let b = s.as_bytes();
    b.len() == 19
        && b.iter().enumerate().all(|(i, c)| match i {
            4 | 7 => *c == b'-',
            10 => *c == b'T',
            13 | 16 => *c == b':',
            _ => c.is_ascii_digit(),
        })
}

/// JSON equality where numbers compare by value (`1` == `1.0`), like `===` on JS numbers.
fn json_eq(a: &Value, b: &Value) -> bool {
    match (a, b) {
        (Value::Number(x), Value::Number(y)) => x.as_f64() == y.as_f64(),
        (Value::Array(x), Value::Array(y)) => {
            x.len() == y.len() && x.iter().zip(y).all(|(p, q)| json_eq(p, q))
        }
        (Value::Object(x), Value::Object(y)) => {
            x.len() == y.len()
                && x.iter()
                    .all(|(k, v)| y.get(k).is_some_and(|w| json_eq(v, w)))
        }
        _ => a == b,
    }
}

fn matches(actual: Option<&Value>, pattern: &Value, results: &Results) -> bool {
    matcher(actual, pattern, results, "$").is_empty()
}

fn matcher(actual: Option<&Value>, pattern: &Value, results: &Results, path: &str) -> Vec<String> {
    if let Value::String(p) = pattern {
        let ok = match p.as_str() {
            "$any" => Some(actual.is_some()),
            "$absent" => Some(actual.is_none()),
            "$null" => Some(matches!(actual, Some(Value::Null))),
            "$id" => Some(matches!(actual, Some(Value::String(s)) if is_uuid(s))),
            "$datetime" => Some(matches!(actual, Some(Value::String(s)) if is_datetime(s))),
            _ => None,
        };
        if let Some(ok) = ok {
            return if ok {
                vec![]
            } else {
                vec![format!("{path}: expected {p}, got {}", show(actual))]
            };
        }
        if let Some(reference) = p.strip_prefix("$ref:") {
            return match resolve_ref(reference, results) {
                Ok(v) => matcher(actual, &v, results, path),
                Err(e) => vec![format!("{path}: {e}")],
            };
        }
    }
    match pattern {
        Value::Array(items) => {
            let Some(Value::Array(actual_items)) = actual else {
                return vec![format!("{path}: expected an array, got {}", show(actual))];
            };
            if actual_items.len() != items.len() {
                return vec![format!(
                    "{path}: expected {} items, got {}: {}",
                    items.len(),
                    actual_items.len(),
                    show(actual)
                )];
            }
            items
                .iter()
                .enumerate()
                .flat_map(|(i, p)| {
                    matcher(actual_items.get(i), p, results, &format!("{path}[{i}]"))
                })
                .collect()
        }
        Value::Object(object) => {
            if object.len() == 1 {
                let (key, argument) = object.iter().next().unwrap();
                if key.starts_with('$') {
                    return operator(actual, key, argument, results, path);
                }
            }
            let Some(Value::Object(actual_object)) = actual else {
                return vec![format!("{path}: expected an object, got {}", show(actual))];
            };
            object
                .iter()
                .flat_map(|(k, p)| {
                    // `undefined` and absent are the same in JS; serde `null` is a value.
                    matcher(actual_object.get(k), p, results, &format!("{path}.{k}"))
                })
                .collect()
        }
        _ => match actual {
            Some(a) if json_eq(a, pattern) => vec![],
            _ => vec![format!("{path}: expected {pattern}, got {}", show(actual))],
        },
    }
}

fn operator(
    actual: Option<&Value>,
    op: &str,
    argument: &Value,
    results: &Results,
    path: &str,
) -> Vec<String> {
    match op {
        "$length" => {
            let length = match actual {
                Some(Value::Array(a)) => Some(a.len() as u64),
                Some(Value::String(s)) => Some(s.encode_utf16().count() as u64),
                _ => None,
            };
            if length.is_some() && length == argument.as_u64() {
                vec![]
            } else {
                vec![format!(
                    "{path}: expected length {argument}, got {length:?} ({})",
                    show(actual)
                )]
            }
        }
        "$keys" => {
            let Some(Value::Object(object)) = actual else {
                return vec![format!("{path}: expected an object, got {}", show(actual))];
            };
            let expected: Vec<&str> = argument
                .as_array()
                .expect("$keys argument must be an array")
                .iter()
                .map(|k| k.as_str().unwrap_or_default())
                .collect();
            let missing: Vec<&str> = expected
                .iter()
                .copied()
                .filter(|k| !object.contains_key(*k))
                .collect();
            let extra: Vec<&str> = object
                .keys()
                .map(String::as_str)
                .filter(|k| !expected.contains(k))
                .collect();
            if missing.is_empty() && extra.is_empty() {
                vec![]
            } else {
                vec![format!(
                    "{path}: keys differ, missing {missing:?}, unexpected {extra:?}"
                )]
            }
        }
        "$includes" | "$excludes" | "$unordered" => {
            let Some(Value::Array(items)) = actual else {
                return vec![format!("{path}: expected an array, got {}", show(actual))];
            };
            let patterns = argument
                .as_array()
                .expect("operator argument must be an array");
            if op == "$excludes" {
                return patterns
                    .iter()
                    .filter(|p| items.iter().any(|item| matches(Some(item), p, results)))
                    .map(|p| {
                        format!(
                            "{path}: expected no item matching {p}, got {}",
                            show(actual)
                        )
                    })
                    .collect();
            }
            if op == "$unordered" && items.len() != patterns.len() {
                return vec![format!(
                    "{path}: expected {} items, got {}: {}",
                    patterns.len(),
                    items.len(),
                    show(actual)
                )];
            }
            // `$includes`: items may be shared; `$unordered`: one-to-one assignment.
            let distinct = op == "$unordered";
            let mut used = HashSet::new();
            patterns
                .iter()
                .filter_map(|p| {
                    let found = items.iter().enumerate().find(|(i, item)| {
                        !(distinct && used.contains(i)) && matches(Some(item), p, results)
                    });
                    match found {
                        Some((i, _)) => {
                            used.insert(i);
                            None
                        }
                        None => Some(format!("{path}: no item matches {p} in {}", show(actual))),
                    }
                })
                .collect()
        }
        _ => panic!("unknown matcher operator {op} at {path}"),
    }
}

// ---------------------------------------------------------------------------------------------
// Runner

fn run_scenario(scenario: &Value) -> Vec<String> {
    let db = open_in_memory().expect("cannot open the test database");
    let mut fixtures = demo_fixtures().expect("invalid demo fixtures");
    let all_fixtures = fixtures.clone();
    if scenario["fixtures"] == "users" {
        fixtures.tables.retain(|t| t.table == "users");
    }
    {
        let mut conn = db.conn.lock().unwrap();
        let tx = conn.transaction().unwrap();
        load_fixtures(&tx, &fixtures, &fixed_now()).expect("cannot load fixtures");
        tx.commit().unwrap();
    }
    let mut results: Results = HashMap::new();
    let default_user = scenario["user"].as_str().unwrap_or("admin");
    for (index, step) in scenario["steps"].as_array().unwrap().iter().enumerate() {
        let command = step["command"].as_str().unwrap();
        let label = format!(
            "step {} ({})",
            index + 1,
            step["name"].as_str().unwrap_or(command)
        );
        let user_key = step["user"].as_str().unwrap_or(default_user);
        let user = scenario_user(user_key, &all_fixtures);
        let params = match resolve_params(step.get("params").unwrap_or(&Value::Null), &results) {
            Ok(Value::Null) => Value::Object(Map::new()),
            Ok(p) => p,
            Err(e) => return vec![format!("{label}: {e}")],
        };
        // Like the TS runner: the local admin runs in tauri mode, every other user in web mode.
        let mode = if user_key == "local" {
            Mode::Tauri
        } else {
            Mode::Web
        };
        db.set_session(Session {
            user,
            mode,
            clock: Some(fixed_now()),
        });
        let outcome = execute(&db, command, &params);
        let expect = &step["expect"];
        let stored = match (&outcome, expect.get("ok").is_some()) {
            (Err(e), true) => {
                return vec![format!(
                    "{label}: expected success, got error {}",
                    serde_json::to_string(e).unwrap()
                )]
            }
            (Ok(v), false) => {
                return vec![format!(
                    "{label}: expected error {}, got success {}",
                    expect["error"],
                    show(Some(v))
                )]
            }
            (Ok(v), true) => {
                if let Some(pattern) = expect.get("match") {
                    let mismatches = matcher(Some(v), pattern, &results, "$");
                    if !mismatches.is_empty() {
                        return mismatches
                            .into_iter()
                            .map(|m| format!("{label}: {m}"))
                            .collect();
                    }
                }
                v.clone()
            }
            (Err(e), false) => {
                let error = serde_json::to_value(e).unwrap();
                let mut mismatches = matcher(
                    Some(&error),
                    &serde_json::json!({ "code": expect["error"] }),
                    &results,
                    "$",
                );
                if let Some(pattern) = expect.get("match") {
                    mismatches.extend(matcher(Some(&error), pattern, &results, "$"));
                }
                if !mismatches.is_empty() {
                    return mismatches
                        .into_iter()
                        .map(|m| format!("{label}: {m}"))
                        .collect();
                }
                error
            }
        };
        if let Some(name) = step["name"].as_str() {
            results.insert(name.to_string(), stored);
        }
    }
    vec![]
}

#[test]
fn contract_scenarios() {
    let scenarios = load_scenarios();
    let known = known_failures();
    let names: HashSet<&str> = scenarios.iter().map(|s| s.name.as_str()).collect();
    let mut problems = Vec::new();
    for name in known.keys() {
        if !names.contains(name.as_str()) {
            problems.push(format!(
                "known-failures.json lists an unknown scenario: {name}"
            ));
        }
    }
    let (mut passed, mut known_failed, mut skipped) = (0, 0, 0);
    for scenario in &scenarios {
        let targets = scenario.value["targets"].as_array();
        if targets.is_some_and(|t| !t.iter().any(|v| v == "rust")) {
            skipped += 1;
            continue;
        }
        let failures = run_scenario(&scenario.value);
        let title = format!("{}: {}", scenario.file, scenario.name);
        match (failures.is_empty(), known.get(&scenario.name)) {
            (true, None) => passed += 1,
            (true, Some(reason)) => problems.push(format!(
                "{title}: listed as a known failure ({reason}) but passes: remove it from known-failures.json"
            )),
            (false, Some(reason)) => {
                known_failed += 1;
                eprintln!("KNOWN FAILURE {title}\n    reason: {reason}\n    {}", failures.join("\n    "));
            }
            (false, None) => problems.push(format!("{title}\n    {}", failures.join("\n    "))),
        }
    }
    eprintln!(
        "contract: {} scenarios, {passed} passed, {known_failed} known failures, {skipped} skipped (not for rust), {} unexpected",
        scenarios.len(),
        problems.len()
    );
    assert!(
        problems.is_empty(),
        "contract failures:\n{}",
        problems.join("\n")
    );
}
