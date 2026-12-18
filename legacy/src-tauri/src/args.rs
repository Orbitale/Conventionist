//! Typed reader of JSON command parameters: port of `src/lib/backend/args.ts`. It rejects wrong
//! types with `invalid_params` and the exact same messages as the TS backend. Business validation
//! (blank names, e-mails...) is NOT done here: commands produce `validation_failed` violations.
//!
//! Two users: the entities read the `payload` objects of the commands with it (field paths such as
//! `payload.floors.0.name` in the messages), and the test/contract dispatcher (`crate::dispatch`)
//! reads the top-level parameters of a JSON call with it before calling the command functions.

use serde_json::{Map, Value};

use crate::error::{AppError, AppResult};
use crate::models::Equipment;

/// `Number.isSafeInteger` on a JSON number.
fn safe_integer(value: &Value) -> Option<i64> {
    const MAX_SAFE: i64 = 9_007_199_254_740_991;
    let number = value.as_number()?;
    let int = match number.as_i64() {
        Some(i) => i,
        None => {
            let f = number.as_f64()?;
            if f.fract() != 0.0 || f.abs() > MAX_SAFE as f64 {
                return None;
            }
            f as i64
        }
    };
    (int.abs() <= MAX_SAFE).then_some(int)
}

/// `invalid_params` "Invalid argument `{key}`: expected one of …" unless `value` is in `values`.
/// Used by commands that check a closed list themselves (`sort`, `direction`, `state`, `entity`).
pub fn check_one_of(key: &str, value: &str, values: &[&str]) -> AppResult<()> {
    if values.contains(&value) {
        Ok(())
    } else {
        Err(one_of_error("", key, values))
    }
}

fn one_of_error(path: &str, key: &str, values: &[&str]) -> AppError {
    AppError::invalid_params(format!(
        "Invalid argument `{path}{key}`: expected one of {}",
        values.join(", ")
    ))
}

pub struct Args<'a> {
    fields: &'a Map<String, Value>,
    path: String,
}

impl<'a> Args<'a> {
    /// Root reader: the value must be an object.
    pub fn new(value: &'a Value) -> AppResult<Self> {
        Self::with_path(value, String::new())
            .ok_or_else(|| AppError::invalid_params("Invalid arguments: expected an object"))
    }

    /// Reader of the top-level object parameter `key` (`payload`) of a command: anything but an
    /// object is refused with "Invalid argument `payload`: expected an object", and the messages of
    /// its fields carry the `payload.` prefix, exactly as when it is read from the whole call.
    pub fn object_param(key: &str, value: &'a Value) -> AppResult<Self> {
        Self::with_path(value, format!("{key}.")).ok_or_else(|| {
            AppError::invalid_params(format!("Invalid argument `{key}`: expected an object"))
        })
    }

    fn with_path(value: &'a Value, path: String) -> Option<Self> {
        value.as_object().map(|fields| Args { fields, path })
    }

