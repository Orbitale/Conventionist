//! The commands of `docs/COMMANDS.md`: one file per command, the Rust side of the TS
//! `src/lib/backend/commands/`. Each command is a `#[tauri::command]` in the app and a plain
//! function in tests (see [`crate::db::Db`]), with the same name, parameters (camelCase in JSON,
//! snake_case here) and result as the contract. It always does three things:
//!
//! 1. validate its input: the access check on its first line (`ctx.user()?` for `user`,
//!    `ctx.admin()?` for `admin`, nothing for `public`), its parameters, its `payload`
//!    (`*Input::from_payload`, field-level violations);
//! 2. call the entity function that runs the SQL (`crate::entities`);
//! 3. return its result, serialised to JSON by Tauri (errors: `AppError`).
//!
//! Registered in `lib.rs` (`generate_handler!`) and in `crate::dispatch` (tests, contract), in the
//! order of the TS registry (the modules below are sorted by rustfmt).

pub mod accept_scheduled_activity;
pub mod assign_volunteer;
pub mod check_in_volunteer;
pub mod check_out_volunteer;
pub mod copy_venue;
pub mod create_activity;
pub mod create_booth;
pub mod create_event;
pub mod create_floor;
pub mod create_room;
pub mod create_scheduled_activity;
pub mod create_time_slot;
pub mod create_time_slot_from_calendar;
pub mod create_venue;
pub mod create_volunteer;
pub mod create_volunteer_post;
pub mod create_volunteer_shift;
pub mod create_volunteer_team;
pub mod current_user;
pub mod delete_activity;
pub mod delete_booth;
pub mod delete_event;
pub mod delete_floor;
pub mod delete_many;
pub mod delete_room;
pub mod delete_time_slot;
pub mod delete_venue;
pub mod delete_volunteer;
pub mod delete_volunteer_post;
pub mod delete_volunteer_shift;
pub mod delete_volunteer_team;
pub mod get_activity;
pub mod get_booth;
pub mod get_calendar_data;
pub mod get_dashboard;
pub mod get_event;
pub mod get_floor;
pub mod get_my_volunteering;
pub mod get_public_event;
pub mod get_public_scheduled_activity;
pub mod get_public_time_slot;
pub mod get_room;
pub mod get_scheduled_activity;
pub mod get_time_slot;
pub mod get_venue;
pub mod get_volunteer;
pub mod get_volunteer_post;
pub mod get_volunteer_registration;
pub mod get_volunteer_shift;
pub mod get_volunteer_team;
pub mod get_volunteering_overview;
pub mod list_activities;
pub mod list_activity_options;
pub mod list_attendees;
pub mod list_booth_options;
pub mod list_booths;
pub mod list_event_booth_options;
pub mod list_event_options;
pub mod list_events;
pub mod list_floor_options;
pub mod list_floors;
pub mod list_my_activities;
pub mod list_public_events;
pub mod list_room_options;
pub mod list_rooms;
pub mod list_scheduled_activities;
pub mod list_time_slot_options;
pub mod list_time_slots;
pub mod list_upcoming_events;
pub mod list_user_options;
pub mod list_venue_options;
pub mod list_venues;
pub mod list_volunteer_posts;
pub mod list_volunteer_shifts;
pub mod list_volunteer_teams;
pub mod list_volunteering_events;
pub mod list_volunteers;
pub mod mark_volunteer_no_show;
pub mod preview_accept_scheduled_activity;
pub mod register_attendee;
pub mod register_volunteer;
pub mod reject_scheduled_activity;
pub mod reset_demo_data;
pub mod reset_volunteer_attendance;
pub mod set_volunteer_status;
pub mod sign_up_volunteer_shift;
pub mod submit_activity_to_slot;
pub mod unassign_volunteer;
pub mod update_activity;
pub mod update_booth;
pub mod update_event;
pub mod update_floor;
pub mod update_room;
pub mod update_time_slot;
pub mod update_venue;
pub mod update_volunteer;
pub mod update_volunteer_post;
pub mod update_volunteer_shift;
pub mod update_volunteer_team;
pub mod withdraw_volunteer_application;
pub mod withdraw_volunteer_shift;
