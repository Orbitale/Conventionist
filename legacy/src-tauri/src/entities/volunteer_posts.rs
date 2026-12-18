//! Volunteer posts / missions (V-03, docs/VOLUNTEERS.md; contract docs/COMMANDS.md §12.3): port of
//! `src/lib/backend/commands/volunteer-posts.ts`. Editing needs `volunteer_team.manage` on the
//! post's team (event creators + team leads); seeing them `volunteer.view`. A post may take place
//! on a booth of the event's venue (BR-V-03).

use rusqlite::{params, Connection, OptionalExtension, Row};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::args::Args;
use crate::context::Ctx;
use crate::entities::users::CurrentUser;
use crate::entities::volunteer_common::{
    deny_unless_team_manager, deny_unless_viewer, free_text, string_set,
};
use crate::error::{AppError, AppResult, Violation};
use crate::list::{paginate, ListQuery, Sorts};
use crate::models::{DateTimeString, DeleteBlocker, DependentKind, Id, Paginated};
use crate::permissions::owner_scope;
use crate::sql::{api_datetime, format_db_datetime, new_id, one};
use crate::validation::{collect, optional_id, required_id, required_text};

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct VolunteerPost {
    pub id: Id,
    pub team_id: Id,
    pub team_name: String,
    pub team_color: Option<String>,
    pub event_id: Id,
    pub event_name: String,
    pub name: String,
    pub instructions: String,
    pub required_skills: Vec<String>,
    pub booth_id: Option<Id>,
    /// BR-050 label of the booth, `None` without booth.
    pub booth_label: Option<String>,
    pub shifts_count: i64,
    pub created_at: DateTimeString,
    pub updated_at: DateTimeString,
}

pub const SORTS: Sorts = Sorts {
    keys: &[
        ("name", "vp.name COLLATE NOCASE"),
        ("team_name", "vt.name COLLATE NOCASE"),
        ("created_at", "vp.created_at"),
    ],
    default: ("name", "asc"),
    tie_breaker: "vp.id",
};

const SELECT: &str = "SELECT vp.id, vp.team_id, vt.name AS team_name, vt.color AS team_color,
        vt.event_id, e.name AS event_name, vp.name, vp.instructions, vp.required_skills, vp.booth_id,
        (SELECT v.name || ' - ' || f.name || ' - ' || r.name || ' - ' || b.name
         FROM booths b JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id
              JOIN venues v ON v.id = f.venue_id
         WHERE b.id = vp.booth_id) AS booth_label,
        (SELECT COUNT(*) FROM volunteer_shifts vs WHERE vs.post_id = vp.id) AS shifts_count,
        vp.created_at, vp.updated_at
    FROM volunteer_posts vp JOIN volunteer_teams vt ON vt.id = vp.team_id
         JOIN events e ON e.id = vt.event_id";

/// A JSON array of strings column (`[]` when invalid, like the TS `parseJson` fallback).
pub fn parse_string_list(value: &str) -> Vec<String> {
    serde_json::from_str(value).unwrap_or_default()
}

pub fn string_list_json(values: &[String]) -> String {
    serde_json::to_string(values).unwrap_or_else(|_| "[]".to_string())
}

fn to_post(row: &Row) -> rusqlite::Result<VolunteerPost> {
    Ok(VolunteerPost {
        id: row.get("id")?,
        team_id: row.get("team_id")?,
        team_name: row.get("team_name")?,
        team_color: row.get("team_color")?,
        event_id: row.get("event_id")?,
        event_name: row.get("event_name")?,
        name: row.get("name")?,
        instructions: row.get("instructions")?,
        required_skills: parse_string_list(&row.get::<_, String>("required_skills")?),
        booth_id: row.get("booth_id")?,
        booth_label: row.get("booth_label")?,
        shifts_count: row.get("shifts_count")?,
        created_at: api_datetime(row, "created_at")?,
        updated_at: api_datetime(row, "updated_at")?,
    })
}

/// `list_volunteer_posts`: posts of the events the user created or leads a team of (admin: all),
/// optionally of one event / team.
pub fn list(
    conn: &Connection,
    user: &CurrentUser,
    list: &ListQuery,
    event_id: Option<String>,
    team_id: Option<String>,
) -> AppResult<Paginated<VolunteerPost>> {
    paginate(
        conn,
        &format!(
            "{SELECT}
             WHERE (?1 IS NULL
                    OR EXISTS (SELECT 1 FROM event_creators sc WHERE sc.event_id = vt.event_id AND sc.user_id = ?1)
                    OR EXISTS (SELECT 1 FROM volunteer_team_leads sl JOIN volunteer_teams st ON st.id = sl.team_id
                               WHERE st.event_id = vt.event_id AND sl.user_id = ?1))
               AND (?2 IS NULL OR vt.event_id = ?2)
               AND (?3 IS NULL OR vp.team_id = ?3)
               AND search_match(?4, vp.name, vt.name)"
        ),
        params![owner_scope(user), event_id, team_id, list.search],
        list,
        to_post,
    )
}

/// The post `id`, `not_found` if missing. No permission check.
pub fn find(conn: &Connection, id: &str) -> AppResult<VolunteerPost> {
    one(conn, &format!("{SELECT} WHERE vp.id = ?1"), [id], to_post)
}

