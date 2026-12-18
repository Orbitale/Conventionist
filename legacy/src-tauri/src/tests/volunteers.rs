//! Command tests of the volunteer module (docs/VOLUNTEERS.md, COMMANDS.md §12) on the demo
//! fixtures: TDC is created by `ash` (= `other()`), `visitor` (= `owner()`) leads the "Accueil"
//! team. The shared contract scenarios (`tests/contract/scenarios/volunteers.json`) cover every
//! command; these tests add what the scenarios cannot pin down deterministically.

use chrono::Duration;
use serde_json::{json, Value};

use crate::context::Ctx;
use crate::db::DbState;
use crate::entities::volunteer_assignments::VolunteerAssignment;
use crate::entities::volunteer_posts::VolunteerPost;
use crate::entities::volunteer_public::{MyVolunteerApplication, MyVolunteering};
use crate::entities::volunteer_teams::VolunteerTeam;
use crate::entities::volunteering::VolunteeringOverview;
use crate::entities::volunteers::Volunteer;
use crate::error::ErrorCode;
use crate::models::{DependentKind, Paginated, Ref};
use crate::tests::support::*;

const TDC: &str = "322c94a8-ab40-41c6-b272-d605d03e068f";
const CUSTOM_EVENT: &str = "36b1b285-ec34-49e4-b462-93a313995cc9";
const ACCUEIL: &str = "7ea30000-0000-4000-8000-000000000001";
const BUVETTE_TEAM: &str = "7ea30000-0000-4000-8000-000000000004";
const REGIE_POST: &str = "9057f000-0000-4000-8000-000000000004";
const REGIE_BOOTH: &str = "8270020d-8d7e-4021-943d-3cb49b6da7a9";
const REGIE_SLOT: &str = "29f08a4f-4c31-4735-9280-3eb103df1b9a";
const BILLETTERIE_MORNING: &str = "5f1f7000-0000-4000-8000-000000000001";
const REGIE_SHIFT: &str = "5f1f7000-0000-4000-8000-000000000005";
const BUVETTE_SHIFT: &str = "5f1f7000-0000-4000-8000-000000000006";
const VISITOR_VOLUNTEER: &str = "b0100000-0000-4000-8000-000000000001";
const CAMILLE: &str = "b0100000-0000-4000-8000-000000000003";
const NINA: &str = "b0100000-0000-4000-8000-000000000008";
/// Camille on "Initiation au jeu de rôle" (team Animation; confirmed, not checked in). Her other
/// assignment (`…03`, "Prêt de jeux") is checked in.
const CAMILLE_ASSIGNMENT: &str = "a5510000-0000-4000-8000-000000000004";

fn demo() -> DbState {
    let db = test_db();
    call(&db, &local(), "reset_demo_data", json!({})).unwrap();
    db
}

fn messages(error: &crate::error::AppError) -> Vec<(&str, &str)> {
    error.violation_pairs()
}

/// BR-V-11: the first waitlisted assignment whose volunteer has an overlapping confirmed
/// assignment is skipped. Nina's waitlisted assignment on the Buvette shift is older than the
/// visitor's (later clock), so only the overlap rule can promote the visitor.
#[test]
fn promotion_skips_waitlisted_volunteers_with_an_overlap() {
    let db = demo();
    let assignment: VolunteerAssignment = ok(
        &db,
        &ctx(&admin()),
        "assign_volunteer",
        json!({ "shiftId": REGIE_SHIFT, "volunteerId": NINA }),
    );
    assert_eq!(assignment.status, "confirmed");
    let later = Ctx::new(Some(owner()), fixed_now() + Duration::minutes(5))
        .with_mode(crate::context::Mode::Web);
    let waiting: VolunteerAssignment = ok(
        &db,
        &later,
        "sign_up_volunteer_shift",
        json!({ "shiftId": BUVETTE_SHIFT }),
    );
    assert_eq!(waiting.status, "waitlisted");
    call(
        &db,
        &ctx(&other()),
        "unassign_volunteer",
        json!({ "assignmentId": "a5510000-0000-4000-8000-000000000005" }),
    )
    .unwrap();
    let overview: VolunteeringOverview = ok(
        &db,
        &ctx(&admin()),
        "get_volunteering_overview",
        json!({ "eventId": TDC }),
    );
    let buvette = overview
        .shifts
        .iter()
        .find(|s| s.shift.id == BUVETTE_SHIFT)
        .unwrap();
    let statuses: Vec<(&str, &str)> = buvette
        .assignments
        .iter()
        .map(|a| (a.volunteer_name.as_str(), a.status.as_str()))
        .collect();
    assert_eq!(
        statuses,
        vec![
            ("Lucas Bernard", "confirmed"),
            ("Visitor", "confirmed"),
            ("Nina Durand", "waitlisted"),
        ]
    );
}

