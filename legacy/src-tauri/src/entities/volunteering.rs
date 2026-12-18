//! The "Bénévolat" page of an event (V-13 dashboard, V-14 planning, assignment, attendance,
//! applications; docs/VOLUNTEERS.md C.4; contract docs/COMMANDS.md §12.7): port of
//! `src/lib/backend/commands/volunteering.ts`.

use rusqlite::{params, Connection};
use serde::{Deserialize, Serialize};

use crate::context::Ctx;
use crate::entities::users::CurrentUser;
use crate::entities::volunteer_assignments::{self, VolunteerAssignment};
use crate::entities::volunteer_common::{
    can_manage, deny_unless_viewer, team_lead_ids, FillStatus,
};
use crate::entities::volunteer_posts::parse_string_list;
use crate::entities::volunteer_shifts::{self, VolunteerShift};
use crate::entities::volunteers::{self, Volunteer};
use crate::error::AppResult;
use crate::models::{DateTimeString, Id, Ref};
use crate::permissions::owner_scope;
use crate::sql::{all, api_datetime, one};

/// Fill rate of a team, a post or the whole event (BR-V-15).
#[derive(Debug, Clone, Default, PartialEq, Serialize, Deserialize)]
pub struct VolunteerFillStats {
    /// Σ `min_volunteers`.
    pub needed: i64,
    /// Σ capacities.
    pub capacity: i64,
    pub confirmed: i64,
    pub waitlisted: i64,
    pub shifts_count: i64,
    /// Shifts whose `fill_status` is `understaffed`.
    pub understaffed_count: i64,
}

impl VolunteerFillStats {
    /// BR-V-15: adds a shift to a team/post/event total.
    fn add(&mut self, shift: &VolunteerShift) {
        self.needed += shift.min_volunteers;
        self.capacity += shift.capacity;
        self.confirmed += shift.confirmed_count;
        self.waitlisted += shift.waitlisted_count;
        self.shifts_count += 1;
        if shift.fill_status == FillStatus::Understaffed {
            self.understaffed_count += 1;
        }
    }
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct VolunteerTeamStats {
    pub id: Id,
    pub name: String,
    pub description: String,
    pub color: Option<String>,
    pub lead_ids: Vec<Id>,
    #[serde(flatten)]
    pub stats: VolunteerFillStats,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct VolunteerPostStats {
    pub id: Id,
    pub team_id: Id,
    pub name: String,
    pub instructions: String,
    pub required_skills: Vec<String>,
    pub booth_id: Option<Id>,
    pub booth_label: Option<String>,
    #[serde(flatten)]
    pub stats: VolunteerFillStats,
}

/// A shift with its assignments (confirmed first, then waitlisted; each by `created_at`, id).
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct VolunteerShiftDetail {
    #[serde(flatten)]
    pub shift: VolunteerShift,
    pub assignments: Vec<VolunteerAssignment>,
}

/// Event information of the volunteering pages.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct VolunteeringEvent {
    pub id: Id,
    pub name: String,
    pub slug: String,
    pub starts_at: DateTimeString,
    pub ends_at: DateTimeString,
    pub is_published: bool,
    pub allow_volunteer_registration: bool,
}

/// Applications by status (all four keys, zeros included).
#[derive(Debug, Clone, Default, PartialEq, Serialize, Deserialize)]
pub struct VolunteerStatusCounts {
    pub pending: i64,
    pub accepted: i64,
    pub rejected: i64,
    pub withdrawn: i64,
}

#[derive(Debug, Clone, Default, PartialEq, Serialize, Deserialize)]
pub struct VolunteeringTotals {
    #[serde(flatten)]
    pub stats: VolunteerFillStats,
    pub planned_minutes: i64,
    pub worked_minutes: i64,
}

/// `get_volunteering_overview`: dashboard (V-13), planning (V-14), assignment and attendance.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct VolunteeringOverview {
    pub event: VolunteeringEvent,
    /// `volunteering.manage`: settings, teams, applications.
    pub can_manage: bool,
    /// Teams whose posts, shifts and assignments the user manages (`volunteer_team.manage`).
    pub managed_team_ids: Vec<Id>,
    pub teams: Vec<VolunteerTeamStats>,
    pub posts: Vec<VolunteerPostStats>,
    pub shifts: Vec<VolunteerShiftDetail>,
    /// Every application of the event, by name.
    pub volunteers: Vec<Volunteer>,
    pub status_counts: VolunteerStatusCounts,
    /// Accepted volunteers without any confirmed assignment, by name.
    pub unassigned_volunteer_ids: Vec<Id>,
    pub totals: VolunteeringTotals,
}

