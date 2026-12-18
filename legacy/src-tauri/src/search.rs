//! Text search of the `list_*` commands (QUIRKS-1 Q-16), port of `src/lib/backend/search.ts`,
//! identical in the three backends (docs/COMMANDS.md §1.2 "Search"):
//!
//! - the search string is split on runs of JS white space (`/\s+/u`, i.e.
//!   [`crate::validation::is_js_whitespace`]), empty terms dropped;
//! - every term must match (AND), each one in at least one of the searched columns (OR);
//! - a term matches a column when the folded column contains the folded term ([`search_fold`]);
//!   a NULL column never matches.
//!
//! The SQL queries call `search_match(?search, column1, column2, ...)`, a scalar function
//! registered on every connection ([`register`]): true when there is nothing to search.

use rusqlite::functions::FunctionFlags;
use rusqlite::types::ValueRef;
use rusqlite::Connection;
use unicode_normalization::char::is_combining_mark;
use unicode_normalization::UnicodeNormalization;

/// Case- and accent-insensitive form of a text, exactly like the TS `searchFold`:
/// 1. Unicode NFKD decomposition;
/// 2. every combining mark removed (General_Category `M`);
/// 3. full Unicode lowercase;
/// 4. `æ` → `ae`, `œ` → `oe`, `ß` → `ss`, `ø` → `o`, `đ` → `d`, `ł` → `l`.
pub fn search_fold(text: &str) -> String {
    let stripped: String = text.nfkd().filter(|c| !is_combining_mark(*c)).collect();
    let lower = stripped.to_lowercase();
    let mut folded = String::with_capacity(lower.len());
    for c in lower.chars() {
        match c {
            'æ' => folded.push_str("ae"),
            'œ' => folded.push_str("oe"),
            'ß' => folded.push_str("ss"),
            'ø' => folded.push('o'),
            'đ' => folded.push('d'),
            'ł' => folded.push('l'),
            other => folded.push(other),
        }
    }
    folded
}

/// Formats a REAL like JavaScript's `String(number)` for the usual cases (integral values have
/// no `.0`).
fn real_to_text(value: f64) -> String {
    if value.is_finite() && value.fract() == 0.0 && value.abs() < 1e21 {
        format!("{value:.0}")
    } else {
        value.to_string()
    }
}

/// Text of an SQL value (`NULL` → `None`, numbers as JavaScript prints them).
fn text_of(value: ValueRef) -> Option<String> {
    match value {
        ValueRef::Null => None,
        ValueRef::Integer(i) => Some(i.to_string()),
        ValueRef::Real(r) => Some(real_to_text(r)),
        ValueRef::Text(bytes) | ValueRef::Blob(bytes) => {
            Some(String::from_utf8_lossy(bytes).into_owned())
        }
    }
}

/// Registers `search_match(search, column...)` on a connection.
pub fn register(conn: &Connection) -> rusqlite::Result<()> {
    conn.create_scalar_function(
        "search_match",
        -1,
        FunctionFlags::SQLITE_UTF8 | FunctionFlags::SQLITE_DETERMINISTIC,
        |ctx| {
            let search = text_of(ctx.get_raw(0)).unwrap_or_default();
            let columns: Vec<Option<String>> =
                (1..ctx.len()).map(|i| text_of(ctx.get_raw(i))).collect();
            Ok(search_matches(&search, &columns))
        },
    )
}

/// The search terms of a search string (white-space separated, empty ones dropped).
pub fn search_terms(search: &str) -> Vec<&str> {
    search
        .split(crate::validation::is_js_whitespace)
        .filter(|term| !term.is_empty())
        .collect()
}

/// Every term of `search` is in one of the (non-NULL) `columns`, case- and accent-insensitively.
pub fn search_matches(search: &str, columns: &[Option<String>]) -> bool {
    let columns: Vec<String> = columns.iter().flatten().map(|c| search_fold(c)).collect();
    search_terms(search).into_iter().all(|term| {
        let term = search_fold(term);
        columns.iter().any(|column| column.contains(&term))
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn splits_terms_on_js_white_space() {
        assert_eq!(search_terms("  a\tb  c "), vec!["a", "b", "c"]);
        // JS `\s` includes U+FEFF but not U+0085 (Rust `split_whitespace` does the opposite).
        assert_eq!(search_terms("a\u{feff}b"), vec!["a", "b"]);
        assert_eq!(search_terms("a\u{0085}b"), vec!["a\u{0085}b"]);
        assert!(search_terms(" \u{feff} ").is_empty());
    }

    #[test]
    fn folds_like_the_ts_search_fold() {
        assert_eq!(
            search_fold("ÉTAGE Ça Œuvre Straße Łódź"),
            "etage ca oeuvre strasse lodz"
        );
        assert_eq!(search_fold("ﬁnal ＡＢＣ x²"), "final abc x2");
        assert_eq!(search_fold("Æsir Ødegaard Đorđe"), "aesir odegaard dorde");
        assert_eq!(search_fold("Activité de jeu"), "activite de jeu");
    }

    #[test]
    fn sql_function_ands_terms_and_ors_columns() {
        let conn = Connection::open_in_memory().unwrap();
        register(&conn).unwrap();
        let matches = |search: &str| -> bool {
            conn.query_row(
                "SELECT search_match(?1, 'Été 5_%', NULL, 42, 2.0)",
                [search],
                |r| r.get(0),
            )
            .unwrap()
        };
        assert!(matches(""));
        assert!(matches("  "));
        assert!(matches(" ete\t5_% "));
        assert!(matches("ÉTÉ 42"));
        assert!(matches("2"));
        assert!(!matches("2.0"));
        assert!(!matches("ete x"));
        assert!(!matches("5%"));
    }
}