    fn get(&self, key: &str) -> Option<&'a Value> {
        self.fields.get(key)
    }

    /// The key is present (JSON `null` counts as present: TS `undefined` is only "missing").
    pub fn has(&self, key: &str) -> bool {
        self.get(key).is_some()
    }

    /// Raw value, for validators that report wrong values as violations rather than bad params.
    pub fn value(&self, key: &str) -> Option<&'a Value> {
        self.get(key)
    }

    /// `null`/missing → `None`; otherwise a nested object.
    pub fn optional_object(&self, key: &str) -> AppResult<Option<Args<'a>>> {
        match self.get(key) {
            None | Some(Value::Null) => Ok(None),
            Some(_) => self.object(key).map(Some),
        }
    }

    /// Missing → `None` (field not sent); otherwise an array of objects.
    pub fn optional_object_list(&self, key: &str) -> AppResult<Option<Vec<Args<'a>>>> {
        match self.get(key) {
            None => Ok(None),
            Some(Value::Array(items)) if items.iter().all(Value::is_object) => Ok(Some(
                items
                    .iter()
                    .enumerate()
                    .filter_map(|(i, item)| {
                        Self::with_path(item, format!("{}{key}.{i}.", self.path))
                    })
                    .collect(),
            )),
            _ => Err(self.invalid(key, "an array of objects")),
        }
    }

    fn invalid(&self, key: &str, expected: &str) -> AppError {
        AppError::invalid_params(format!(
            "Invalid argument `{}{key}`: expected {expected}",
            self.path
        ))
    }

    pub fn string(&self, key: &str, fallback: Option<&str>) -> AppResult<String> {
        match (self.get(key), fallback) {
            (None, Some(f)) => Ok(f.to_string()),
            (Some(Value::String(s)), _) => Ok(s.clone()),
            _ => Err(self.invalid(key, "a string")),
        }
    }

    /// `null`/missing → `None`; empty or blank strings are kept (commands normalise them).
    pub fn optional_string(&self, key: &str) -> AppResult<Option<String>> {
        match self.get(key) {
            None | Some(Value::Null) => Ok(None),
            Some(Value::String(s)) => Ok(Some(s.clone())),
            _ => Err(self.invalid(key, "a string or null")),
        }
    }

    pub fn integer(&self, key: &str, fallback: Option<i64>) -> AppResult<i64> {
        match (self.get(key), fallback) {
            (None, Some(f)) => Ok(f),
            (Some(v), _) => safe_integer(v).ok_or_else(|| self.invalid(key, "an integer")),
            _ => Err(self.invalid(key, "an integer")),
        }
    }

    pub fn optional_integer(&self, key: &str) -> AppResult<Option<i64>> {
        match self.get(key) {
            None | Some(Value::Null) => Ok(None),
            Some(v) => safe_integer(v)
                .map(Some)
                .ok_or_else(|| self.invalid(key, "an integer or null")),
        }
    }

    pub fn boolean(&self, key: &str, fallback: Option<bool>) -> AppResult<bool> {
        match (self.get(key), fallback) {
            (None, Some(f)) => Ok(f),
            (Some(Value::Bool(b)), _) => Ok(*b),
            _ => Err(self.invalid(key, "a boolean")),
        }
    }

    /// Missing → `None`; a string → `Some`; anything else (`null` included) → "expected a string"
    /// (`string(key, Some(fallback))` with the fallback left to the caller).
    pub fn string_if_present(&self, key: &str) -> AppResult<Option<String>> {
        match self.get(key) {
            None => Ok(None),
            Some(_) => self.string(key, None).map(Some),
        }
    }

    /// Missing or `null` → `None`; a string → `Some`; anything else → "expected a string".
    pub fn string_or_null(&self, key: &str) -> AppResult<Option<String>> {
        match self.get(key) {
            None | Some(Value::Null) => Ok(None),
            Some(_) => self.string(key, None).map(Some),
        }
    }

    /// Missing → `None`; an integer → `Some`; anything else (`null` included) → "expected an
    /// integer" (`integer(key, Some(fallback))` with the fallback left to the caller).
    pub fn integer_if_present(&self, key: &str) -> AppResult<Option<i64>> {
        match self.get(key) {
            None => Ok(None),
            Some(_) => self.integer(key, None).map(Some),
        }
    }

    /// A parameter the command itself checks against a closed list with [`check_one_of`]
    /// (`sort`, `direction`, `entity`...): missing → `None`, a string → `Some`, any other value
    /// (`null` included) → its JSON text, which is in no list, so that the command refuses it with
    /// the usual "expected one of …" message.
    pub fn choice(&self, key: &str) -> Option<String> {
        self.get(key).map(|value| match value {
            Value::String(s) => s.clone(),
            other => other.to_string(),
        })
    }

    /// [`Args::choice`] of an optional filter: `null` is "no filter" (`None`) too.
    pub fn optional_choice(&self, key: &str) -> Option<String> {
        match self.get(key) {
            None | Some(Value::Null) => None,
            Some(_) => self.choice(key),
        }
    }

    pub fn one_of(&self, key: &str, values: &[&str], fallback: Option<&str>) -> AppResult<String> {
        match (self.get(key), fallback) {
            (None, Some(f)) => Ok(f.to_string()),
            (Some(Value::String(s)), _) if values.contains(&s.as_str()) => Ok(s.clone()),
            _ => Err(one_of_error(&self.path, key, values)),
        }
    }

    pub fn string_list(&self, key: &str, fallback: Option<Vec<String>>) -> AppResult<Vec<String>> {
        match (self.get(key), fallback) {
            (None, Some(f)) => Ok(f),
            (Some(Value::Array(items)), _) => items
                .iter()
                .map(|item| item.as_str().map(str::to_string))
                .collect::<Option<Vec<_>>>()
                .ok_or_else(|| self.invalid(key, "an array of strings")),
            _ => Err(self.invalid(key, "an array of strings")),
        }
    }

    /// `{ name: quantity }` map with non-negative integer quantities; missing → `{}`.
    pub fn equipment(&self, key: &str) -> AppResult<Equipment> {
        match self.get(key) {
            None => Ok(Equipment::new()),
            Some(Value::Object(map))
                if map
                    .values()
                    .all(|v| safe_integer(v).is_some_and(|i| i >= 0)) =>
            {
                Ok(map
                    .iter()
                    .map(|(k, v)| (k.clone(), Value::from(safe_integer(v).unwrap_or(0))))
                    .collect())
            }
            _ => Err(self.invalid(key, "an object of non-negative integers")),
        }
    }

    pub fn object(&self, key: &str) -> AppResult<Args<'a>> {
        self.get(key)
            .and_then(|v| Self::with_path(v, format!("{}{key}.", self.path)))
            .ok_or_else(|| self.invalid(key, "an object"))
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::error::ErrorCode;
    use serde_json::json;

    #[test]
    fn reads_typed_values_with_fallbacks() {
        let value = json!({ "s": "x", "n": 3, "f": 2.0, "b": true, "l": ["a"], "o": { "k": 1 }, "z": null });
        let args = Args::new(&value).unwrap();
        assert_eq!(args.string("s", None).unwrap(), "x");
        assert_eq!(args.string("missing", Some("d")).unwrap(), "d");
        assert_eq!(args.integer("n", None).unwrap(), 3);
        assert_eq!(args.integer("f", None).unwrap(), 2);
        assert_eq!(args.optional_integer("z").unwrap(), None);
        assert!(args.boolean("b", None).unwrap());
        assert_eq!(args.string_list("l", None).unwrap(), vec!["a"]);
        assert_eq!(args.object("o").unwrap().integer("k", None).unwrap(), 1);
        assert_eq!(args.optional_string("z").unwrap(), None);
        assert!(args.has("z"));
        assert_eq!(args.string_if_present("missing").unwrap(), None);
        assert!(args.string_if_present("z").is_err());
        assert_eq!(args.integer_if_present("n").unwrap(), Some(3));
        assert!(args.integer_if_present("z").is_err());
        assert_eq!(args.choice("s").as_deref(), Some("x"));
        assert_eq!(args.choice("z").as_deref(), Some("null"));
        assert_eq!(args.choice("n").as_deref(), Some("3"));
        assert_eq!(args.choice("missing"), None);
        assert_eq!(args.optional_choice("z"), None);
        assert_eq!(args.optional_choice("n").as_deref(), Some("3"));
        assert!(!args.has("missing"));
    }

    #[test]
    fn rejects_wrong_types_with_the_ts_messages() {
        let value = json!({ "n": 1.5, "s": 1, "o": { "x": "y" }, "e": { "a": -1 } });
        let args = Args::new(&value).unwrap();
        let error = args.integer("n", None).unwrap_err();
        assert_eq!(error.code, ErrorCode::InvalidParams);
        assert_eq!(error.message, "Invalid argument `n`: expected an integer");
        assert_eq!(
            args.string("s", Some("d")).unwrap_err().message,
            "Invalid argument `s`: expected a string"
        );
        assert_eq!(
            args.object("o")
                .unwrap()
                .integer("x", None)
                .unwrap_err()
                .message,
            "Invalid argument `o.x`: expected an integer"
        );
        assert_eq!(
            args.one_of("s", &["asc", "desc"], Some("asc"))
                .unwrap_err()
                .message,
            "Invalid argument `s`: expected one of asc, desc"
        );
        assert!(args.equipment("e").is_err());
        assert_eq!(
            check_one_of("s", "x", &["asc", "desc"])
                .unwrap_err()
                .message,
            "Invalid argument `s`: expected one of asc, desc"
        );
        assert_eq!(
            Args::object_param("payload", &json!(3))
                .err()
                .unwrap()
                .message,
            "Invalid argument `payload`: expected an object"
        );
        let payload = json!({ "n": "x" });
        assert_eq!(
            Args::object_param("payload", &payload)
                .unwrap()
                .integer("n", None)
                .unwrap_err()
                .message,
            "Invalid argument `payload.n`: expected an integer"
        );
        assert!(args.string("missing", None).is_err());
        assert_eq!(
            Args::new(&json!([])).err().unwrap().message,
            "Invalid arguments: expected an object"
        );
    }
}
