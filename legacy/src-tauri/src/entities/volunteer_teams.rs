//! Volunteer teams (V-02, docs/VOLUNTEERS.md; contract docs/COMMANDS.md §12.2): port of
//! `src/lib/backend/commands/volunteer-teams.ts`. Creating, editing and deleting teams (and
//! choosing their leads) needs `volunteering.manage` on the event; seeing them `volunteer.view`.

use rusqlite::{params, Connection, Row};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::args::Args;
use crate::context::Ctx;
use crate::entities::users::{self, CurrentUser};
use crate::entities::volunteer_common::{
    color, deny_unless_manager, deny_unless_viewer, free_text, team_lead_ids,
};
use crate::error::{AppError, AppResult, Violation};
use crate::list::{paginate, ListQuery, Sorts};
use crate::models::{DateTimeString, DeleteBlocker, DependentKind, Id, Paginated, Ref};
use crate::permissions::owner_scope;
use crate::sql::{all, api_datetime, exists, format_db_datetime, new_id, one};
use crate::validation::{collect, js_trim, required_id, required_text};

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct VolunteerTeam {
    pub id: Id,
    pub event_id: Id,
    pub event_name: String,
    pub name: String,
    pub description: String,
    /// `#rrggbb` (lowercase) or `None`.
    pub color: Option<String>,
    /// Team leads (V-02): user ids, and `Ref`s `"username (email)"` sorted by username.
    pub lead_ids: Vec<Id>,
    pub leads: Vec<Ref>,
    pub posts_count: i64,
    pub created_at: DateTimeString,
    pub updated_at: DateTimeString,
}

pub const SORTS: Sorts = Sorts {
    keys: &[
        ("name", "vt.name COLLATE NOCASE"),
        ("event_name", "e.name COLLATE NOCASE"),
        ("created_at", "vt.created_at"),
    ],
    default: ("name", "asc"),
    tie_breaker: "vt.id",
};

const SELECT: &str = "SELECT vt.id, vt.event_id, e.name AS event_name, vt.name, vt.description,
        vt.color, (SELECT COUNT(*) FROM volunteer_posts vp WHERE vp.team_id = vt.id) AS posts_count,
        vt.created_at, vt.updated_at
    FROM volunteer_teams vt JOIN events e ON e.id = vt.event_id";

fn to_team(row: &Row) -> rusqlite::Result<VolunteerTeam> {
    Ok(VolunteerTeam {
        id: row.get("id")?,
        event_id: row.get("event_id")?,
        event_name: row.get("event_name")?,
        name: row.get("name")?,
        description: row.get("description")?,
        color: row.get("color")?,
        lead_ids: Vec::new(),
        leads: Vec::new(),
        posts_count: row.get("posts_count")?,
        created_at: api_datetime(row, "created_at")?,
        updated_at: api_datetime(row, "updated_at")?,
    })
}

/// Fills `lead_ids` (by user id) and `leads` (by username, then id).
fn with_leads(conn: &Connection, mut team: VolunteerTeam) -> AppResult<VolunteerTeam> {
    team.lead_ids = team_lead_ids(conn, &team.id)?;
    team.leads = all(
        conn,
        "SELECT u.id, u.username, u.email FROM volunteer_team_leads l JOIN users u ON u.id = l.user_id
         WHERE l.team_id = ?1 ORDER BY u.username COLLATE NOCASE, u.id",
        [&team.id],
        users::label_ref,
    )?;
    Ok(team)
}

/// `list_volunteer_teams`: teams of the events the user created or leads a team of (admin: all),
/// optionally of one event.
pub fn list(
    conn: &Connection,
    user: &CurrentUser,
    list: &ListQuery,
    event_id: Option<String>,
) -> AppResult<Paginated<VolunteerTeam>> {
    let page = paginate(
        conn,
        &format!(
            "{SELECT}
             WHERE (?1 IS NULL
                    OR EXISTS (SELECT 1 FROM event_creators sc WHERE sc.event_id = vt.event_id AND sc.user_id = ?1)
                    OR EXISTS (SELECT 1 FROM volunteer_team_leads sl JOIN volunteer_teams st ON st.id = sl.team_id
                               WHERE st.event_id = vt.event_id AND sl.user_id = ?1))
               AND (?2 IS NULL OR vt.event_id = ?2)
               AND search_match(?3, vt.name, e.name)"
        ),
        params![owner_scope(user), event_id, list.search],
        list,
        to_team,
    )?;
    let items = page
        .items
        .into_iter()
        .map(|team| with_leads(conn, team))
        .collect::<AppResult<_>>()?;
    Ok(Paginated { items, ..page })
}

/// The team `id`, `not_found` if missing. No permission check.
pub fn find(conn: &Connection, id: &str) -> AppResult<VolunteerTeam> {
    let team = one(conn, &format!("{SELECT} WHERE vt.id = ?1"), [id], to_team)?;
    with_leads(conn, team)
}

