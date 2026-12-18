//! Nested editing of a venue layout (venue → floors → rooms → booths, BR-039, OQ-016 decision
//! D-3), shared by `floors.rs`, `rooms.rs` and `booths.rs` (port of
//! `src/lib/backend/commands/layout.ts`):
//!
//! - a nested list that is absent leaves the children untouched;
//! - a list that is present is the complete list of children: items with an `id` update that child
//!   (it must already belong to the same parent, else `validators.not_found` on `<path>.id`), items
//!   without `id` are created, existing children that are absent are deleted with their subtree,
//!   unless a time slot uses one of their booths: then the item is KEPT whole and reported in the
//!   result's `kept` (QUIRKS-1 Q-13), and the rest of the save goes on.
//!
//! Violations use dotted paths: `floors.0.rooms.1.booths.2.name`.

use std::collections::HashSet;

use rusqlite::{Connection, OptionalExtension};

use crate::error::{AppResult, Violation};
use crate::models::{KeptLayoutItem, KeptReason, LayoutKind};

/// The ids given in a nested list (`(id, path)` of each item) must be children of the parent
/// (`existing`) and appear once, else `validators.not_found` on `<path>id`.
pub fn check_ids<'a>(
    items: impl Iterator<Item = (&'a Option<String>, &'a str)>,
    existing: &[String],
    violations: &mut Vec<Violation>,
) {
    let mut seen = HashSet::new();
    for (id, path) in items {
        let Some(id) = id else { continue };
        if !existing.contains(id) || seen.contains(id) {
            violations.push(Violation::new(&format!("{path}id"), "validators.not_found"));
        }
        seen.insert(id.clone());
    }
}

/// The id of a nested item when it is an existing child (`None` for a new item or a wrong id).
pub fn existing_id(id: &Option<String>, existing: &[String]) -> Option<String> {
    id.as_ref().filter(|i| existing.contains(i)).cloned()
}

/// The existing children (`existing`, in `rowid` order) that the payload left out.
pub fn absent<'a>(
    existing: Vec<String>,
    listed: impl Iterator<Item = &'a Option<String>>,
) -> Vec<String> {
    let listed: Vec<&str> = listed.filter_map(|id| id.as_deref()).collect();
    existing
        .into_iter()
        .filter(|id| !listed.contains(&id.as_str()))
        .collect()
}

/// Q-13: a removed item whose booths are used by `time_slots_count` time slots is kept; `label_sql`
/// selects its `name` and BR-050 label (`?1` = its id).
pub fn kept_item(
    conn: &Connection,
    kind: LayoutKind,
    id: &str,
    time_slots_count: i64,
    label_sql: &str,
) -> AppResult<KeptLayoutItem> {
    let (name, label): (Option<String>, Option<String>) = conn
        .query_row(label_sql, [id], |r| Ok((r.get(0)?, r.get(1)?)))
        .optional()?
        .unwrap_or((None, None));
    Ok(KeptLayoutItem {
        kind,
        id: id.to_string(),
        name: name.unwrap_or_default(),
        label: label.unwrap_or_default(),
        reason: KeptReason::UsedByTimeSlots,
        time_slots_count,
    })
}