#[test]
fn team_leads_see_the_event_and_manage_their_team_only() {
    let db = demo();
    let visitor = ctx(&owner());
    // `volunteer.view` scope: TDC (lead of Accueil), and nothing of Custom event (no team).
    let teams: Paginated<VolunteerTeam> = ok(&db, &visitor, "list_volunteer_teams", json!({}));
    assert_eq!(teams.total, 5);
    let events: Vec<Ref> = ok(&db, &visitor, "list_volunteering_events", json!({}));
    let ids: Vec<&str> = events.iter().map(|e| e.id.as_str()).collect();
    assert_eq!(ids, vec![CUSTOM_EVENT, TDC]);
    let overview: VolunteeringOverview = ok(
        &db,
        &visitor,
        "get_volunteering_overview",
        json!({ "eventId": TDC }),
    );
    assert!(!overview.can_manage);
    assert_eq!(overview.managed_team_ids, vec![ACCUEIL.to_string()]);
    // `volunteer_team.manage`: posts of Accueil only; `volunteering.manage`: no team.
    let post: VolunteerPost = ok(
        &db,
        &visitor,
        "create_volunteer_post",
        json!({ "payload": { "team_id": ACCUEIL, "name": " Badges ", "required_skills": ["A", "a"] } }),
    );
    assert_eq!(
        (post.name.as_str(), post.required_skills.len()),
        ("Badges", 1)
    );
    let forbidden = err(
        &db,
        &visitor,
        "create_volunteer_post",
        json!({ "payload": { "team_id": BUVETTE_TEAM, "name": "" } }),
    );
    assert_code(&forbidden, ErrorCode::Forbidden);
    let forbidden = err(
        &db,
        &visitor,
        "create_volunteer_team",
        json!({ "payload": { "event_id": TDC, "name": "X" } }),
    );
    assert_code(&forbidden, ErrorCode::Forbidden);
    assert_code(
        &err(&db, &anonymous(), "list_volunteer_teams", json!({})),
        ErrorCode::Unauthenticated,
    );
    // The admin of the web target is not the event's creator but may do everything.
    let overview: VolunteeringOverview = ok(
        &db,
        &ctx(&admin()),
        "get_volunteering_overview",
        json!({ "eventId": TDC }),
    );
    assert!(overview.can_manage);
    assert_eq!(overview.managed_team_ids.len(), 5);
}

