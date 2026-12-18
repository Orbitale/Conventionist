//! Test and contract dispatcher: runs a command **by name** with its parameters as one JSON object,
//! like the TS `executeCommand`, as the session user of the database (`DbState::set_session`).
//! The app does not use it (Tauri calls the commands itself); the unit tests (`src/tests/`) and
//! the shared contract scenarios (`tests/contract.rs`) do, since they send raw JSON, including
//! wrongly typed values. Hence it only exists without the `app` feature.
//!
//! For each command, in the order of the TS registry:
//! 1. the target filter: unknown names, and commands that do not exist in the session mode
//!    (web-only commands such as `login`; `reset_demo_data` in `Mode::Web`) are `unknown_command`;
//! 2. the registry access ([`public`], [`user`], [`admin`]): `unauthenticated`, then `forbidden`,
//!    BEFORE any parameter is read (the command checks it again);
//! 3. the top-level parameters, read with [`Args`] so that a wrong type gives the same
//!    `invalid_params` message as the TS backend (`payload` objects are passed as raw JSON: the
//!    commands validate them field by field);
//! 4. the command itself, whose result is serialised to JSON.

use serde::Serialize;
use serde_json::{Map, Value};

use crate::args::Args;
use crate::commands as c;
use crate::context::Ctx;
use crate::db::DbState;
use crate::entities::calendar::StatesFilter;
use crate::entities::volunteer_common::STATUSES;
use crate::error::{AppError, AppResult, ErrorCode};
use crate::models::DeletableEntity;

