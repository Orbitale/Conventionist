//! Conventionist Tauri backend: the Rust implementation of the command contract of
//! `docs/COMMANDS.md`, over the shared SQLite schema of `database/migrations/`.
//!
//! - `commands/<command>.rs`: one Tauri command per file (validate, call the entity, return);
//! - `entities/<entity>.rs`: the entity's types and its raw SQL;
//! - `dispatch.rs`: runs a command by name, for the tests and the shared contract scenarios;
//! - `app_commands/`: the app's own commands (instances, `remote_call`), outside the contract,
//!   over `instances.rs` and `remote.rs`.
//!
//! Without the `app` feature this crate is the pure backend (tests, clippy, CI without WebKitGTK);
//! `tauri.conf.json` enables `app` for `tauri dev|build|android|ios`.

#[cfg(feature = "app")]
pub mod app_commands;
pub mod args;
pub mod commands;
pub mod context;
pub mod db;
#[cfg(not(feature = "app"))]
pub mod dispatch;
pub mod entities;
pub mod error;
pub mod fixtures;
pub mod instances;
pub mod list;
pub mod models;
pub mod permissions;
pub mod remote;
pub mod search;
pub mod slug;
pub mod sql;
pub mod validation;

#[cfg(all(test, not(feature = "app")))]
mod tests;