#[test]
fn team_payload_rules() {
    let db = demo();
    let ash = ctx(&other());
    let error = err(
        &db,
        &ash,
        "create_volunteer_team",
        json!({ "payload": { "event_id": "nope", "name": " ", "color": "red", "lead_ids": ["x"] } }),
    );
    assert_eq!(
        messages(&error),
        vec![
            ("name", "validators.name_blank"),
            ("event_id", "validators.not_found"),
            ("color", "validators.color_invalid"),
            ("lead_ids", "validators.user_not_found"),
        ]
    );
    let team: VolunteerTeam = ok(
        &db,
        &ash,
        "create_volunteer_team",
        json!({ "payload": { "event_id": TDC, "name": "Sécurité", "color": "#AABBCC",
                             "lead_ids": [owner().id, owner().id] } }),
    );
    assert_eq!(team.color.as_deref(), Some("#aabbcc"));
    assert_eq!(team.lead_ids, vec![owner().id]);
    assert_eq!(team.leads[0].name, "visitor (visitor@test.localhost)");
    // `lead_ids` omitted on update: unchanged; `null`: cleared; another event: cannot_change.
    let updated: VolunteerTeam = ok(
        &db,
        &ash,
        "update_volunteer_team",
        json!({ "teamId": team.id, "payload": { "event_id": TDC, "name": "Sécurité 2" } }),
    );
    assert_eq!(updated.lead_ids, vec![owner().id]);
    let updated: VolunteerTeam = ok(
        &db,
        &ash,
        "update_volunteer_team",
        json!({ "teamId": team.id, "payload": { "event_id": TDC, "name": "S", "lead_ids": null } }),
    );
    assert!(updated.lead_ids.is_empty());
    let error = err(
        &db,
        &ash,
        "update_volunteer_team",
        json!({ "teamId": team.id, "payload": { "event_id": CUSTOM_EVENT, "name": "S" } }),
    );
    assert_eq!(
        messages(&error),
        vec![("event_id", "validators.cannot_change")]
    );
    call(
        &db,
        &ash,
        "delete_volunteer_team",
        json!({ "teamId": team.id }),
    )
    .unwrap();
    let error = err(
        &db,
        &ash,
        "delete_volunteer_team",
        json!({ "teamId": ACCUEIL }),
    );
    assert_eq!(
        error.blocking.unwrap()[0].kind,
        DependentKind::VolunteerPost
    );
}

#[test]
fn shift_payload_rules() {
    let db = demo();
    let ash = ctx(&other());
    let error = err(
        &db,
        &ash,
        "create_volunteer_shift",
        json!({ "payload": { "post_id": REGIE_POST, "starts_at": "2026-05-01T12:00",
            "ends_at": "2026-05-01T10:00", "min_volunteers": 3, "max_volunteers": 2,
            "time_slot_id": "nope" } }),
    );
    assert_eq!(
        messages(&error),
        vec![
            ("starts_at", "validators.starts_before_ends"),
            ("ends_at", "validators.ends_after_starts"),
            ("max_volunteers", "validators.max_below_min"),
            ("time_slot_id", "validators.not_found"),
        ]
    );
    let error = err(
        &db,
        &ash,
        "create_volunteer_shift",
        json!({ "payload": { "post_id": REGIE_POST, "starts_at": "2026-05-01T10:00",
            "ends_at": "2026-05-01T12:00", "min_volunteers": "2" } }),
    );
    assert_code(&error, ErrorCode::InvalidParams);
    assert_eq!(
        error.message,
        "Invalid argument `min_volunteers`: expected an integer"
    );
    let shift: Value = ok(
        &db,
        &ash,
        "create_volunteer_shift",
        json!({ "payload": { "post_id": REGIE_POST, "starts_at": "2026-05-01T10:00",
            "ends_at": "2026-05-01T12:00", "min_volunteers": 0, "max_volunteers": 0,
            "time_slot_id": REGIE_SLOT } }),
    );
    assert_eq!(shift["fill_status"], "full");
    assert_eq!(shift["time_slot"]["id"], REGIE_SLOT);
    // The slot and the booth are now blocked by the volunteer module (COMMANDS.md §1.1).
    let error = err(
        &db,
        &ctx(&admin()),
        "delete_time_slot",
        json!({ "timeSlotId": REGIE_SLOT }),
    );
    let kinds: Vec<DependentKind> = error.blocking.unwrap().iter().map(|b| b.kind).collect();
    assert!(kinds.ends_with(&[DependentKind::VolunteerShift]));
    let error = err(
        &db,
        &ctx(&admin()),
        "delete_booth",
        json!({ "boothId": REGIE_BOOTH }),
    );
    let kinds: Vec<DependentKind> = error.blocking.unwrap().iter().map(|b| b.kind).collect();
    assert!(kinds.ends_with(&[DependentKind::VolunteerPost]));
}

