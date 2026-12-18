//! Result types shared by several entities (mirror of `src/lib/types.ts`, snake_case JSON). The
//! type of each entity lives in its `entities/<entity>.rs`.

use serde::{Deserialize, Serialize};

pub type Id = String;
/// `YYYY-MM-DDTHH:mm:ss`, local wall-clock time without timezone.
pub type DateTimeString = String;
/// Free-form equipment list: name → quantity (insertion order kept, like `JSON.stringify`).
pub type Equipment = serde_json::Map<String, serde_json::Value>;

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Paginated<T> {
    pub items: Vec<T>,
    pub total: i64,
    pub page: i64,
    pub per_page: i64,
}

/// Kinds of children that can block a deletion (`DeleteBlocker.kind`, QUIRKS-1 Q-23).
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum DependentKind {
    Floor,
    Room,
    Booth,
    Event,
    TimeSlot,
    ScheduledActivity,
    // Volunteer management (docs/VOLUNTEERS.md BR-V-16, C.1).
    VolunteerTeam,
    Volunteer,
    VolunteerPost,
    VolunteerShift,
    VolunteerAssignment,
}

/// Children of one kind that block a `delete_*` (`conflict` `errors.delete_has_dependents`).
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct DeleteBlocker {
    pub kind: DependentKind,
    pub count: i64,
}

impl DeleteBlocker {
    pub fn new(kind: DependentKind, count: i64) -> Self {
        DeleteBlocker { kind, count }
    }
}

/// Kind of a nested layout item (`KeptLayoutItem.kind`).
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum LayoutKind {
    Floor,
    Room,
    Booth,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum KeptReason {
    UsedByTimeSlots,
}

/// A nested item the save did NOT delete although the payload removed it (QUIRKS-1 Q-13): it (or
/// one of its booths) is used by time slots, so it is kept with its whole subtree.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct KeptLayoutItem {
    pub kind: LayoutKind,
    pub id: Id,
    /// `name` of the item (floor, room or booth name).
    pub name: String,
    /// BR-050 style: `"<venue> - <floor>"`, `"<venue> - <floor> - <room>"`, booth label.
    pub label: String,
    pub reason: KeptReason,
    /// Number of time slots using the item's booths.
    pub time_slots_count: i64,
}

/// Result of `create_*`/`update_*` of venues, floors and rooms (TS `LayoutSaveResult<T>`): the
/// entity's fields + `kept`.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct LayoutSaveResult<T> {
    #[serde(flatten)]
    pub entity: T,
    pub kept: Vec<KeptLayoutItem>,
}

/// A `{ id, name }` pair, used for select options and nested relations.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Ref {
    pub id: Id,
    pub name: String,
}

impl Ref {
    /// Row mapping of `SELECT id, name ...`.
    pub fn from_row(row: &rusqlite::Row) -> rusqlite::Result<Self> {
        Ok(Ref {
            id: row.get(0)?,
            name: row.get(1)?,
        })
    }
}

// ---------------------------------------------------------------------------------------------
// Batch delete (ADM-023, SPEC D-5)

/// Entities whose back-office list has a batch delete action (`DELETABLE_ENTITIES` of types.ts).
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum DeletableEntity {
    Venue,
    Floor,
    Room,
    Booth,
    Event,
    TimeSlot,
    Activity,
}

impl DeletableEntity {
    /// Every variant, in the order of `DELETABLE_ENTITIES`.
    pub const ALL: [DeletableEntity; 7] = [
        DeletableEntity::Venue,
        DeletableEntity::Floor,
        DeletableEntity::Room,
        DeletableEntity::Booth,
        DeletableEntity::Event,
        DeletableEntity::TimeSlot,
        DeletableEntity::Activity,
    ];

    pub fn as_str(self) -> &'static str {
        match self {
            DeletableEntity::Venue => "venue",
            DeletableEntity::Floor => "floor",
            DeletableEntity::Room => "room",
            DeletableEntity::Booth => "booth",
            DeletableEntity::Event => "event",
            DeletableEntity::TimeSlot => "time_slot",
            DeletableEntity::Activity => "activity",
        }
    }

    pub fn parse(value: &str) -> Option<Self> {
        Self::ALL.into_iter().find(|e| e.as_str() == value)
    }
}

/// An item `delete_many` did not delete, with the error its single `delete_*` command gave.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct DeleteManyRefusal {
    pub id: Id,
    pub code: String,
    /// i18n key (`errors.delete_has_dependents`, `errors.not_found`...).
    pub message: String,
    /// Children that block the deletion (`conflict` only; `[]` for other codes).
    pub blocking: Vec<DeleteBlocker>,
}

#[derive(Debug, Clone, PartialEq, Default, Serialize, Deserialize)]
pub struct DeleteManyResult {
    pub deleted: Vec<Id>,
    pub refused: Vec<DeleteManyRefusal>,
}
