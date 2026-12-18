//! Common parameters of the `list_*` commands (port of `src/lib/backend/list.ts`): `page`,
//! `perPage`, `sort`, `direction`, `search`.

use rusqlite::{Connection, Row, ToSql};

use crate::args::check_one_of;
use crate::error::AppResult;
use crate::models::Paginated;

pub const DEFAULT_PER_PAGE: i64 = 20;
pub const MAX_PER_PAGE: i64 = 100;

/// The sort keys of a list: `(key, SQL expression)`, the default `(key, "asc" | "desc")`, and the
/// primary key appended to every ORDER BY (stable pages).
pub struct Sorts {
    pub keys: &'static [(&'static str, &'static str)],
    pub default: (&'static str, &'static str),
    pub tie_breaker: &'static str,
}

#[derive(Debug, Clone)]
pub struct ListQuery {
    pub page: i64,
    pub per_page: i64,
    /// `ORDER BY` clause built from the whitelisted sort keys (never user input).
    pub order_by: String,
    /// Trimmed search, for `search_match(?, ...)` (`crate::search`).
    pub search: String,
}

impl ListQuery {
    /// Validates the list parameters (`invalid_params` for an unknown `sort` or `direction`, same
    /// messages as the TS `readListQuery`), clamps the page and its size and trims the search.
    pub fn new(
        sorts: &Sorts,
        page: Option<i64>,
        per_page: Option<i64>,
        sort: Option<String>,
        direction: Option<String>,
        search: Option<String>,
    ) -> AppResult<Self> {
        let keys: Vec<&str> = sorts.keys.iter().map(|(k, _)| *k).collect();
        let sort = sort.as_deref().unwrap_or(sorts.default.0);
        check_one_of("sort", sort, &keys)?;
        let direction = direction.as_deref().unwrap_or(sorts.default.1);
        check_one_of("direction", direction, &["asc", "desc"])?;
        let column = sorts
            .keys
            .iter()
            .find(|(k, _)| *k == sort)
            .map_or(sorts.keys[0].1, |(_, sql)| *sql);
        let direction = if direction == "asc" { "ASC" } else { "DESC" };
        Ok(ListQuery {
            page: page.unwrap_or(1).max(1),
            per_page: per_page.unwrap_or(DEFAULT_PER_PAGE).clamp(1, MAX_PER_PAGE),
            order_by: format!("{column} {direction}, {}", sorts.tie_breaker),
            search: crate::validation::js_trim(search.as_deref().unwrap_or("")).to_string(),
        })
    }

    pub fn offset(&self) -> i64 {
        (self.page - 1) * self.per_page
    }
}

/// Runs a list query (a `SELECT ... WHERE ...` without ORDER BY): its total, and the requested
/// page sorted by `list.order_by`.
pub fn paginate<T>(
    conn: &Connection,
    sql: &str,
    params: &[&dyn ToSql],
    list: &ListQuery,
    map: impl FnMut(&Row) -> rusqlite::Result<T>,
) -> AppResult<Paginated<T>> {
    let total: i64 = conn.query_row(&format!("SELECT COUNT(*) FROM ({sql})"), params, |r| {
        r.get(0)
    })?;
    let page_sql = format!(
        "{sql} ORDER BY {} LIMIT {} OFFSET {}",
        list.order_by,
        list.per_page,
        list.offset()
    );
    let mut stmt = conn.prepare(&page_sql)?;
    let items = stmt
        .query_map(params, map)?
        .collect::<Result<Vec<_>, _>>()?;
    Ok(Paginated {
        items,
        total,
        page: list.page,
        per_page: list.per_page,
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    const SORTS: Sorts = Sorts {
        keys: &[("name", "x.name"), ("created_at", "x.created_at")],
        default: ("created_at", "desc"),
        tie_breaker: "x.id",
    };

    #[test]
    fn defaults_and_clamping() {
        let q = ListQuery::new(&SORTS, None, None, None, None, None).unwrap();
        assert_eq!(
            (q.page, q.per_page, q.order_by.as_str()),
            (1, 20, "x.created_at DESC, x.id")
        );
        let q = ListQuery::new(
            &SORTS,
            Some(-3),
            Some(1000),
            Some("name".into()),
            Some("asc".into()),
            Some("  a ".into()),
        )
        .unwrap();
        assert_eq!(
            (q.page, q.per_page, q.order_by.as_str()),
            (1, 100, "x.name ASC, x.id")
        );
        assert_eq!(q.search, "a");
        assert_eq!(q.offset(), 0);
    }

    #[test]
    fn rejects_unknown_sorts() {
        let error =
            ListQuery::new(&SORTS, None, None, Some("password".into()), None, None).unwrap_err();
        assert_eq!(
            error.message,
            "Invalid argument `sort`: expected one of name, created_at"
        );
        let error = ListQuery::new(&SORTS, None, None, None, Some("up".into()), None).unwrap_err();
        assert_eq!(
            error.message,
            "Invalid argument `direction`: expected one of asc, desc"
        );
    }
}