/// The team, if the user has `volunteer.view` on its event (`not_found`, then `forbidden`).
pub fn find_visible(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<VolunteerTeam> {
    let team = find(conn, id)?;
    deny_unless_viewer(conn, ctx, &team.event_id)?;
    Ok(team)
}

/// The team, if the user has `volunteering.manage` on its event (`not_found`, then `forbidden`).
pub fn find_managed(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<VolunteerTeam> {
    let team = find(conn, id)?;
    deny_unless_manager(conn, ctx, &team.event_id)?;
    Ok(team)
}

/// `payload` of `create_volunteer_team` / `update_volunteer_team`.
pub struct VolunteerTeamInput {
    pub event_id: String,
    pub name: String,
    pub description: String,
    pub color: Option<String>,
    /// `None` = unchanged (update without `lead_ids`).
    pub lead_ids: Option<Vec<String>>,
}

impl VolunteerTeamInput {
    /// Violations, in this order: `name`, `event_id` (required; unknown → `validators.not_found`;
    /// update: another event → `validators.cannot_change`), `color`, `lead_ids`
    /// (`validators.user_not_found`). On create, an existing event the user cannot manage →
    /// `forbidden` at once.
    pub fn from_payload(
        conn: &Connection,
        ctx: &Ctx,
        payload: &Value,
        current: Option<&VolunteerTeam>,
    ) -> AppResult<Self> {
        let payload = Args::object_param("payload", payload)?;
        let mut violations = Vec::new();
        let v = &mut violations;
        let name = required_text(&payload, "name", v, None)?;
        let event_id = required_id(&payload, "event_id", v)?;
        if !event_id.is_empty() {
            match current {
                Some(team) if team.event_id != event_id => {
                    v.push(Violation::new("event_id", "validators.cannot_change"));
                }
                Some(_) => {}
                None if exists(conn, "SELECT 1 FROM events WHERE id = ?1", [&event_id])? => {
                    deny_unless_manager(conn, ctx, &event_id)?;
                }
                None => v.push(Violation::new("event_id", "validators.not_found")),
            }
        }
        let description = free_text(&payload, "description")?;
        let color = color(&payload, "color", v)?;
        let lead_ids = if payload.has("lead_ids") || current.is_none() {
            let ids = match payload.value("lead_ids") {
                Some(Value::Null) => Vec::new(),
                _ => payload.string_list("lead_ids", Some(Vec::new()))?,
            };
            let mut unique: Vec<String> = Vec::new();
            for id in ids {
                let id = js_trim(&id);
                if !id.is_empty() && !unique.iter().any(|u| u == id) {
                    unique.push(id.to_string());
                }
            }
            for id in &unique {
                if !exists(conn, "SELECT 1 FROM users WHERE id = ?1", [id])? {
                    v.push(Violation::new("lead_ids", "validators.user_not_found"));
                    break;
                }
            }
            Some(unique)
        } else {
            None
        };
        collect(violations)?;
        Ok(VolunteerTeamInput {
            event_id,
            name,
            description,
            color,
            lead_ids,
        })
    }
}

fn write_leads(conn: &Connection, team_id: &str, lead_ids: &Option<Vec<String>>) -> AppResult<()> {
    let Some(lead_ids) = lead_ids else {
        return Ok(());
    };
    conn.execute(
        "DELETE FROM volunteer_team_leads WHERE team_id = ?1",
        [team_id],
    )?;
    for user_id in lead_ids {
        conn.execute(
            "INSERT INTO volunteer_team_leads (team_id, user_id) VALUES (?1, ?2)",
            [team_id, user_id],
        )?;
    }
    Ok(())
}

/// `create_volunteer_team` (the event was checked by [`VolunteerTeamInput::from_payload`]).
pub fn create(conn: &Connection, ctx: &Ctx, input: VolunteerTeamInput) -> AppResult<VolunteerTeam> {
    let id = new_id();
    let tx = conn.unchecked_transaction()?;
    tx.execute(
        "INSERT INTO volunteer_teams (id, event_id, name, description, color, created_at, updated_at)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?6)",
        params![
            id,
            input.event_id,
            input.name,
            input.description,
            input.color,
            format_db_datetime(&ctx.now)
        ],
    )?;
    write_leads(&tx, &id, &input.lead_ids)?;
    tx.commit()?;
    find(conn, &id)
}

/// `update_volunteer_team`: the event never changes; `lead_ids` replaced when given.
pub fn update(
    conn: &Connection,
    ctx: &Ctx,
    team: &VolunteerTeam,
    input: VolunteerTeamInput,
) -> AppResult<VolunteerTeam> {
    let tx = conn.unchecked_transaction()?;
    tx.execute(
        "UPDATE volunteer_teams SET name = ?1, description = ?2, color = ?3, updated_at = ?4
         WHERE id = ?5",
        params![
            input.name,
            input.description,
            input.color,
            format_db_datetime(&ctx.now),
            team.id
        ],
    )?;
    write_leads(&tx, &team.id, &input.lead_ids)?;
    tx.commit()?;
    find(conn, &team.id)
}

/// `delete_volunteer_team`: refused while the team has posts (BR-V-16); its leads go with it.
pub fn delete(conn: &Connection, team: &VolunteerTeam) -> AppResult<()> {
    if team.posts_count > 0 {
        return Err(AppError::has_dependents(vec![DeleteBlocker::new(
            DependentKind::VolunteerPost,
            team.posts_count,
        )]));
    }
    conn.execute("DELETE FROM volunteer_teams WHERE id = ?1", [&team.id])?;
    Ok(())
}