/// `list_volunteering_events`: events whose volunteering the user can see (`volunteer.view`;
/// admin: all), by `starts_at` descending, then name, id.
pub fn events(conn: &Connection, user: &CurrentUser) -> AppResult<Vec<Ref>> {
    all(
        conn,
        "SELECT e.id, e.name FROM events e
         WHERE ?1 IS NULL
            OR EXISTS (SELECT 1 FROM event_creators sc WHERE sc.event_id = e.id AND sc.user_id = ?1)
            OR EXISTS (SELECT 1 FROM volunteer_team_leads sl JOIN volunteer_teams st ON st.id = sl.team_id
                       WHERE st.event_id = e.id AND sl.user_id = ?1)
         ORDER BY e.starts_at DESC, e.name COLLATE NOCASE, e.id",
        [owner_scope(user)],
        Ref::from_row,
    )
}

/// `get_volunteering_overview(eventId)`: `not_found` → `forbidden` (`volunteer.view`).
pub fn overview(conn: &Connection, ctx: &Ctx, event_id: &str) -> AppResult<VolunteeringOverview> {
    let user = ctx.user()?;
    let event = one(
        conn,
        "SELECT id, name, slug, starts_at, ends_at, is_published, allow_volunteer_registration
         FROM events WHERE id = ?1",
        [event_id],
        |r| {
            Ok(VolunteeringEvent {
                id: r.get("id")?,
                name: r.get("name")?,
                slug: r.get("slug")?,
                starts_at: api_datetime(r, "starts_at")?,
                ends_at: api_datetime(r, "ends_at")?,
                is_published: r.get("is_published")?,
                allow_volunteer_registration: r.get("allow_volunteer_registration")?,
            })
        },
    )?;
    deny_unless_viewer(conn, ctx, event_id)?;
    let can_manage = can_manage(conn, user, event_id)?;

    let mut teams = all(
        conn,
        "SELECT id, name, description, color FROM volunteer_teams WHERE event_id = ?1
         ORDER BY name COLLATE NOCASE, id",
        [event_id],
        |r| {
            Ok(VolunteerTeamStats {
                id: r.get("id")?,
                name: r.get("name")?,
                description: r.get("description")?,
                color: r.get("color")?,
                lead_ids: Vec::new(),
                stats: VolunteerFillStats::default(),
            })
        },
    )?;
    for team in &mut teams {
        team.lead_ids = team_lead_ids(conn, &team.id)?;
    }
    let mut posts = all(
        conn,
        "SELECT vp.id, vp.team_id, vp.name, vp.instructions, vp.required_skills, vp.booth_id,
                (SELECT v.name || ' - ' || f.name || ' - ' || r.name || ' - ' || b.name
                 FROM booths b JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id
                      JOIN venues v ON v.id = f.venue_id
                 WHERE b.id = vp.booth_id) AS booth_label
         FROM volunteer_posts vp JOIN volunteer_teams vt ON vt.id = vp.team_id
         WHERE vt.event_id = ?1
         ORDER BY vt.name COLLATE NOCASE, vt.id, vp.name COLLATE NOCASE, vp.id",
        params![event_id],
        |r| {
            Ok(VolunteerPostStats {
                id: r.get("id")?,
                team_id: r.get("team_id")?,
                name: r.get("name")?,
                instructions: r.get("instructions")?,
                required_skills: parse_string_list(&r.get::<_, String>("required_skills")?),
                booth_id: r.get("booth_id")?,
                booth_label: r.get("booth_label")?,
                stats: VolunteerFillStats::default(),
            })
        },
    )?;

    let mut totals = VolunteeringTotals::default();
    let mut shifts = Vec::new();
    for shift in volunteer_shifts::of_event(conn, event_id)? {
        if let Some(team) = teams.iter_mut().find(|t| t.id == shift.team_id) {
            team.stats.add(&shift);
        }
        if let Some(post) = posts.iter_mut().find(|p| p.id == shift.post_id) {
            post.stats.add(&shift);
        }
        totals.stats.add(&shift);
        let assignments = volunteer_assignments::of_shift(conn, &shift.id)?;
        shifts.push(VolunteerShiftDetail { shift, assignments });
    }

    let volunteers = volunteers::of_event(conn, event_id)?;
    let mut status_counts = VolunteerStatusCounts::default();
    for volunteer in &volunteers {
        match volunteer.status.as_str() {
            "pending" => status_counts.pending += 1,
            "accepted" => status_counts.accepted += 1,
            "rejected" => status_counts.rejected += 1,
            _ => status_counts.withdrawn += 1,
        }
        totals.planned_minutes += volunteer.planned_minutes;
        totals.worked_minutes += volunteer.worked_minutes;
    }
    let managed_team_ids = teams
        .iter()
        .filter(|team| can_manage || team.lead_ids.contains(&user.id))
        .map(|team| team.id.clone())
        .collect();
    let unassigned_volunteer_ids = volunteers
        .iter()
        .filter(|v| v.status == "accepted" && v.confirmed_count == 0)
        .map(|v| v.id.clone())
        .collect();

    Ok(VolunteeringOverview {
        event,
        can_manage,
        managed_team_ids,
        teams,
        posts,
        shifts,
        volunteers,
        status_counts,
        unassigned_volunteer_ids,
        totals,
    })
}