#[test]
fn volunteers_payload_and_status_changes() {
    let db = demo();
    let ash = ctx(&other());
    // `status` is checked before the violations.
    let error = err(
        &db,
        &ash,
        "create_volunteer",
        json!({ "payload": { "event_id": TDC, "name": "", "status": "nope" } }),
    );
    assert_code(&error, ErrorCode::InvalidParams);
    let error = err(
        &db,
        &ash,
        "create_volunteer",
        json!({ "payload": { "event_id": TDC, "name": "", "email": "nope", "team_ids": ["x"],
            "availabilities": [{ "starts_at": "2026-01-01T10:00", "ends_at": "2026-01-01T09:00" }] } }),
    );
    assert_eq!(
        messages(&error),
        vec![
            ("name", "validators.name_blank"),
            ("email", "validators.email_invalid"),
            ("team_ids", "validators.not_found"),
            ("availabilities", "validators.availability_invalid"),
        ]
    );
    // BR-V-08: the e-mail of an account without application on the event attaches it.
    let volunteer: Volunteer = ok(
        &db,
        &ash,
        "create_volunteer",
        json!({ "payload": { "event_id": TDC, "name": "Ash", "email": "ASH@test.localhost",
            "team_ids": [ACCUEIL], "notes": " interne " } }),
    );
    assert_eq!(volunteer.user_id, Some(other().id));
    assert_eq!(volunteer.status, "accepted");
    assert_eq!(volunteer.notes, "interne");
    assert_eq!(volunteer.team_ids, vec![ACCUEIL.to_string()]);
    let list: Paginated<Volunteer> = ok(
        &db,
        &ash,
        "list_volunteers",
        json!({ "eventId": TDC, "status": "", "teamId": ACCUEIL, "search": "ash" }),
    );
    assert_eq!(list.total, 1);
    assert_code(
        &err(&db, &ash, "list_volunteers", json!({ "status": "nope" })),
        ErrorCode::InvalidParams,
    );
    // BR-V-13: rejecting releases the assignments that are not checked in.
    let rejected: Volunteer = ok(
        &db,
        &ash,
        "set_volunteer_status",
        json!({ "volunteerId": CAMILLE, "status": "rejected" }),
    );
    assert_eq!(rejected.confirmed_count, 1);
    assert_eq!(
        count(
            &db,
            &format!(
                "SELECT COUNT(*) FROM volunteer_assignments WHERE id = '{CAMILLE_ASSIGNMENT}'"
            )
        ),
        0
    );
    // A checked-in assignment blocks the deletion (BR-V-16).
    let error = err(
        &db,
        &ash,
        "delete_volunteer",
        json!({ "volunteerId": VISITOR_VOLUNTEER }),
    );
    assert_eq!(
        error.blocking.unwrap()[0].kind,
        DependentKind::VolunteerAssignment
    );
}

#[test]
fn attendance_rules() {
    let db = demo();
    let ash = ctx(&other());
    let id = json!({ "assignmentId": CAMILLE_ASSIGNMENT });
    let error = err(&db, &ash, "check_out_volunteer", id.clone());
    assert_eq!(error.message, "errors.volunteer_not_checked_in");
    let error = err(
        &db,
        &ash,
        "check_out_volunteer",
        json!({ "assignmentId": CAMILLE_ASSIGNMENT, "at": "garbage" }),
    );
    assert_eq!(
        messages(&error),
        vec![("at", "validators.datetime_invalid")]
    );
    let checked_in: VolunteerAssignment = ok(&db, &ash, "check_in_volunteer", id.clone());
    assert_eq!(
        checked_in.checked_in_at.as_deref(),
        Some("2026-01-15T10:30:00")
    );
    let error = err(
        &db,
        &ash,
        "check_out_volunteer",
        json!({ "assignmentId": CAMILLE_ASSIGNMENT, "at": "2026-01-15T10:00" }),
    );
    assert_eq!(
        messages(&error),
        vec![("at", "validators.check_out_before_check_in")]
    );
    let out: VolunteerAssignment = ok(
        &db,
        &ash,
        "check_out_volunteer",
        json!({ "assignmentId": CAMILLE_ASSIGNMENT, "at": "2026-01-15T12:45:59" }),
    );
    assert_eq!(out.worked_minutes, 135);
    let no_show: VolunteerAssignment = ok(&db, &ash, "mark_volunteer_no_show", id.clone());
    assert!(no_show.no_show && no_show.checked_in_at.is_none());
    let reset: VolunteerAssignment = ok(&db, &ash, "reset_volunteer_attendance", id.clone());
    assert!(!reset.no_show);
    // Visitor leads Accueil, not Animation.
    assert_code(
        &err(&db, &ctx(&owner()), "check_in_volunteer", id),
        ErrorCode::Forbidden,
    );
}