/// The post, if the user has `volunteer.view` on its event (`not_found`, then `forbidden`).
pub fn find_visible(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<VolunteerPost> {
    let post = find(conn, id)?;
    deny_unless_viewer(conn, ctx, &post.event_id)?;
    Ok(post)
}

/// The post, if the user has `volunteer_team.manage` on its team (`not_found`, then `forbidden`).
pub fn find_managed(conn: &Connection, ctx: &Ctx, id: &str) -> AppResult<VolunteerPost> {
    let post = find(conn, id)?;
    deny_unless_team_manager(conn, ctx, &post.event_id, &post.team_id)?;
    Ok(post)
}

/// `payload` of `create_volunteer_post` / `update_volunteer_post`.
pub struct VolunteerPostInput {
    pub team_id: String,
    pub name: String,
    pub instructions: String,
    pub required_skills: Vec<String>,
    pub booth_id: Option<String>,
}

impl VolunteerPostInput {
    /// Violations, in this order: `name`, `team_id` (required; unknown → `validators.not_found`;
    /// update: another team → `validators.cannot_change`), `required_skills` (BR-V-04),
    /// `booth_id` (unknown → `validators.not_found`, not in the event's venue →
    /// `validators.booth_not_in_venue`, BR-V-03). On create, an existing team the user cannot
    /// manage → `forbidden` at once.
    pub fn from_payload(
        conn: &Connection,
        ctx: &Ctx,
        payload: &Value,
        current: Option<&VolunteerPost>,
    ) -> AppResult<Self> {
        let payload = Args::object_param("payload", payload)?;
        let mut violations = Vec::new();
        let v = &mut violations;
        let name = required_text(&payload, "name", v, None)?;
        let team_id = required_id(&payload, "team_id", v)?;
        let mut venue_id: Option<String> = None;
        if current.is_some_and(|post| !team_id.is_empty() && post.team_id != team_id) {
            v.push(Violation::new("team_id", "validators.cannot_change"));
        } else if !team_id.is_empty() {
            let team: Option<(String, String)> = conn
                .query_row(
                    "SELECT vt.event_id, e.venue_id FROM volunteer_teams vt
                          JOIN events e ON e.id = vt.event_id
                     WHERE vt.id = ?1",
                    [&team_id],
                    |r| Ok((r.get(0)?, r.get(1)?)),
                )
                .optional()?;
            match team {
                None => v.push(Violation::new("team_id", "validators.not_found")),
                Some((event_id, team_venue_id)) => {
                    venue_id = Some(team_venue_id);
                    if current.is_none() {
                        deny_unless_team_manager(conn, ctx, &event_id, &team_id)?;
                    }
                }
            }
        }
        let instructions = free_text(&payload, "instructions")?;
        let required_skills = string_set(&payload, "required_skills", v, true)?;
        let booth_id = optional_id(&payload, "booth_id")?;
        if let Some(booth_id) = &booth_id {
            let booth_venue_id: Option<String> = conn
                .query_row(
                    "SELECT f.venue_id FROM booths b JOIN rooms r ON r.id = b.room_id
                          JOIN floors f ON f.id = r.floor_id
                     WHERE b.id = ?1",
                    [booth_id],
                    |r| r.get(0),
                )
                .optional()?;
            match booth_venue_id {
                None => v.push(Violation::new("booth_id", "validators.not_found")),
                Some(booth_venue) if venue_id.as_ref().is_some_and(|id| *id != booth_venue) => {
                    v.push(Violation::new("booth_id", "validators.booth_not_in_venue"));
                }
                Some(_) => {}
            }
        }
        collect(violations)?;
        Ok(VolunteerPostInput {
            team_id,
            name,
            instructions,
            required_skills,
            booth_id,
        })
    }
}

/// `create_volunteer_post` (the team was checked by [`VolunteerPostInput::from_payload`]).
pub fn create(conn: &Connection, ctx: &Ctx, input: VolunteerPostInput) -> AppResult<VolunteerPost> {
    let id = new_id();
    conn.execute(
        "INSERT INTO volunteer_posts (id, team_id, name, instructions, required_skills, booth_id,
             created_at, updated_at)
         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?7)",
        params![
            id,
            input.team_id,
            input.name,
            input.instructions,
            string_list_json(&input.required_skills),
            input.booth_id,
            format_db_datetime(&ctx.now)
        ],
    )?;
    find(conn, &id)
}

/// `update_volunteer_post`: the team never changes.
pub fn update(
    conn: &Connection,
    ctx: &Ctx,
    post: &VolunteerPost,
    input: VolunteerPostInput,
) -> AppResult<VolunteerPost> {
    conn.execute(
        "UPDATE volunteer_posts SET name = ?1, instructions = ?2, required_skills = ?3,
             booth_id = ?4, updated_at = ?5
         WHERE id = ?6",
        params![
            input.name,
            input.instructions,
            string_list_json(&input.required_skills),
            input.booth_id,
            format_db_datetime(&ctx.now),
            post.id
        ],
    )?;
    find(conn, &post.id)
}

/// `delete_volunteer_post`: refused while the post has shifts (BR-V-16).
pub fn delete(conn: &Connection, post: &VolunteerPost) -> AppResult<()> {
    if post.shifts_count > 0 {
        return Err(AppError::has_dependents(vec![DeleteBlocker::new(
            DependentKind::VolunteerShift,
            post.shifts_count,
        )]));
    }
    conn.execute("DELETE FROM volunteer_posts WHERE id = ?1", [&post.id])?;
    Ok(())
}