/// Runs the command `name` with `params` (a JSON object; `null` = no parameter).
pub fn execute(db: &DbState, name: &str, params: &Value) -> AppResult<Value> {
    let ctx = db.context();
    let empty = Value::Object(Map::new());
    let p = if params.is_null() { &empty } else { params };
    match name {
        // System
        "current_user" => {
            public(p)?;
            json(c::current_user::current_user(db))
        }
        // F-02: local targets only (TS `targets: LOCAL_TARGETS`).
        "reset_demo_data" if ctx.mode.is_local() => {
            admin(&ctx, p)?;
            json(c::reset_demo_data::reset_demo_data(db))
        }

        // Venues
        "list_venues" => {
            let a = user(&ctx, p)?;
            let (page, per_page, sort, direction, search) = list(&a)?;
            json(c::list_venues::list_venues(
                db, page, per_page, sort, direction, search,
            ))
        }
        "get_venue" => {
            let a = user(&ctx, p)?;
            json(c::get_venue::get_venue(db, a.string("venueId", None)?))
        }
        "create_venue" => {
            let a = user(&ctx, p)?;
            json(c::create_venue::create_venue(db, payload(&a)))
        }
        "update_venue" => {
            let a = user(&ctx, p)?;
            let venue_id = a.string("venueId", None)?;
            json(c::update_venue::update_venue(db, venue_id, payload(&a)))
        }
        "delete_venue" => {
            let a = admin(&ctx, p)?;
            json(c::delete_venue::delete_venue(
                db,
                a.string("venueId", None)?,
            ))
        }
        "copy_venue" => {
            let a = user(&ctx, p)?;
            let venue_id = a.string("venueId", None)?;
            let name = a.string_if_present("name")?;
            json(c::copy_venue::copy_venue(db, venue_id, name))
        }

        // Floors
        "list_floors" => {
            let a = user(&ctx, p)?;
            let (page, per_page, sort, direction, search) = list(&a)?;
            let venue_id = a.optional_string("venueId")?;
            json(c::list_floors::list_floors(
                db, page, per_page, sort, direction, search, venue_id,
            ))
        }
        "get_floor" => {
            let a = user(&ctx, p)?;
            json(c::get_floor::get_floor(db, a.string("floorId", None)?))
        }
        "create_floor" => {
            let a = user(&ctx, p)?;
            json(c::create_floor::create_floor(db, payload(&a)))
        }
        "update_floor" => {
            let a = user(&ctx, p)?;
            let floor_id = a.string("floorId", None)?;
            json(c::update_floor::update_floor(db, floor_id, payload(&a)))
        }
        "delete_floor" => {
            let a = admin(&ctx, p)?;
            json(c::delete_floor::delete_floor(
                db,
                a.string("floorId", None)?,
            ))
        }

        // Rooms
        "list_rooms" => {
            let a = user(&ctx, p)?;
            let (page, per_page, sort, direction, search) = list(&a)?;
            let floor_id = a.optional_string("floorId")?;
            let venue_id = a.optional_string("venueId")?;
            json(c::list_rooms::list_rooms(
                db, page, per_page, sort, direction, search, floor_id, venue_id,
            ))
        }
        "get_room" => {
            let a = user(&ctx, p)?;
            json(c::get_room::get_room(db, a.string("roomId", None)?))
        }
        "create_room" => {
            let a = user(&ctx, p)?;
            json(c::create_room::create_room(db, payload(&a)))
        }
        "update_room" => {
            let a = user(&ctx, p)?;
            let room_id = a.string("roomId", None)?;
            json(c::update_room::update_room(db, room_id, payload(&a)))
        }
        "delete_room" => {
            let a = admin(&ctx, p)?;
            json(c::delete_room::delete_room(db, a.string("roomId", None)?))
        }

        // Booths
        "list_booths" => {
            let a = user(&ctx, p)?;
            let (page, per_page, sort, direction, search) = list(&a)?;
            let room_id = a.optional_string("roomId")?;
            let floor_id = a.optional_string("floorId")?;
            let venue_id = a.optional_string("venueId")?;
            json(c::list_booths::list_booths(
                db, page, per_page, sort, direction, search, room_id, floor_id, venue_id,
            ))
        }
        "get_booth" => {
            let a = user(&ctx, p)?;
            json(c::get_booth::get_booth(db, a.string("boothId", None)?))
        }
        "create_booth" => {
            let a = user(&ctx, p)?;
            json(c::create_booth::create_booth(db, payload(&a)))
        }
        "update_booth" => {
            let a = user(&ctx, p)?;
            let booth_id = a.string("boothId", None)?;
            json(c::update_booth::update_booth(db, booth_id, payload(&a)))
        }
        "delete_booth" => {
            let a = admin(&ctx, p)?;
            json(c::delete_booth::delete_booth(
                db,
                a.string("boothId", None)?,
            ))
        }

        // Events
        "list_events" => {
            let a = user(&ctx, p)?;
            let (page, per_page, sort, direction, search) = list(&a)?;
            json(c::list_events::list_events(
                db, page, per_page, sort, direction, search,
            ))
        }
        "get_event" => {
            let a = user(&ctx, p)?;
            json(c::get_event::get_event(db, a.string("eventId", None)?))
        }
        "create_event" => {
            let a = user(&ctx, p)?;
            json(c::create_event::create_event(db, payload(&a)))
        }
        "update_event" => {
            let a = user(&ctx, p)?;
            let event_id = a.string("eventId", None)?;
            json(c::update_event::update_event(db, event_id, payload(&a)))
        }
        "delete_event" => {
            let a = admin(&ctx, p)?;
            json(c::delete_event::delete_event(
                db,
                a.string("eventId", None)?,
            ))
        }
        "list_upcoming_events" => {
            user(&ctx, p)?;
            json(c::list_upcoming_events::list_upcoming_events(db))
        }

        // Time slots
        "list_time_slots" => {
            let a = user(&ctx, p)?;
            let (page, per_page, sort, direction, search) = list(&a)?;
            let event_id = a.optional_string("eventId")?;
            let booth_id = a.optional_string("boothId")?;
            json(c::list_time_slots::list_time_slots(
                db, page, per_page, sort, direction, search, event_id, booth_id,
            ))
        }
        "get_time_slot" => {
            let a = user(&ctx, p)?;
            let time_slot_id = a.string("timeSlotId", None)?;
            json(c::get_time_slot::get_time_slot(db, time_slot_id))
        }
        "create_time_slot" => {
            let a = user(&ctx, p)?;
            json(c::create_time_slot::create_time_slot(db, payload(&a)))
        }
        "update_time_slot" => {
            let a = user(&ctx, p)?;
            let time_slot_id = a.string("timeSlotId", None)?;
            json(c::update_time_slot::update_time_slot(
                db,
                time_slot_id,
                payload(&a),
            ))
        }
        "delete_time_slot" => {
            let a = admin(&ctx, p)?;
            let time_slot_id = a.string("timeSlotId", None)?;
            json(c::delete_time_slot::delete_time_slot(db, time_slot_id))
        }
        "create_time_slot_from_calendar" => {
            let a = user(&ctx, p)?;
            let event_id = a.string("eventId", None)?;
            let booth_id = a.string("boothId", None)?;
            let starts_at = a.string_or_null("startsAt")?;
            let ends_at = a.string_or_null("endsAt")?;
            json(
                c::create_time_slot_from_calendar::create_time_slot_from_calendar(
                    db, event_id, booth_id, starts_at, ends_at,
                ),
            )
        }

        // Activities
        "list_activities" => {
            let a = user(&ctx, p)?;
            let (page, per_page, sort, direction, search) = list(&a)?;
            json(c::list_activities::list_activities(
                db, page, per_page, sort, direction, search,
            ))
        }
        "get_activity" => {
            let a = user(&ctx, p)?;
            let activity_id = a.string("activityId", None)?;
            json(c::get_activity::get_activity(db, activity_id))
        }
        "create_activity" => {
            let a = user(&ctx, p)?;
            json(c::create_activity::create_activity(db, payload(&a)))
        }
        "update_activity" => {
            let a = user(&ctx, p)?;
            let activity_id = a.string("activityId", None)?;
            json(c::update_activity::update_activity(
                db,
                activity_id,
                payload(&a),
            ))
        }
        "delete_activity" => {
            let a = admin(&ctx, p)?;
            let activity_id = a.string("activityId", None)?;
            json(c::delete_activity::delete_activity(db, activity_id))
        }
        "list_my_activities" => {
            user(&ctx, p)?;
            json(c::list_my_activities::list_my_activities(db))
        }
        "list_activity_options" => {
            user(&ctx, p)?;
            json(c::list_activity_options::list_activity_options(db))
        }

        // Scheduled activities, attendees
        "list_scheduled_activities" => {
            let a = user(&ctx, p)?;
            let (page, per_page, sort, direction, search) = list(&a)?;
            let event_id = a.optional_string("eventId")?;
            let time_slot_id = a.optional_string("timeSlotId")?;
            let activity_id = a.optional_string("activityId")?;
            let state = a.optional_choice("state");
            json(c::list_scheduled_activities::list_scheduled_activities(
                db,
                page,
                per_page,
                sort,
                direction,
                search,
                event_id,
                time_slot_id,
                activity_id,
                state,
            ))
        }
        "get_scheduled_activity" => {
            let a = user(&ctx, p)?;
            let id = a.string("scheduledActivityId", None)?;
            json(c::get_scheduled_activity::get_scheduled_activity(db, id))
        }
        "create_scheduled_activity" => {
            let a = user(&ctx, p)?;
            json(c::create_scheduled_activity::create_scheduled_activity(
                db,
                payload(&a),
            ))
        }
        "accept_scheduled_activity" => {
            let a = user(&ctx, p)?;
            let id = a.string("scheduledActivityId", None)?;
            json(c::accept_scheduled_activity::accept_scheduled_activity(
                db, id,
            ))
        }
        "preview_accept_scheduled_activity" => {
            let a = user(&ctx, p)?;
            let id = a.string("scheduledActivityId", None)?;
            json(c::preview_accept_scheduled_activity::preview_accept_scheduled_activity(db, id))
        }
        "reject_scheduled_activity" => {
            let a = user(&ctx, p)?;
            let id = a.string("scheduledActivityId", None)?;
            json(c::reject_scheduled_activity::reject_scheduled_activity(
                db, id,
            ))
        }
        "list_attendees" => {
            let a = user(&ctx, p)?;
            let (page, per_page, sort, direction, search) = list(&a)?;
            let id = a.optional_string("scheduledActivityId")?;
            json(c::list_attendees::list_attendees(
                db, page, per_page, sort, direction, search, id,
            ))
        }

        // Batch delete (ADM-023)
        "delete_many" => {
            let a = admin(&ctx, p)?;
            let names = DeletableEntity::ALL.map(DeletableEntity::as_str);
            let entity = DeletableEntity::parse(&a.one_of("entity", &names, None)?)
                .ok_or_else(AppError::internal)?;
            let ids = a.string_list("ids", None)?;
            json(c::delete_many::delete_many(db, entity, ids))
        }

        // Select options
        "list_venue_options" => {
            user(&ctx, p)?;
            json(c::list_venue_options::list_venue_options(db))
        }
        "list_floor_options" => {
            let a = user(&ctx, p)?;
            let venue_id = a.optional_string("venueId")?;
            json(c::list_floor_options::list_floor_options(db, venue_id))
        }
        "list_room_options" => {
            let a = user(&ctx, p)?;
            let floor_id = a.optional_string("floorId")?;
            let venue_id = a.optional_string("venueId")?;
            json(c::list_room_options::list_room_options(
                db, floor_id, venue_id,
            ))
        }
        "list_booth_options" => {
            let a = user(&ctx, p)?;
            let venue_id = a.optional_string("venueId")?;
            json(c::list_booth_options::list_booth_options(db, venue_id))
        }
        "list_event_booth_options" => {
            let a = user(&ctx, p)?;
            let event_id = a.string("eventId", None)?;
            json(c::list_event_booth_options::list_event_booth_options(
                db, event_id,
            ))
        }
        "list_event_options" => {
            user(&ctx, p)?;
            json(c::list_event_options::list_event_options(db))
        }
        "list_time_slot_options" => {
            let a = user(&ctx, p)?;
            let event_id = a.optional_string("eventId")?;
            json(c::list_time_slot_options::list_time_slot_options(
                db, event_id,
            ))
        }
        "list_user_options" => {
            let a = user(&ctx, p)?;
            let search = a.string_if_present("search")?;
            json(c::list_user_options::list_user_options(db, search))
        }

        // Calendar, dashboard
        "get_calendar_data" => {
            let a = user(&ctx, p)?;
            let event_id = a.string("eventId", None)?;
            let states = match a.value("states") {
                None | Some(Value::Null) => None,
                Some(Value::String(s)) => Some(StatesFilter::Csv(s.clone())),
                Some(_) => Some(StatesFilter::List(a.string_list("states", None)?)),
            };
            json(c::get_calendar_data::get_calendar_data(
                db, event_id, states,
            ))
        }
        "get_dashboard" => {
            user(&ctx, p)?;
            json(c::get_dashboard::get_dashboard(db))
        }

        // Public site
        "list_public_events" => {
            public(p)?;
            json(c::list_public_events::list_public_events(db))
        }
        "get_public_event" => {
            let a = public(p)?;
            json(c::get_public_event::get_public_event(
                db,
                a.string("slug", None)?,
            ))
        }
        "get_public_time_slot" => {
            let a = public(p)?;
            let time_slot_id = a.string("timeSlotId", None)?;
            json(c::get_public_time_slot::get_public_time_slot(
                db,
                time_slot_id,
            ))
        }
        "get_public_scheduled_activity" => {
            let a = public(p)?;
            let id = a.string("scheduledActivityId", None)?;
            json(c::get_public_scheduled_activity::get_public_scheduled_activity(db, id))
        }
        "submit_activity_to_slot" => {
            let a = public(p)?;
            let time_slot_id = a.string("timeSlotId", None)?;
            let locale = a.string_if_present("locale")?;
            json(c::submit_activity_to_slot::submit_activity_to_slot(
                db,
                time_slot_id,
                payload(&a),
                locale,
            ))
        }
        "register_attendee" => {
            let a = public(p)?;
            let id = a.string("scheduledActivityId", None)?;
            let locale = a.string_if_present("locale")?;
            json(c::register_attendee::register_attendee(
                db,
                id,
                payload(&a),
                locale,
            ))
        }

        // Volunteer teams (§12.2)
        "list_volunteer_teams" => {
            let a = user(&ctx, p)?;
            let (page, per_page, sort, direction, search) = list(&a)?;
            let event_id = a.optional_string("eventId")?;
            json(c::list_volunteer_teams::list_volunteer_teams(
                db, page, per_page, sort, direction, search, event_id,
            ))
        }
        "get_volunteer_team" => {
            let a = user(&ctx, p)?;
            let team_id = a.string("teamId", None)?;
            json(c::get_volunteer_team::get_volunteer_team(db, team_id))
        }
        "create_volunteer_team" => {
            let a = user(&ctx, p)?;
            json(c::create_volunteer_team::create_volunteer_team(
                db,
                payload(&a),
            ))
        }
        "update_volunteer_team" => {
            let a = user(&ctx, p)?;
            let team_id = a.string("teamId", None)?;
            json(c::update_volunteer_team::update_volunteer_team(
                db,
                team_id,
                payload(&a),
            ))
        }
        "delete_volunteer_team" => {
            let a = user(&ctx, p)?;
            let team_id = a.string("teamId", None)?;
            json(c::delete_volunteer_team::delete_volunteer_team(db, team_id))
        }

        // Volunteer posts (§12.3)
        "list_volunteer_posts" => {
            let a = user(&ctx, p)?;
            let (page, per_page, sort, direction, search) = list(&a)?;
            let event_id = a.optional_string("eventId")?;
            let team_id = a.optional_string("teamId")?;
            json(c::list_volunteer_posts::list_volunteer_posts(
                db, page, per_page, sort, direction, search, event_id, team_id,
            ))
        }
        "get_volunteer_post" => {
            let a = user(&ctx, p)?;
            let post_id = a.string("postId", None)?;
            json(c::get_volunteer_post::get_volunteer_post(db, post_id))
        }
        "create_volunteer_post" => {
            let a = user(&ctx, p)?;
            json(c::create_volunteer_post::create_volunteer_post(
                db,
                payload(&a),
            ))
        }
        "update_volunteer_post" => {
            let a = user(&ctx, p)?;
            let post_id = a.string("postId", None)?;
            json(c::update_volunteer_post::update_volunteer_post(
                db,
                post_id,
                payload(&a),
            ))
        }
        "delete_volunteer_post" => {
            let a = user(&ctx, p)?;
            let post_id = a.string("postId", None)?;
            json(c::delete_volunteer_post::delete_volunteer_post(db, post_id))
        }

        // Volunteer shifts (§12.4)
        "list_volunteer_shifts" => {
            let a = user(&ctx, p)?;
            let (page, per_page, sort, direction, search) = list(&a)?;
            let event_id = a.optional_string("eventId")?;
            let team_id = a.optional_string("teamId")?;
            let post_id = a.optional_string("postId")?;
            json(c::list_volunteer_shifts::list_volunteer_shifts(
                db, page, per_page, sort, direction, search, event_id, team_id, post_id,
            ))
        }
        "get_volunteer_shift" => {
            let a = user(&ctx, p)?;
            let shift_id = a.string("shiftId", None)?;
            json(c::get_volunteer_shift::get_volunteer_shift(db, shift_id))
        }
        "create_volunteer_shift" => {
            let a = user(&ctx, p)?;
            json(c::create_volunteer_shift::create_volunteer_shift(
                db,
                payload(&a),
            ))
        }
        "update_volunteer_shift" => {
            let a = user(&ctx, p)?;
            let shift_id = a.string("shiftId", None)?;
            json(c::update_volunteer_shift::update_volunteer_shift(
                db,
                shift_id,
                payload(&a),
            ))
        }
        "delete_volunteer_shift" => {
            let a = user(&ctx, p)?;
            let shift_id = a.string("shiftId", None)?;
            json(c::delete_volunteer_shift::delete_volunteer_shift(
                db, shift_id,
            ))
        }

        // Volunteers / applications (§12.5)
        "list_volunteers" => {
            let a = user(&ctx, p)?;
            let (page, per_page, sort, direction, search) = list(&a)?;
            let event_id = a.optional_string("eventId")?;
            let status = a.optional_choice("status");
            let team_id = a.optional_string("teamId")?;
            json(c::list_volunteers::list_volunteers(
                db, page, per_page, sort, direction, search, event_id, status, team_id,
            ))
        }
        "get_volunteer" => {
            let a = user(&ctx, p)?;
            let volunteer_id = a.string("volunteerId", None)?;
            json(c::get_volunteer::get_volunteer(db, volunteer_id))
        }
        "create_volunteer" => {
            let a = user(&ctx, p)?;
            json(c::create_volunteer::create_volunteer(db, payload(&a)))
        }
        "update_volunteer" => {
            let a = user(&ctx, p)?;
            let volunteer_id = a.string("volunteerId", None)?;
            json(c::update_volunteer::update_volunteer(
                db,
                volunteer_id,
                payload(&a),
            ))
        }
        "delete_volunteer" => {
            let a = user(&ctx, p)?;
            let volunteer_id = a.string("volunteerId", None)?;
            json(c::delete_volunteer::delete_volunteer(db, volunteer_id))
        }
        "set_volunteer_status" => {
            let a = user(&ctx, p)?;
            let volunteer_id = a.string("volunteerId", None)?;
            let status = a.one_of("status", &STATUSES, None)?;
            json(c::set_volunteer_status::set_volunteer_status(
                db,
                volunteer_id,
                status,
            ))
        }

        // Assignments and attendance (§12.6)
        "assign_volunteer" => {
            let a = user(&ctx, p)?;
            let shift_id = a.string("shiftId", None)?;
            let volunteer_id = a.string("volunteerId", None)?;
            let force = a.boolean("force", Some(false))?;
            json(c::assign_volunteer::assign_volunteer(
                db,
                shift_id,
                volunteer_id,
                Some(force),
            ))
        }
        "unassign_volunteer" => {
            let a = user(&ctx, p)?;
            let id = a.string("assignmentId", None)?;
            json(c::unassign_volunteer::unassign_volunteer(db, id))
        }
        "check_in_volunteer" => {
            let a = user(&ctx, p)?;
            let id = a.string("assignmentId", None)?;
            json(c::check_in_volunteer::check_in_volunteer(db, id))
        }
        "check_out_volunteer" => {
            let a = user(&ctx, p)?;
            let id = a.string("assignmentId", None)?;
            let at = a.optional_string("at")?;
            json(c::check_out_volunteer::check_out_volunteer(db, id, at))
        }
        "mark_volunteer_no_show" => {
            let a = user(&ctx, p)?;
            let id = a.string("assignmentId", None)?;
            json(c::mark_volunteer_no_show::mark_volunteer_no_show(db, id))
        }
        "reset_volunteer_attendance" => {
            let a = user(&ctx, p)?;
            let id = a.string("assignmentId", None)?;
            json(c::reset_volunteer_attendance::reset_volunteer_attendance(
                db, id,
            ))
        }

        // "Bénévolat" page (§12.7)
        "list_volunteering_events" => {
            user(&ctx, p)?;
            json(c::list_volunteering_events::list_volunteering_events(db))
        }
        "get_volunteering_overview" => {
            let a = user(&ctx, p)?;
            let event_id = a.string("eventId", None)?;
            json(c::get_volunteering_overview::get_volunteering_overview(
                db, event_id,
            ))
        }

        // Volunteer-facing commands (§12.8)
        "get_volunteer_registration" => {
            let a = public(p)?;
            let slug = a.string("slug", None)?;
            json(c::get_volunteer_registration::get_volunteer_registration(
                db, slug,
            ))
        }
        "register_volunteer" => {
            let a = public(p)?;
            let event_id = a.string("eventId", None)?;
            let locale = a.string_if_present("locale")?;
            json(c::register_volunteer::register_volunteer(
                db,
                event_id,
                payload(&a),
                locale,
            ))
        }
        "get_my_volunteering" => {
            let a = user(&ctx, p)?;
            let slug = a.string("slug", None)?;
            json(c::get_my_volunteering::get_my_volunteering(db, slug))
        }
        "sign_up_volunteer_shift" => {
            let a = user(&ctx, p)?;
            let shift_id = a.string("shiftId", None)?;
            json(c::sign_up_volunteer_shift::sign_up_volunteer_shift(
                db, shift_id,
            ))
        }
        "withdraw_volunteer_shift" => {
            let a = user(&ctx, p)?;
            let id = a.string("assignmentId", None)?;
            json(c::withdraw_volunteer_shift::withdraw_volunteer_shift(
                db, id,
            ))
        }
        "withdraw_volunteer_application" => {
            let a = user(&ctx, p)?;
            let volunteer_id = a.string("volunteerId", None)?;
            json(
                c::withdraw_volunteer_application::withdraw_volunteer_application(db, volunteer_id),
            )
        }

        _ => Err(AppError::new(
            ErrorCode::UnknownCommand,
            format!("Command {name} not found"),
        )),
    }
}

