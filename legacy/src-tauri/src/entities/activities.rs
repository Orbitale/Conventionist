//! Activities (ADM-010): port of `src/lib/backend/commands/activities.ts` (legacy
//! `src/Entity/Activity.php`, `ActivityVoter.php`).

use chrono::NaiveDateTime;
use rusqlite::{params, Connection, Row};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::args::Args;
use crate::context::Ctx;
use crate::entities::users::{self, CurrentUser};
use crate::error::{AppError, AppResult};
use crate::list::{paginate, ListQuery, Sorts};
use crate::models::{DateTimeString, DeleteBlocker, DependentKind, Equipment, Id, Paginated, Ref};
use crate::permissions::{deny_unless_granted, owner_scope, Permission, Subject};
use crate::sql::{
    all, api_datetime, count, equipment_json, format_db_datetime, new_id, one, parse_equipment,
    split_ids,
};
use crate::validation::{collect, equipment, js_trim, optional_positive_integer, required_text};

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Activity {
    pub id: Id,
    pub name: String,
    pub description: String,
    pub max_number_of_participants: Option<i64>,
    pub needed_equipment: Equipment,
    pub creator_ids: Vec<Id>,
    /// Creators with `name = "username (email)"`, sorted by username.
    pub creators: Vec<Ref>,
    pub created_at: DateTimeString,
    pub updated_at: DateTimeString,
}

pub const SORTS: Sorts = Sorts {
    keys: &[
        ("name", "a.name COLLATE NOCASE"),
        ("max_number_of_participants", "a.max_number_of_participants"),
        ("created_at", "a.created_at"),
    ],
    default: ("name", "asc"),
    tie_breaker: "a.id",
};

const SELECT: &str = "SELECT a.id, a.name, a.description, a.max_number_of_participants,
        a.needed_equipment, a.created_at, a.updated_at,
        (SELECT GROUP_CONCAT(c.user_id) FROM activity_creators c WHERE c.activity_id = a.id) AS creator_ids
    FROM activities a";

fn to_activity(row: &Row) -> rusqlite::Result<Activity> {
    Ok(Activity {
        id: row.get("id")?,
        name: row.get("name")?,
        description: row
            .get::<_, Option<String>>("description")?
            .unwrap_or_default(),
        max_number_of_participants: row.get("max_number_of_participants")?,
        needed_equipment: parse_equipment(&row.get::<_, String>("needed_equipment")?),
        creator_ids: split_ids(row.get("creator_ids")?),
        creators: Vec::new(),
        created_at: api_datetime(row, "created_at")?,
        updated_at: api_datetime(row, "updated_at")?,
    })
}

fn creators(conn: &Connection, activity_id: &str) -> AppResult<Vec<Ref>> {
    all(
        conn,
        "SELECT u.id, u.username, u.email FROM activity_creators c JOIN users u ON u.id = c.user_id
         WHERE c.activity_id = ?1 ORDER BY u.username COLLATE NOCASE, u.id",
        [activity_id],
        users::label_ref,
    )
}

/// `list_activities`: the activities the user created (admin: all), with their creators (Q-14).
pub fn list(
    conn: &Connection,
    user: &CurrentUser,
    list: &ListQuery,
) -> AppResult<Paginated<Activity>> {
    let mut page = paginate(
        conn,
        &format!(
            "{SELECT}
             WHERE (?1 IS NULL OR EXISTS (SELECT 1 FROM activity_creators c WHERE c.activity_id = a.id AND c.user_id = ?1))
               AND search_match(?2, a.name, a.description)"
        ),
        params![owner_scope(user), list.search],
        list,
        to_activity,
    )?;
    for activity in &mut page.items {
        activity.creators = creators(conn, &activity.id)?;
    }
    Ok(page)
}

/// The activity `id` with its creators, `not_found` if missing. No permission check.
pub fn find(conn: &Connection, id: &str) -> AppResult<Activity> {
    let mut activity = one(
        conn,
        &format!("{SELECT} WHERE a.id = ?1"),
        [id],
        to_activity,
    )?;
    activity.creators = creators(conn, id)?;
    Ok(activity)
}

/// The activity, if the user has `permission` on it (`not_found`, then `forbidden`).
pub fn find_granted(
    conn: &Connection,
    ctx: &Ctx,
    permission: Permission,
    id: &str,
) -> AppResult<Activity> {
    let activity = find(conn, id)?;
    deny_unless_granted(
        ctx,
        permission,
        Some(&Subject::creators(&activity.creator_ids)),
    )?;
    Ok(activity)
}

/// `payload` of `create_activity` / `update_activity`, and the new activity of a public proposal.
pub struct ActivityInput {
    pub name: String,
    pub description: String,
    pub max_number_of_participants: Option<i64>,
    pub needed_equipment: Equipment,
    pub creator_ids: Vec<String>,
}