#[test]
fn the_local_administrator_applies_with_its_account_email() {
    let db = demo();
    let page: Value = ok(
        &db,
        &local(),
        "get_volunteer_registration",
        json!({ "slug": "tdc" }),
    );
    assert_eq!(page["application_status"], Value::Null);
    let application: MyVolunteerApplication = ok(
        &db,
        &local(),
        "register_volunteer",
        json!({ "eventId": TDC, "payload": { "name": "Moi", "email": "ignored@example.com",
            "team_ids": [ACCUEIL] } }),
    );
    assert_eq!(
        application.email.as_deref(),
        Some("local-admin@conventionist.localhost")
    );
    assert_eq!(application.status, "pending");
    let error = err(
        &db,
        &local(),
        "register_volunteer",
        json!({ "eventId": TDC, "payload": { "name": "Moi" } }),
    );
    assert_eq!(error.message, "errors.volunteer_already_registered");
    // Accepted by the organisers, it may sign up for open shifts.
    call(
        &db,
        &local(),
        "set_volunteer_status",
        json!({ "volunteerId": application.id, "status": "accepted" }),
    )
    .unwrap();
    let mine: MyVolunteering = ok(
        &db,
        &local(),
        "get_my_volunteering",
        json!({ "slug": "tdc" }),
    );
    assert!(mine.open_shifts.iter().any(|s| s.id == BILLETTERIE_MORNING));
    assert!(!mine.open_shifts.iter().any(|s| s.id == REGIE_SHIFT));
    let error = err(
        &db,
        &local(),
        "sign_up_volunteer_shift",
        json!({ "shiftId": REGIE_SHIFT }),
    );
    assert_eq!(error.message, "errors.volunteer_shift_closed");
    let signed: VolunteerAssignment = ok(
        &db,
        &local(),
        "sign_up_volunteer_shift",
        json!({ "shiftId": BILLETTERIE_MORNING }),
    );
    assert_eq!(signed.status, "confirmed");
}

#[test]
fn anonymous_registration_creates_an_account() {
    let db = demo();
    let error = err(
        &db,
        &anonymous(),
        "register_volunteer",
        json!({ "eventId": TDC, "payload": { "name": "", "email": "visitor@test.localhost" } }),
    );
    assert_eq!(
        messages(&error),
        vec![
            ("email", "validators.email_requires_login"),
            ("name", "validators.name_blank"),
        ]
    );
    let application: MyVolunteerApplication = ok(
        &db,
        &anonymous(),
        "register_volunteer",
        json!({ "eventId": TDC, "locale": "en",
                "payload": { "name": "New", "email": "new.one@example.com" } }),
    );
    assert_eq!(application.email.as_deref(), Some("new.one@example.com"));
    assert_eq!(
        count(
            &db,
            "SELECT COUNT(*) FROM users WHERE email = 'new.one@example.com' AND locale = 'en'"
        ),
        1
    );
    assert_code(
        &err(
            &db,
            &anonymous(),
            "register_volunteer",
            json!({ "eventId": CUSTOM_EVENT, "payload": { "name": "x" } }),
        ),
        ErrorCode::Conflict,
    );
}