// Access gates: each one returns the parameter reader, so that no parameter is read before it.

/// Registry access `public`: anyone.
fn public(params: &Value) -> AppResult<Args<'_>> {
    Args::new(params)
}

/// Registry access `user`: `unauthenticated` without user.
fn user<'a>(ctx: &Ctx, params: &'a Value) -> AppResult<Args<'a>> {
    ctx.user()?;
    Args::new(params)
}

/// Registry access `admin`: `unauthenticated` without user, `forbidden` for non-admins.
fn admin<'a>(ctx: &Ctx, params: &'a Value) -> AppResult<Args<'a>> {
    ctx.admin()?;
    Args::new(params)
}

/// `page`, `perPage`, `sort`, `direction`, `search` of the `list_*` commands. `page`, `perPage`
/// and `search` are type checked here; `sort` and `direction` are kept as text (a non-string as
/// its JSON) and checked by the command against its sort keys.
type ListArgs = (
    Option<i64>,
    Option<i64>,
    Option<String>,
    Option<String>,
    Option<String>,
);

fn list(a: &Args) -> AppResult<ListArgs> {
    Ok((
        a.integer_if_present("page")?,
        a.integer_if_present("perPage")?,
        a.choice("sort"),
        a.choice("direction"),
        a.string_if_present("search")?,
    ))
}

/// The raw `payload` object (`null` when missing: the command answers "Invalid argument
/// `payload`: expected an object").
fn payload(a: &Args) -> Value {
    a.value("payload").cloned().unwrap_or(Value::Null)
}

fn json<T: Serialize>(result: AppResult<T>) -> AppResult<Value> {
    result.and_then(|value| {
        serde_json::to_value(value).map_err(|e| {
            eprintln!("[conventionist] cannot serialise a command result: {e}");
            AppError::internal()
        })
    })
}