#[cfg(feature = "app")]
#[cfg_attr(mobile, tauri::mobile_entry_point)]
pub fn run() {
    use tauri::Manager;

    let result = tauri::Builder::default()
        .setup(|app| {
            let (db_state, instances) =
                db::init_db(app.handle()).map_err(Box::<dyn std::error::Error>::from)?;
            app.manage(db_state);
            app.manage(instances);
            app.manage(
                app_commands::remote_call::RemoteClient::new()
                    .map_err(Box::<dyn std::error::Error>::from)?,
            );

            #[cfg(all(debug_assertions, desktop))]
            if let Some(window) = app.get_webview_window("main") {
                window.open_devtools();
            }

            Ok(())
        })
        // Every command of `commands/`, in the order of the TS registry.
        .invoke_handler(tauri::generate_handler![
            commands::current_user::current_user,
            commands::reset_demo_data::reset_demo_data,
            commands::list_venues::list_venues,
            commands::get_venue::get_venue,
            commands::create_venue::create_venue,
            commands::update_venue::update_venue,
            commands::delete_venue::delete_venue,
            commands::copy_venue::copy_venue,
            commands::list_floors::list_floors,
            commands::get_floor::get_floor,
            commands::create_floor::create_floor,
            commands::update_floor::update_floor,
            commands::delete_floor::delete_floor,
            commands::list_rooms::list_rooms,
            commands::get_room::get_room,
            commands::create_room::create_room,
            commands::update_room::update_room,
            commands::delete_room::delete_room,
            commands::list_booths::list_booths,
            commands::get_booth::get_booth,
            commands::create_booth::create_booth,
            commands::update_booth::update_booth,
            commands::delete_booth::delete_booth,
            commands::list_events::list_events,
            commands::get_event::get_event,
            commands::create_event::create_event,
            commands::update_event::update_event,
            commands::delete_event::delete_event,
            commands::list_upcoming_events::list_upcoming_events,
            commands::list_time_slots::list_time_slots,
            commands::get_time_slot::get_time_slot,
            commands::create_time_slot::create_time_slot,
            commands::update_time_slot::update_time_slot,
            commands::delete_time_slot::delete_time_slot,
            commands::create_time_slot_from_calendar::create_time_slot_from_calendar,
            commands::list_activities::list_activities,
            commands::get_activity::get_activity,
            commands::create_activity::create_activity,
            commands::update_activity::update_activity,
            commands::delete_activity::delete_activity,
            commands::list_my_activities::list_my_activities,
            commands::list_activity_options::list_activity_options,
            commands::list_scheduled_activities::list_scheduled_activities,
            commands::get_scheduled_activity::get_scheduled_activity,
            commands::create_scheduled_activity::create_scheduled_activity,
            commands::accept_scheduled_activity::accept_scheduled_activity,
            commands::preview_accept_scheduled_activity::preview_accept_scheduled_activity,
            commands::reject_scheduled_activity::reject_scheduled_activity,
            commands::list_attendees::list_attendees,
            commands::delete_many::delete_many,
            commands::list_venue_options::list_venue_options,
            commands::list_floor_options::list_floor_options,
            commands::list_room_options::list_room_options,
            commands::list_booth_options::list_booth_options,
            commands::list_event_booth_options::list_event_booth_options,
            commands::list_event_options::list_event_options,
            commands::list_time_slot_options::list_time_slot_options,
            commands::list_user_options::list_user_options,
            commands::get_calendar_data::get_calendar_data,
            commands::get_dashboard::get_dashboard,
            commands::list_public_events::list_public_events,
            commands::get_public_event::get_public_event,
            commands::get_public_time_slot::get_public_time_slot,
            commands::get_public_scheduled_activity::get_public_scheduled_activity,
            commands::submit_activity_to_slot::submit_activity_to_slot,
            commands::register_attendee::register_attendee,
            commands::list_volunteer_teams::list_volunteer_teams,
            commands::get_volunteer_team::get_volunteer_team,
            commands::create_volunteer_team::create_volunteer_team,
            commands::update_volunteer_team::update_volunteer_team,
            commands::delete_volunteer_team::delete_volunteer_team,
            commands::list_volunteer_posts::list_volunteer_posts,
            commands::get_volunteer_post::get_volunteer_post,
            commands::create_volunteer_post::create_volunteer_post,
            commands::update_volunteer_post::update_volunteer_post,
            commands::delete_volunteer_post::delete_volunteer_post,
            commands::list_volunteer_shifts::list_volunteer_shifts,
            commands::get_volunteer_shift::get_volunteer_shift,
            commands::create_volunteer_shift::create_volunteer_shift,
            commands::update_volunteer_shift::update_volunteer_shift,
            commands::delete_volunteer_shift::delete_volunteer_shift,
            commands::list_volunteers::list_volunteers,
            commands::get_volunteer::get_volunteer,
            commands::create_volunteer::create_volunteer,
            commands::update_volunteer::update_volunteer,
            commands::delete_volunteer::delete_volunteer,
            commands::set_volunteer_status::set_volunteer_status,
            commands::assign_volunteer::assign_volunteer,
            commands::unassign_volunteer::unassign_volunteer,
            commands::check_in_volunteer::check_in_volunteer,
            commands::check_out_volunteer::check_out_volunteer,
            commands::mark_volunteer_no_show::mark_volunteer_no_show,
            commands::reset_volunteer_attendance::reset_volunteer_attendance,
            commands::list_volunteering_events::list_volunteering_events,
            commands::get_volunteering_overview::get_volunteering_overview,
            commands::get_volunteer_registration::get_volunteer_registration,
            commands::register_volunteer::register_volunteer,
            commands::get_my_volunteering::get_my_volunteering,
            commands::sign_up_volunteer_shift::sign_up_volunteer_shift,
            commands::withdraw_volunteer_shift::withdraw_volunteer_shift,
            commands::withdraw_volunteer_application::withdraw_volunteer_application,
            // The app's own commands (instances, `docs/INSTANCES.md`): not in the shared contract.
            app_commands::list_instances::list_instances,
            app_commands::add_instance::add_instance,
            app_commands::update_instance::update_instance,
            app_commands::remove_instance::remove_instance,
            app_commands::select_instance::select_instance,
            app_commands::remote_call::remote_call,
        ])
        .run(tauri::generate_context!());
    if let Err(error) = result {
        eprintln!("[conventionist] error while running the application: {error}");
        std::process::exit(1);
    }
}