impl ActivityInput {
    pub fn from_payload(conn: &Connection, user: &CurrentUser, payload: &Value) -> AppResult<Self> {
        let payload = Args::object_param("payload", payload)?;
        let mut violations = Vec::new();
        let name = required_text(&payload, "name", &mut violations, None)?;
        let description =
            js_trim(&payload.optional_string("description")?.unwrap_or_default()).to_string();
        let max_number_of_participants =
            optional_positive_integer(&payload, "max_number_of_participants", &mut violations)?;
        let needed_equipment = equipment(&payload, "needed_equipment", &mut violations)?;
        let ids = payload.string_list("creator_ids", Some(Vec::new()))?;
        let creator_ids = users::resolve_creator_ids(conn, user, &ids, &mut violations)?;
        collect(violations)?;
        Ok(ActivityInput {
            name,
            description,
            max_number_of_participants,
            needed_equipment,
            creator_ids,
        })
    }
}

/// Inserts an activity and returns its id (`create_activity`, public proposals BR-035).
pub fn insert(conn: &Connection, input: &ActivityInput, now: &NaiveDateTime) -> AppResult<String> {
    let id = new_id();
    conn.execute(
        "INSERT INTO activities (id, name, description, max_number_of_participants,
             needed_equipment, created_at, updated_at)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?6)",
        params![
            id,
            input.name,
            input.description,
            input.max_number_of_participants,
            equipment_json(&input.needed_equipment),
            format_db_datetime(now)
        ],
    )?;
    set_creators(conn, &id, &input.creator_ids)?;
    Ok(id)
}

/// `create_activity`.
pub fn create(conn: &Connection, ctx: &Ctx, input: ActivityInput) -> AppResult<Activity> {
    let tx = conn.unchecked_transaction()?;
    let id = insert(&tx, &input, &ctx.now)?;
    tx.commit()?;
    find(conn, &id)
}

/// `update_activity`.
pub fn update(
    conn: &Connection,
    ctx: &Ctx,
    activity: &Activity,
    input: ActivityInput,
) -> AppResult<Activity> {
    let tx = conn.unchecked_transaction()?;
    tx.execute(
        "UPDATE activities SET name = ?1, description = ?2, max_number_of_participants = ?3,
             needed_equipment = ?4, updated_at = ?5
         WHERE id = ?6",
        params![
            input.name,
            input.description,
            input.max_number_of_participants,
            equipment_json(&input.needed_equipment),
            format_db_datetime(&ctx.now),
            activity.id
        ],
    )?;
    set_creators(&tx, &activity.id, &input.creator_ids)?;
    tx.commit()?;
    find(conn, &activity.id)
}

fn set_creators(conn: &Connection, activity_id: &str, user_ids: &[String]) -> AppResult<()> {
    conn.execute(
        "DELETE FROM activity_creators WHERE activity_id = ?1",
        [activity_id],
    )?;
    for user_id in user_ids {
        conn.execute(
            "INSERT INTO activity_creators (activity_id, user_id) VALUES (?1, ?2)",
            [activity_id, user_id],
        )?;
    }
    Ok(())
}

/// `delete_activity`: refused while the activity is scheduled (Q-23).
pub fn delete(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<()> {
    find_granted(conn, ctx, Permission::ActivityDelete, id)?;
    let used = count(
        conn,
        "SELECT COUNT(*) FROM scheduled_activities WHERE activity_id = ?1",
        [id],
    )?;
    if used > 0 {
        return Err(AppError::has_dependents(vec![DeleteBlocker::new(
            DependentKind::ScheduledActivity,
            used,
        )]));
    }
    conn.execute("DELETE FROM activities WHERE id = ?1", [id])?;
    Ok(())
}

/// `list_my_activities` (BR-036): the activities the user created, by name.
pub fn of_user(conn: &Connection, user_id: &str) -> AppResult<Vec<Ref>> {
    all(
        conn,
        "SELECT a.id, a.name FROM activities a
         WHERE EXISTS (SELECT 1 FROM activity_creators c WHERE c.activity_id = a.id AND c.user_id = ?1)
         ORDER BY a.name COLLATE NOCASE, a.id",
        [user_id],
        Ref::from_row,
    )
}

/// `list_activity_options`: the user's activities (admin: all), by name.
pub fn options(conn: &Connection, user: &CurrentUser) -> AppResult<Vec<Ref>> {
    all(
        conn,
        "SELECT a.id, a.name FROM activities a
         WHERE ?1 IS NULL OR EXISTS (SELECT 1 FROM activity_creators c WHERE c.activity_id = a.id AND c.user_id = ?1)
         ORDER BY a.name COLLATE NOCASE, a.id",
        [owner_scope(user)],
        Ref::from_row,
    )
}

/// Every activity, by name (selectable in a proposal on the local targets, D-4).
pub fn all_refs(conn: &Connection) -> AppResult<Vec<Ref>> {
    all(
        conn,
        "SELECT id, name FROM activities ORDER BY name COLLATE NOCASE, id",
        [],
        Ref::from_row,
    )
}
