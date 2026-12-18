//! Command tests of the domains ported after venues, on the demo fixtures (same ids as the legacy
//! PHPUnit tests): happy paths, validation, not found, conflicts and permissions.

use serde_json::{json, Value};

use crate::db::DbState;
use crate::entities::activities::Activity;
use crate::entities::attendees::Attendee;
use crate::entities::booths::{Booth, BoothOption};
use crate::entities::calendar::CalendarData;
use crate::entities::dashboard::DashboardData;
use crate::entities::events::Event;
use crate::entities::floors::Floor;
use crate::entities::public::*;
use crate::entities::rooms::Room;
use crate::entities::scheduled_activities::ScheduledActivity;
use crate::entities::time_slots::{TimeSlot, TimeSlotOption};
use crate::entities::venues::Venue;
use crate::error::ErrorCode;
use crate::models::*;
use crate::tests::support::*;

const CPC: &str = "ae58fc80-cf97-49b4-a7ec-6fba881dd1db";
const CUSTOM_VENUE: &str = "5bf81d94-dcec-49cb-a1d4-485b05d0c2d7";
const RDC: &str = "2012505d-807b-48ca-b547-5c396c00399c";
const CUSTOM_GROUND: &str = "8b4822a8-6f45-4365-9de6-19a7a06cd147";
const HALL_PRINCIPAL: &str = "66d67ca4-3ca9-4e34-aec6-4ee0e7fc6469";
const HALL_JEUX: &str = "3bb3cb09-3849-41d2-a326-aafc266a6911";
const CUSTOM_ENTRY_HALL: &str = "4c1b1ef2-43f8-4aaa-8215-400a5e7d5c8a";
const TABLE_JDR_1: &str = "89bda66f-5a81-46c5-af15-554107fc8766";
const TABLE_JDR_2: &str = "c38cf5f3-a003-42f0-ba95-90160aee52c7";
const CUSTOM_BOOTH: &str = "c04a5f37-84e8-4dd6-9a87-f504ff79b0a8";
const TDC: &str = "322c94a8-ab40-41c6-b272-d605d03e068f";
const CUSTOM_EVENT: &str = "36b1b285-ec34-49e4-b462-93a313995cc9";
const SLOT_28B: &str = "28b98eb2-4fef-4587-9749-25af666c25e0";
const SLOT_ED5: &str = "ed52861f-3cfd-47df-ac1d-ffaedf6910e8";
const SLOT_1D5: &str = "1d508edc-2963-4014-b822-32bb771d2245";
const SLOT_CLOSED: &str = "1646ae7d-5414-44e8-89a2-c56a12808172";
const ACTIVITE_DE_JEU: &str = "5b555f8d-3fbd-4ba4-97c1-dd673b5109d6";
const VISITOR_ACTIVITY: &str = "6d443a40-6c42-4ced-bb1c-a285e415a768";
const CONCERT: &str = "d5ca41b2-72ac-4b48-b999-4689bee45d5f";
const SA_CREATED: &str = "5d079782-f013-4a81-9223-45670d4e102b";
const SA_PENDING: &str = "449c8f33-1dc8-44d6-a9f3-d90aa2e06740";
const SA_VISITOR_PENDING: &str = "6a6ab381-d2ab-4d54-9c70-c4beb58b5dce";
const SA_REJECTED: &str = "27b0dc33-d685-45db-aad6-4162f8bccc94";
const SA_ACCEPTED: &str = "f166e2cf-0f87-4aff-90d8-1a7466480238";

/// Test database loaded with the demo fixtures (TDC = 2026-04-25 08:00 → 04-26 20:00).
fn demo() -> DbState {
    let db = test_db();
    call(&db, &local(), "reset_demo_data", json!({})).unwrap();
    db
}

fn names<T>(items: &[T], name: impl Fn(&T) -> &str) -> Vec<String> {
    items.iter().map(|i| name(i).to_string()).collect()
}

fn violations(error: &crate::error::AppError) -> Vec<(String, String)> {
    error
        .violation_pairs()
        .into_iter()
        .map(|(f, m)| (f.to_string(), m.to_string()))
        .collect()
}

fn v(pairs: &[(&str, &str)]) -> Vec<(String, String)> {
    pairs
        .iter()
        .map(|(f, m)| (f.to_string(), m.to_string()))
        .collect()
}

// ---------------------------------------------------------------------------------------------
// Floors, rooms, booths, nested layout

#[test]
fn floors_list_get_and_scope() {
    let db = demo();
    let all: Paginated<Floor> = ok(
        &db,
        &ctx(&admin()),
        "list_floors",
        json!({ "perPage": 100 }),
    );
    assert_eq!(all.total, 8);
    let mine: Paginated<Floor> = ok(&db, &ctx(&owner()), "list_floors", json!({}));
    assert_eq!(mine.total, 4);
    assert!(mine.items.iter().all(|f| f.venue_name == "Custom"));
    let filtered: Paginated<Floor> = ok(
        &db,
        &ctx(&admin()),
        "list_floors",
        json!({ "venueId": CPC, "sort": "name" }),
    );
    assert_eq!(
        names(&filtered.items, |f| &f.name),
        vec!["1e étage", "2e étage", "Entresol", "RDC"]
    );
    let rdc: Floor = ok(&db, &ctx(&admin()), "get_floor", json!({ "floorId": RDC }));
    assert_eq!(
        names(&rdc.rooms, |r| &r.name),
        vec!["Hall jeux", "Hall principal", "Salle musique"]
    );
    assert_code(
        &err(&db, &ctx(&owner()), "get_floor", json!({ "floorId": RDC })),
        ErrorCode::Forbidden,
    );
    assert_code(
        &err(
            &db,
            &ctx(&admin()),
            "get_floor",
            json!({ "floorId": "nope" }),
        ),
        ErrorCode::NotFound,
    );
    assert_code(
        &err(
            &db,
            &ctx(&admin()),
            "list_floors",
            json!({ "sort": "nope" }),
        ),
        ErrorCode::InvalidParams,
    );
}

#[test]
fn floors_create_update_delete() {
    let db = demo();
    let payload = json!({ "name": "Roof", "venue_id": CUSTOM_VENUE, "rooms": [{ "name": "Terrace", "booths": [{ "name": "Bar", "max_number_of_participants": 3, "available_equipment": { "Chairs": 3 } }] }] });
    let floor: Floor = ok(
        &db,
        &ctx(&owner()),
        "create_floor",
        json!({ "payload": payload }),
    );
    assert_eq!(floor.venue_name, "Custom");
    assert_eq!(names(&floor.rooms, |r| &r.name), vec!["Terrace"]);
    assert_eq!(
        count(
            &db,
            "SELECT COUNT(*) FROM booths WHERE name = 'Bar' AND allow_attendee_registration = 1"
        ),
        1
    );

    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "create_floor",
            json!({ "payload": { "name": "X", "venue_id": CPC } }),
        ),
        ErrorCode::Forbidden,
    );
    let e = err(
        &db,
        &ctx(&admin()),
        "create_floor",
        json!({ "payload": { "name": " ", "venue_id": "", "rooms": [{ "name": "" }] } }),
    );
    assert_eq!(
        violations(&e),
        v(&[
            ("name", "validators.name_blank"),
            ("venue_id", "validators.required"),
            ("rooms.0.name", "validators.name_blank")
        ])
    );
    let e = err(
        &db,
        &ctx(&admin()),
        "create_floor",
        json!({ "payload": { "name": "X", "venue_id": "nope" } }),
    );
    assert_eq!(violations(&e), v(&[("venue_id", "validators.not_found")]));

    let e = err(
        &db,
        &ctx(&owner()),
        "update_floor",
        json!({ "floorId": floor.id, "payload": { "name": "Roof", "venue_id": CPC } }),
    );
    assert_eq!(
        violations(&e),
        v(&[("venue_id", "validators.cannot_change")])
    );
    let e = err(
        &db,
        &ctx(&owner()),
        "update_floor",
        json!({ "floorId": floor.id, "payload": { "name": "Roof", "venue_id": CUSTOM_VENUE, "rooms": [{ "id": HALL_JEUX, "name": "Stolen" }] } }),
    );
    assert_eq!(violations(&e), v(&[("rooms.0.id", "validators.not_found")]));
    assert_code(
        &err(
            &db,
            &ctx(&other()),
            "update_floor",
            json!({ "floorId": floor.id, "payload": { "name": "X", "venue_id": CUSTOM_VENUE } }),
        ),
        ErrorCode::Forbidden,
    );
    // Removing every room deletes them with their booths (not referenced by time slots).
    let updated: Floor = ok(
        &db,
        &ctx(&owner()),
        "update_floor",
        json!({ "floorId": floor.id, "payload": { "name": "Rooftop", "venue_id": CUSTOM_VENUE, "rooms": [] } }),
    );
    assert_eq!(updated.name, "Rooftop");
    assert!(updated.rooms.is_empty());
    assert_eq!(
        count(&db, "SELECT COUNT(*) FROM booths WHERE name = 'Bar'"),
        0
    );

    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "delete_floor",
            json!({ "floorId": floor.id }),
        ),
        ErrorCode::Forbidden,
    );
    assert_eq!(
        err(
            &db,
            &ctx(&admin()),
            "delete_floor",
            json!({ "floorId": RDC })
        )
        .message,
        "errors.delete_has_dependents"
    );
    assert_eq!(
        call(
            &db,
            &ctx(&admin()),
            "delete_floor",
            json!({ "floorId": floor.id })
        )
        .unwrap(),
        Value::Null
    );
    assert_code(
        &err(
            &db,
            &ctx(&admin()),
            "delete_floor",
            json!({ "floorId": floor.id }),
        ),
        ErrorCode::NotFound,
    );
}

#[test]
fn nested_layout_keeps_items_used_by_time_slots() {
    let db = demo();
    let used_floors = count(
        &db,
        &format!(
            "SELECT COUNT(DISTINCT r.floor_id) FROM time_slots ts JOIN booths b ON b.id = ts.booth_id
             JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id WHERE f.venue_id = '{CPC}'"
        ),
    );
    let slots = count(
        &db,
        &format!(
            "SELECT COUNT(*) FROM time_slots ts JOIN booths b ON b.id = ts.booth_id
             JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id WHERE f.venue_id = '{CPC}'"
        ),
    );
    assert!(used_floors > 0);
    // QUIRKS-1 Q-13: removed floors used by time slots are kept whole and reported.
    let saved: LayoutSaveResult<Venue> = ok(
        &db,
        &ctx(&admin()),
        "update_venue",
        json!({ "venueId": CPC, "payload": { "name": "CPC", "floors": [] } }),
    );
    assert_eq!(saved.kept.len() as i64, used_floors);
    assert!(saved
        .kept
        .iter()
        .all(|k| k.kind == LayoutKind::Floor && k.label == format!("CPC - {}", k.name)));
    assert_eq!(
        saved.kept.iter().map(|k| k.time_slots_count).sum::<i64>(),
        slots
    );
    assert_eq!(saved.entity.floors.len() as i64, used_floors);
    assert_eq!(
        count(
            &db,
            &format!("SELECT COUNT(*) FROM floors WHERE venue_id = '{CPC}'")
        ),
        used_floors
    );
    // Creators can be replaced; a non-admin author is kept (OQ-007).
    let venue: Venue = ok(
        &db,
        &ctx(&owner()),
        "update_venue",
        json!({ "venueId": CUSTOM_VENUE, "payload": { "name": "Custom", "creator_ids": [other().id] } }),
    );
    let mut ids = venue.creator_ids.clone();
    ids.sort();
    let mut expected = vec![other().id, owner().id];
    expected.sort();
    assert_eq!(ids, expected);
    assert_eq!(
        names(&venue.creators, |c| &c.name),
        vec![
            "ash (ash@test.localhost)",
            "visitor (visitor@test.localhost)"
        ]
    );
    let e = err(
        &db,
        &ctx(&owner()),
        "update_venue",
        json!({ "venueId": CUSTOM_VENUE, "payload": { "name": "Custom", "creator_ids": ["nope"] } }),
    );
    assert_eq!(
        violations(&e),
        v(&[("creator_ids", "validators.user_not_found")])
    );
}

#[test]
fn rooms_crud() {
    let db = demo();
    let all: Paginated<Room> = ok(&db, &ctx(&admin()), "list_rooms", json!({ "perPage": 50 }));
    assert_eq!(all.total, 12);
    let mine: Paginated<Room> = ok(&db, &ctx(&owner()), "list_rooms", json!({}));
    assert_eq!(mine.total, 7);
    let floor_rooms: Paginated<Room> =
        ok(&db, &ctx(&admin()), "list_rooms", json!({ "floorId": RDC }));
    assert_eq!(floor_rooms.total, 3);
    let room: Room = ok(
        &db,
        &ctx(&admin()),
        "create_room",
        json!({ "payload": { "name": "New room", "floor_id": RDC, "booths": [{ "name": "B1" }] } }),
    );
    assert_eq!(
        (
            room.floor_name.as_str(),
            room.venue_name.as_str(),
            room.booths.len()
        ),
        ("RDC", "CPC", 1)
    );
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "create_room",
            json!({ "payload": { "name": "X", "floor_id": RDC } }),
        ),
        ErrorCode::Forbidden,
    );
    let e = err(
        &db,
        &ctx(&admin()),
        "update_room",
        json!({ "roomId": room.id, "payload": { "name": "X", "floor_id": CUSTOM_GROUND } }),
    );
    assert_eq!(
        violations(&e),
        v(&[("floor_id", "validators.cannot_change")])
    );
    let got: Room = ok(
        &db,
        &ctx(&admin()),
        "get_room",
        json!({ "roomId": HALL_PRINCIPAL }),
    );
    assert_eq!(got.booths.len(), 2);
    assert_code(
        &err(
            &db,
            &ctx(&other()),
            "get_room",
            json!({ "roomId": HALL_PRINCIPAL }),
        ),
        ErrorCode::Forbidden,
    );
    assert_code(
        &err(
            &db,
            &ctx(&admin()),
            "delete_room",
            json!({ "roomId": HALL_PRINCIPAL }),
        ),
        ErrorCode::Conflict,
    );
    let renamed: Room = ok(
        &db,
        &ctx(&admin()),
        "update_room",
        json!({ "roomId": room.id, "payload": { "name": "Renamed", "floor_id": RDC, "booths": [] } }),
    );
    assert!(renamed.booths.is_empty());
    assert_eq!(
        call(
            &db,
            &ctx(&admin()),
            "delete_room",
            json!({ "roomId": room.id })
        )
        .unwrap(),
        Value::Null
    );
}

#[test]
fn booths_crud() {
    let db = demo();
    let all: Paginated<Booth> = ok(&db, &ctx(&admin()), "list_booths", json!({ "perPage": 50 }));
    assert_eq!(all.total, 14);
    let mine: Paginated<Booth> = ok(&db, &ctx(&owner()), "list_booths", json!({}));
    assert_eq!(
        names(&mine.items, |b| &b.name),
        vec!["Custom Main hall table 1"]
    );
    let booth: Booth = ok(
        &db,
        &ctx(&admin()),
        "get_booth",
        json!({ "boothId": TABLE_JDR_1 }),
    );
    assert_eq!(
        booth.label,
        "CPC - RDC - Hall principal - Table face pôle JdR 1"
    );
    assert_eq!(
        booth.available_equipment,
        json!({ "table": 2, "chairs": 6 })
            .as_object()
            .unwrap()
            .clone()
    );

    let e = err(
        &db,
        &ctx(&admin()),
        "create_booth",
        json!({ "payload": { "name": "", "room_id": HALL_JEUX, "max_number_of_participants": -1, "available_equipment": { "": 1 } } }),
    );
    assert_eq!(
        violations(&e),
        v(&[
            ("name", "validators.name_blank"),
            ("max_number_of_participants", "validators.integer_invalid"),
            ("available_equipment", "validators.equipment_invalid")
        ])
    );
    assert_code(
        &err(
            &db,
            &ctx(&admin()),
            "create_booth",
            json!({ "payload": { "name": "X", "room_id": HALL_JEUX, "available_equipment": [] } }),
        ),
        ErrorCode::InvalidParams,
    );
    let created: Booth = ok(
        &db,
        &ctx(&owner()),
        "create_booth",
        json!({ "payload": { "name": "T2", "room_id": CUSTOM_ENTRY_HALL, "max_number_of_participants": null, "available_equipment": {}, "allow_attendee_registration": false } }),
    );
    assert!(!created.allow_attendee_registration);
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "update_booth",
            json!({ "boothId": created.id, "payload": { "name": "T2", "room_id": HALL_JEUX } }),
        ),
        ErrorCode::Forbidden,
    );
    let moved: Booth = ok(
        &db,
        &ctx(&admin()),
        "update_booth",
        json!({ "boothId": created.id, "payload": { "name": "T3", "room_id": HALL_JEUX, "max_number_of_participants": 4 } }),
    );
    assert_eq!(
        (moved.room_name.as_str(), moved.max_number_of_participants),
        ("Hall jeux", Some(4))
    );
    assert_code(
        &err(
            &db,
            &ctx(&admin()),
            "delete_booth",
            json!({ "boothId": TABLE_JDR_1 }),
        ),
        ErrorCode::Conflict,
    );
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "delete_booth",
            json!({ "boothId": CUSTOM_BOOTH }),
        ),
        ErrorCode::Forbidden,
    );
    assert_eq!(
        call(
            &db,
            &ctx(&admin()),
            "delete_booth",
            json!({ "boothId": created.id })
        )
        .unwrap(),
        Value::Null
    );
    assert_code(
        &err(
            &db,
            &ctx(&admin()),
            "get_booth",
            json!({ "boothId": created.id }),
        ),
        ErrorCode::NotFound,
    );
}

// ---------------------------------------------------------------------------------------------
// Events, time slots

fn event_payload(overrides: Value) -> Value {
    let mut base = json!({
        "name": "TDC", "description": "  Fun  ", "venue_id": CPC,
        "starts_at": "2026-05-01T08:00", "ends_at": "2026-05-02T20:00:00", "creator_ids": []
    });
    for (k, val) in overrides.as_object().unwrap() {
        base[k] = val.clone();
    }
    base
}

#[test]
fn update_event_regenerates_a_unique_slug_only_when_the_name_changes() {
    let db = demo();
    let update = |name: &str| -> Event {
        ok(
            &db,
            &ctx(&admin()),
            "update_event",
            json!({ "eventId": CUSTOM_EVENT, "payload": event_payload(json!({ "name": name, "venue_id": CUSTOM_VENUE, "starts_at": "2026-04-25T08:00", "ends_at": "2026-04-26T20:00" })) }),
        )
    };
    // Same (trimmed) name: slug kept.
    assert_eq!(update("  Custom event ").slug, "custom-event");
    // Taken by another event: suffixed like create_event.
    assert_eq!(update("TDC").slug, "tdc-1");
    // A different name with the same base slug: `tdc-1` is the event's own slug, which does not
    // count as taken, so it is kept (not `tdc-2`).
    assert_eq!(update("  TDC!").slug, "tdc-1");
    // Rename to a free slug.
    assert_eq!(update("Brand new").slug, "brand-new");
    assert_eq!(
        count(
            &db,
            "SELECT COUNT(*) FROM events WHERE slug IN ('tdc', 'brand-new')"
        ),
        2
    );
}

#[test]
fn events_crud_and_rules() {
    let db = demo();
    let all: Paginated<Event> = ok(&db, &ctx(&admin()), "list_events", json!({}));
    assert_eq!(names(&all.items, |e| &e.name), vec!["Custom event", "TDC"]);
    let mine: Paginated<Event> = ok(&db, &ctx(&owner()), "list_events", json!({}));
    assert_eq!(names(&mine.items, |e| &e.name), vec!["Custom event"]);

    let event: Event = ok(
        &db,
        &ctx(&admin()),
        "create_event",
        json!({ "payload": event_payload(json!({})) }),
    );
    assert_eq!(event.slug, "tdc-1");
    assert_eq!(event.description, "Fun");
    assert_eq!(
        (event.starts_at.as_str(), event.ends_at.as_str()),
        ("2026-05-01T08:00:00", "2026-05-02T20:00:00")
    );
    assert!(
        event.allow_activity_registration
            && event.allow_attendee_registration
            && !event.is_published
            && !event.is_online_event
    );
    assert!(event.creator_ids.is_empty());

    // A non-admin creator is added; venues the user cannot see are refused (OQ-004).
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "create_event",
            json!({ "payload": event_payload(json!({ "name": "Mine" })) }),
        ),
        ErrorCode::Forbidden,
    );
    let theirs: Event = ok(
        &db,
        &ctx(&owner()),
        "create_event",
        json!({ "payload": event_payload(json!({ "name": "Évènement à Noël", "venue_id": CUSTOM_VENUE })) }),
    );
    assert_eq!(theirs.slug, "evenement-a-noel");
    assert_eq!(theirs.creator_ids, vec![owner().id]);
    assert_eq!(
        names(&theirs.creators, |c| &c.name),
        vec!["visitor (visitor@test.localhost)"]
    );

    let e = err(
        &db,
        &ctx(&admin()),
        "create_event",
        json!({ "payload": event_payload(json!({ "name": "", "venue_id": "nope", "starts_at": "2026-05-02T08:00", "ends_at": "2026-05-01T08:00", "locale": "de", "contact_email": "x" })) }),
    );
    assert_eq!(
        violations(&e),
        v(&[
            ("name", "validators.name_blank"),
            ("starts_at", "validators.starts_before_ends"),
            ("ends_at", "validators.ends_after_starts"),
            ("contact_email", "validators.email_invalid"),
            ("locale", "validators.locale_invalid"),
            ("venue_id", "validators.not_found"),
        ])
    );
    let e = err(
        &db,
        &ctx(&admin()),
        "create_event",
        json!({ "payload": event_payload(json!({ "starts_at": "tomorrow" })) }),
    );
    assert_eq!(
        violations(&e),
        v(&[("starts_at", "validators.datetime_invalid")])
    );

    // Update: new name → new slug (BR-005), venue locked once the event has time slots.
    let updated: Event = ok(
        &db,
        &ctx(&other()),
        "update_event",
        json!({ "eventId": TDC, "payload": event_payload(json!({ "name": "TDC 2026", "starts_at": "2026-04-25T08:00", "ends_at": "2026-04-26T20:00", "is_published": true })) }),
    );
    assert_eq!(
        (updated.name.as_str(), updated.slug.as_str()),
        ("TDC 2026", "tdc-2026")
    );
    assert_eq!(updated.creator_ids, vec![other().id]);
    let e = err(
        &db,
        &ctx(&admin()),
        "update_event",
        json!({ "eventId": TDC, "payload": event_payload(json!({ "venue_id": CUSTOM_VENUE })) }),
    );
    assert_eq!(
        violations(&e),
        v(&[("venue_id", "validators.cannot_change")])
    );
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "update_event",
            json!({ "eventId": TDC, "payload": event_payload(json!({})) }),
        ),
        ErrorCode::Forbidden,
    );
    assert_code(
        &err(&db, &ctx(&owner()), "get_event", json!({ "eventId": TDC })),
        ErrorCode::Forbidden,
    );
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "get_event",
            json!({ "eventId": "nope" }),
        ),
        ErrorCode::NotFound,
    );

    assert_code(
        &err(
            &db,
            &ctx(&admin()),
            "delete_event",
            json!({ "eventId": TDC }),
        ),
        ErrorCode::Conflict,
    );
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "delete_event",
            json!({ "eventId": theirs.id }),
        ),
        ErrorCode::Forbidden,
    );
    assert_eq!(
        call(
            &db,
            &ctx(&admin()),
            "delete_event",
            json!({ "eventId": theirs.id })
        )
        .unwrap(),
        Value::Null
    );

    let upcoming: Vec<Ref> = ok(&db, &ctx(&other()), "list_upcoming_events", json!({}));
    assert_eq!(names(&upcoming, |r| &r.name), vec!["TDC 2026"]);
    let upcoming: Vec<Ref> = ok(&db, &ctx(&admin()), "list_upcoming_events", json!({}));
    assert_eq!(upcoming.len(), 3);
}

fn slot_payload(overrides: Value) -> Value {
    let mut base = json!({ "event_id": TDC, "booth_id": TABLE_JDR_2, "starts_at": "2026-04-25T09:00", "ends_at": "2026-04-25T10:00", "is_open": true, "available_equipment": {} });
    for (k, val) in overrides.as_object().unwrap() {
        base[k] = val.clone();
    }
    base
}

#[test]
fn time_slots_crud_and_rules() {
    let db = demo();
    let all: Paginated<TimeSlot> = ok(
        &db,
        &ctx(&admin()),
        "list_time_slots",
        json!({ "eventId": TDC, "perPage": 50 }),
    );
    assert_eq!(all.total, 11);
    let theirs: Paginated<TimeSlot> = ok(&db, &ctx(&owner()), "list_time_slots", json!({}));
    assert_eq!(theirs.total, 0);
    let slot: TimeSlot = ok(
        &db,
        &ctx(&admin()),
        "get_time_slot",
        json!({ "timeSlotId": SLOT_1D5 }),
    );
    assert!(slot.closed_for_planning);
    assert_eq!(slot.scheduled_activities_count, 1);
    assert_eq!(
        slot.booth_label,
        "CPC - RDC - Hall principal - Table face pôle JdR 1"
    );
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "get_time_slot",
            json!({ "timeSlotId": SLOT_1D5 }),
        ),
        ErrorCode::Forbidden,
    );

    let created: TimeSlot = ok(
        &db,
        &ctx(&other()),
        "create_time_slot",
        json!({ "payload": slot_payload(json!({ "available_equipment": { "Dice": 4 } })) }),
    );
    assert_eq!(
        (created.starts_at.as_str(), created.closed_for_planning),
        ("2026-04-25T09:00:00", false)
    );
    // Same booth, overlapping (BR-008).
    let e = err(
        &db,
        &ctx(&admin()),
        "create_time_slot",
        json!({ "payload": slot_payload(json!({ "starts_at": "2026-04-25T09:30" })) }),
    );
    assert_eq!(
        violations(&e),
        v(&[
            ("starts_at", "validators.time_slot_overlap"),
            ("ends_at", "")
        ])
    );
    // Outside the event (BR-007), booth of another venue, unknown event.
    let e = err(
        &db,
        &ctx(&admin()),
        "create_time_slot",
        json!({ "payload": slot_payload(json!({ "booth_id": CUSTOM_BOOTH, "starts_at": "2026-04-24T09:00" })) }),
    );
    assert_eq!(
        violations(&e),
        v(&[
            ("booth_id", "validators.booth_not_in_venue"),
            ("starts_at", "validators.time_slot_outside_event")
        ])
    );
    let e = err(
        &db,
        &ctx(&admin()),
        "create_time_slot",
        json!({ "payload": slot_payload(json!({ "event_id": "nope", "booth_id": "" })) }),
    );
    assert_eq!(
        violations(&e),
        v(&[
            ("booth_id", "validators.required"),
            ("event_id", "validators.not_found")
        ])
    );
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "create_time_slot",
            json!({ "payload": slot_payload(json!({})) }),
        ),
        ErrorCode::Forbidden,
    );

    // Update may keep its own range (excluded from the overlap check).
    let updated: TimeSlot = ok(
        &db,
        &ctx(&other()),
        "update_time_slot",
        json!({ "timeSlotId": created.id, "payload": slot_payload(json!({ "is_open": false })) }),
    );
    assert!(updated.closed_for_planning);
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "update_time_slot",
            json!({ "timeSlotId": created.id, "payload": slot_payload(json!({})) }),
        ),
        ErrorCode::Forbidden,
    );

    // Calendar creation: same validation.
    let from_calendar: TimeSlot = ok(
        &db,
        &ctx(&other()),
        "create_time_slot_from_calendar",
        json!({ "eventId": TDC, "boothId": TABLE_JDR_2, "startsAt": "2026-04-25T11:00", "endsAt": "2026-04-25T12:00" }),
    );
    assert!(from_calendar.is_open);
    let e = err(
        &db,
        &ctx(&admin()),
        "create_time_slot_from_calendar",
        json!({ "eventId": TDC, "boothId": " ", "startsAt": "x", "endsAt": "2026-04-25T12:00" }),
    );
    assert_eq!(
        violations(&e),
        v(&[
            ("starts_at", "validators.datetime_invalid"),
            ("booth_id", "validators.required")
        ])
    );
    assert_code(
        &err(
            &db,
            &ctx(&admin()),
            "create_time_slot_from_calendar",
            json!({ "eventId": "nope", "boothId": TABLE_JDR_2, "startsAt": "x", "endsAt": "y" }),
        ),
        ErrorCode::NotFound,
    );
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "create_time_slot_from_calendar",
            json!({ "eventId": TDC, "boothId": TABLE_JDR_2, "startsAt": "x", "endsAt": "y" }),
        ),
        ErrorCode::Forbidden,
    );

    assert_code(
        &err(
            &db,
            &ctx(&admin()),
            "delete_time_slot",
            json!({ "timeSlotId": SLOT_28B }),
        ),
        ErrorCode::Conflict,
    );
    assert_code(
        &err(
            &db,
            &ctx(&other()),
            "delete_time_slot",
            json!({ "timeSlotId": created.id }),
        ),
        ErrorCode::Forbidden,
    );
    assert_eq!(
        call(
            &db,
            &ctx(&admin()),
            "delete_time_slot",
            json!({ "timeSlotId": created.id })
        )
        .unwrap(),
        Value::Null
    );
}

// ---------------------------------------------------------------------------------------------
// Activities, schedules, attendees

#[test]
fn activities_crud() {
    let db = demo();
    let all: Paginated<Activity> = ok(&db, &ctx(&admin()), "list_activities", json!({}));
    assert_eq!(
        names(&all.items, |a| &a.name),
        vec!["Activité de jeu", "Concert", "Visitor activity"]
    );
    let mine: Paginated<Activity> = ok(&db, &ctx(&owner()), "list_activities", json!({}));
    assert_eq!(mine.total, 2);
    let created: Activity = ok(
        &db,
        &ctx(&other()),
        "create_activity",
        json!({ "payload": { "name": "New Activity", "max_number_of_participants": 3, "needed_equipment": { "Table": 1 } } }),
    );
    assert_eq!(created.creator_ids, vec![other().id]);
    assert_eq!(created.description, "");
    let e = err(
        &db,
        &ctx(&admin()),
        "create_activity",
        json!({ "payload": { "name": "", "max_number_of_participants": 1.5 } }),
    );
    assert_eq!(
        violations(&e),
        v(&[
            ("name", "validators.name_blank"),
            ("max_number_of_participants", "validators.integer_invalid")
        ])
    );
    let updated: Activity = ok(
        &db,
        &ctx(&other()),
        "update_activity",
        json!({ "activityId": created.id, "payload": { "name": "Renamed", "description": "d" } }),
    );
    assert_eq!(
        (updated.name.as_str(), updated.description.as_str()),
        ("Renamed", "d")
    );
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "update_activity",
            json!({ "activityId": created.id, "payload": { "name": "x" } }),
        ),
        ErrorCode::Forbidden,
    );
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "get_activity",
            json!({ "activityId": CONCERT }),
        ),
        ErrorCode::Forbidden,
    );
    assert_code(
        &err(
            &db,
            &ctx(&admin()),
            "get_activity",
            json!({ "activityId": "nope" }),
        ),
        ErrorCode::NotFound,
    );
    assert_code(
        &err(
            &db,
            &ctx(&admin()),
            "delete_activity",
            json!({ "activityId": CONCERT }),
        ),
        ErrorCode::Conflict,
    );
    assert_code(
        &err(
            &db,
            &ctx(&other()),
            "delete_activity",
            json!({ "activityId": created.id }),
        ),
        ErrorCode::Forbidden,
    );
    assert_eq!(
        call(
            &db,
            &ctx(&admin()),
            "delete_activity",
            json!({ "activityId": created.id })
        )
        .unwrap(),
        Value::Null
    );
    let my: Vec<Ref> = ok(&db, &ctx(&owner()), "list_my_activities", json!({}));
    assert_eq!(
        names(&my, |r| &r.name),
        vec!["Activité de jeu", "Visitor activity"]
    );
    let options: Vec<Ref> = ok(&db, &ctx(&admin()), "list_activity_options", json!({}));
    assert_eq!(options.len(), 3);
}

#[test]
fn scheduled_activities_lifecycle() {
    let db = demo();
    let all: Paginated<ScheduledActivity> =
        ok(&db, &ctx(&admin()), "list_scheduled_activities", json!({}));
    assert_eq!(all.total, 8);
    let visitor: Paginated<ScheduledActivity> =
        ok(&db, &ctx(&owner()), "list_scheduled_activities", json!({}));
    assert_eq!(visitor.total, 4);
    let accepted: Paginated<ScheduledActivity> = ok(
        &db,
        &ctx(&admin()),
        "list_scheduled_activities",
        json!({ "state": "accepted" }),
    );
    assert_eq!(accepted.total, 2);
    assert_code(
        &err(
            &db,
            &ctx(&admin()),
            "list_scheduled_activities",
            json!({ "state": "nope" }),
        ),
        ErrorCode::InvalidParams,
    );

    let created: ScheduledActivity = ok(
        &db,
        &ctx(&owner()),
        "create_scheduled_activity",
        json!({ "payload": { "activity_id": VISITOR_ACTIVITY, "time_slot_id": SLOT_ED5 } }),
    );
    assert_eq!(
        (
            created.state.as_str(),
            created.submitted_by_username.as_deref()
        ),
        ("pending_review", Some("visitor"))
    );
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "create_scheduled_activity",
            json!({ "payload": { "activity_id": CONCERT, "time_slot_id": SLOT_ED5 } }),
        ),
        ErrorCode::Forbidden,
    );
    let e = err(
        &db,
        &ctx(&admin()),
        "create_scheduled_activity",
        json!({ "payload": { "activity_id": CONCERT, "time_slot_id": SLOT_1D5 } }),
    );
    assert_eq!(
        violations(&e),
        v(&[
            ("activity_id", "validators.schedule_overlap"),
            ("time_slot_id", "")
        ])
    );
    let e = err(
        &db,
        &ctx(&admin()),
        "create_scheduled_activity",
        json!({ "payload": { "activity_id": "nope", "time_slot_id": "" } }),
    );
    assert_eq!(
        violations(&e),
        v(&[
            ("time_slot_id", "validators.required"),
            ("activity_id", "validators.not_found")
        ])
    );

    // Visibility: submitter and event creators.
    let _: ScheduledActivity = ok(
        &db,
        &ctx(&owner()),
        "get_scheduled_activity",
        json!({ "scheduledActivityId": SA_VISITOR_PENDING }),
    );
    let _: ScheduledActivity = ok(
        &db,
        &ctx(&other()),
        "get_scheduled_activity",
        json!({ "scheduledActivityId": SA_CREATED }),
    );
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "get_scheduled_activity",
            json!({ "scheduledActivityId": SA_CREATED }),
        ),
        ErrorCode::Forbidden,
    );
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "get_scheduled_activity",
            json!({ "scheduledActivityId": "nope" }),
        ),
        ErrorCode::NotFound,
    );

    // Preview of accept (Q-24): same access checks, read-only, the schedules accept would reject.
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "preview_accept_scheduled_activity",
            json!({ "scheduledActivityId": SA_PENDING }),
        ),
        ErrorCode::Forbidden,
    );
    assert_code(
        &err(
            &db,
            &ctx(&other()),
            "preview_accept_scheduled_activity",
            json!({ "scheduledActivityId": "nope" }),
        ),
        ErrorCode::NotFound,
    );
    let preview: Vec<ScheduledActivity> = ok(
        &db,
        &ctx(&other()),
        "preview_accept_scheduled_activity",
        json!({ "scheduledActivityId": SA_PENDING }),
    );
    assert_eq!(preview.len(), 2);
    assert!(preview.iter().all(|p| p.time_slot_id == SLOT_28B
        && p.id != SA_PENDING
        && matches!(p.state.as_str(), "created" | "pending_review")));
    let preview_ids: Vec<String> = preview.iter().map(|p| p.id.clone()).collect();

    // Accept (BR-013): the other changeable schedules of the slot are rejected.
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "accept_scheduled_activity",
            json!({ "scheduledActivityId": SA_PENDING }),
        ),
        ErrorCode::Forbidden,
    );
    let a: ScheduledActivity = ok(
        &db,
        &ctx(&other()),
        "accept_scheduled_activity",
        json!({ "scheduledActivityId": SA_PENDING }),
    );
    assert_eq!((a.state.as_str(), a.can_change_state), ("accepted", false));
    for id in &preview_ids {
        assert_eq!(
            count(
                &db,
                &format!("SELECT COUNT(*) FROM scheduled_activities WHERE id = '{id}' AND state = 'rejected'")
            ),
            1
        );
    }
    let after: Vec<ScheduledActivity> = ok(
        &db,
        &ctx(&other()),
        "preview_accept_scheduled_activity",
        json!({ "scheduledActivityId": SA_PENDING }),
    );
    assert!(after.is_empty());
    assert_eq!(count(&db, &format!("SELECT COUNT(*) FROM scheduled_activities WHERE time_slot_id = '{SLOT_28B}' AND state = 'rejected'")), 2);
    assert_eq!(
        err(
            &db,
            &ctx(&admin()),
            "accept_scheduled_activity",
            json!({ "scheduledActivityId": SA_CREATED })
        )
        .message,
        "errors.schedule_state_final"
    );
    assert_eq!(
        err(
            &db,
            &ctx(&admin()),
            "reject_scheduled_activity",
            json!({ "scheduledActivityId": SA_ACCEPTED })
        )
        .message,
        "errors.schedule_already_accepted"
    );
    let r: ScheduledActivity = ok(
        &db,
        &ctx(&admin()),
        "reject_scheduled_activity",
        json!({ "scheduledActivityId": SA_REJECTED }),
    );
    assert_eq!(r.state, "rejected");
    let r: ScheduledActivity = ok(
        &db,
        &ctx(&admin()),
        "reject_scheduled_activity",
        json!({ "scheduledActivityId": created.id }),
    );
    assert_eq!(r.state, "rejected");

    // Accepting while another one of the slot is accepted (only reachable through data edits).
    exec(
        &db,
        &format!(
            "UPDATE scheduled_activities SET state = 'pending_review' WHERE id = '{SA_CREATED}'"
        ),
    );
    assert_eq!(
        err(
            &db,
            &ctx(&admin()),
            "accept_scheduled_activity",
            json!({ "scheduledActivityId": SA_CREATED })
        )
        .message,
        "errors.schedule_conflict"
    );
}

#[test]
fn attendees_list_is_scoped_to_event_owners() {
    let db = demo();
    let admin_list: Paginated<Attendee> = ok(
        &db,
        &ctx(&admin()),
        "list_attendees",
        json!({ "scheduledActivityId": SA_ACCEPTED }),
    );
    assert_eq!(names(&admin_list.items, |a| &a.name), vec!["Alex Doe"]);
    assert_eq!(admin_list.items[0].registered_by_username, "visitor");
    let ash: Paginated<Attendee> = ok(&db, &ctx(&other()), "list_attendees", json!({}));
    assert_eq!(ash.total, 1);
    let visitor: Paginated<Attendee> = ok(&db, &ctx(&owner()), "list_attendees", json!({}));
    assert_eq!(visitor.total, 0);
    assert_code(
        &err(&db, &anonymous(), "list_attendees", json!({})),
        ErrorCode::Unauthenticated,
    );
}

// ---------------------------------------------------------------------------------------------
// Options, calendar, dashboard

#[test]
fn select_options_are_scoped() {
    let db = demo();
    let venues: Vec<Ref> = ok(&db, &ctx(&owner()), "list_venue_options", json!({}));
    assert_eq!(names(&venues, |r| &r.name), vec!["Custom"]);
    let floors: Vec<Ref> = ok(
        &db,
        &ctx(&admin()),
        "list_floor_options",
        json!({ "venueId": CPC }),
    );
    assert_eq!(floors[0].name, "CPC - 1e étage");
    let rooms: Vec<Ref> = ok(
        &db,
        &ctx(&owner()),
        "list_room_options",
        json!({ "floorId": CUSTOM_GROUND }),
    );
    assert_eq!(rooms.len(), 3);
    let booths: Vec<BoothOption> = ok(&db, &ctx(&owner()), "list_booth_options", json!({}));
    assert_eq!(booths.len(), 1);
    assert_eq!(
        booths[0].label,
        "Custom - Ground floor - Custom Entry hall - Custom Main hall table 1"
    );
    let event_booths: Vec<BoothOption> = ok(
        &db,
        &ctx(&other()),
        "list_event_booth_options",
        json!({ "eventId": TDC }),
    );
    assert_eq!(event_booths.len(), 13);
    let none: Vec<BoothOption> = ok(
        &db,
        &ctx(&owner()),
        "list_event_booth_options",
        json!({ "eventId": TDC }),
    );
    assert!(none.is_empty());
    let events: Vec<Ref> = ok(&db, &ctx(&admin()), "list_event_options", json!({}));
    assert_eq!(names(&events, |r| &r.name), vec!["Custom event", "TDC"]);
    // Visitor: slots open to proposals of published events (TDC), not closed.
    let slots: Vec<TimeSlotOption> = ok(&db, &ctx(&owner()), "list_time_slot_options", json!({}));
    assert!(
        !slots.is_empty()
            && slots
                .iter()
                .all(|s| !s.closed_for_planning && s.event_id == TDC)
    );
    let all_slots: Vec<TimeSlotOption> = ok(
        &db,
        &ctx(&admin()),
        "list_time_slot_options",
        json!({ "eventId": TDC }),
    );
    assert_eq!(all_slots.len(), 11);
    let users: Vec<Ref> = ok(
        &db,
        &ctx(&admin()),
        "list_user_options",
        json!({ "search": "test.localhost" }),
    );
    assert_eq!(users.len(), 4);
    // Q-22: admins need 2 characters (an empty search gives nothing), every word must match.
    for search in ["", " a "] {
        let none: Vec<Ref> = ok(
            &db,
            &ctx(&admin()),
            "list_user_options",
            json!({ "search": search }),
        );
        assert!(none.is_empty(), "{search:?}");
    }
    let words: Vec<Ref> = ok(
        &db,
        &ctx(&admin()),
        "list_user_options",
        json!({ "search": "ÀSH test" }),
    );
    assert_eq!(names(&words, |r| &r.name), vec!["ash (ash@test.localhost)"]);
    let exact: Vec<Ref> = ok(
        &db,
        &ctx(&owner()),
        "list_user_options",
        json!({ "search": "ASH" }),
    );
    assert_eq!(names(&exact, |r| &r.name), vec!["ash (ash@test.localhost)"]);
    let partial: Vec<Ref> = ok(
        &db,
        &ctx(&owner()),
        "list_user_options",
        json!({ "search": "as" }),
    );
    assert!(partial.is_empty());
}

#[test]
fn list_searches_fold_case_and_accents_and_need_every_word() {
    let db = demo();
    let search = |command: &str, search: &str| -> i64 {
        let page: Value = ok(
            &db,
            &ctx(&admin()),
            command,
            json!({ "search": search, "perPage": 100 }),
        );
        page["total"].as_i64().unwrap()
    };
    // Q-16: "activite jeu" finds "Activité de jeu"; a word matching nothing empties the list.
    assert!(search("list_activities", "ACTIVITE jeu") >= 1);
    assert_eq!(search("list_activities", "activite zzzz"), 0);
    // Q-18: time slots are searched on the event name and the booth label.
    let by_label = search("list_time_slots", "tdc hall");
    assert!(by_label >= 1);
    assert_eq!(search("list_time_slots", "%"), 0);
    // Q-14: lists carry the creators.
    let events: Paginated<Event> = ok(&db, &ctx(&admin()), "list_events", json!({}));
    assert!(events
        .items
        .iter()
        .all(|e| e.creators.len() == e.creator_ids.len()));
    let activities: Paginated<Activity> = ok(&db, &ctx(&admin()), "list_activities", json!({}));
    assert!(activities
        .items
        .iter()
        .all(|a| a.creators.len() == a.creator_ids.len()));
    assert!(activities.items.iter().any(|a| !a.creators.is_empty()));
}

#[test]
fn calendar_data() {
    let db = demo();
    let data: CalendarData = ok(
        &db,
        &ctx(&other()),
        "get_calendar_data",
        json!({ "eventId": TDC }),
    );
    assert_eq!(data.event.name, "TDC");
    assert_eq!(names(&data.events, |r| &r.name), vec!["TDC"]);
    assert_eq!(
        names(&data.resources, |r| &r.title),
        vec!["RDC", "Entresol", "1e étage", "2e étage"]
    );
    assert_eq!(
        data.resources[0].children.as_ref().unwrap()[0].title,
        "Hall principal"
    );
    let activities = data
        .entries
        .iter()
        .filter(|e| e.extended_props.kind == "activity")
        .count();
    let empty = data
        .entries
        .iter()
        .filter(|e| e.extended_props.kind == "empty_slot")
        .count();
    // 8 schedules on 6 slots; 5 slots without any schedule.
    assert_eq!((activities, empty), (8, 5));
    let created = data.entries.iter().find(|e| e.id == SA_CREATED).unwrap();
    assert_eq!(
        (
            created.color.as_str(),
            created.extended_props.can_be_validated
        ),
        ("#343a40", Some(true))
    );
    let accepted = data.entries.iter().find(|e| e.id == SA_ACCEPTED).unwrap();
    assert_eq!(
        (
            accepted.color.as_str(),
            accepted.extended_props.can_be_validated
        ),
        ("#198754", None)
    );
    assert!(data.can_create_time_slots);
    assert_eq!(
        data.hours,
        vec!["09", "10", "11", "12", "14", "15", "18", "19"]
    );
    let serialised = serde_json::to_value(created).unwrap();
    assert!(serialised.get("resourceId").is_some() && serialised.get("extendedProps").is_some());

    let filtered: CalendarData = ok(
        &db,
        &ctx(&admin()),
        "get_calendar_data",
        json!({ "eventId": TDC, "states": "accepted, rejected" }),
    );
    assert_eq!(filtered.filter_states, vec!["rejected", "accepted"]);
    assert_eq!(
        filtered
            .entries
            .iter()
            .filter(|e| e.extended_props.kind == "activity")
            .count(),
        3
    );
    assert_code(
        &err(
            &db,
            &ctx(&admin()),
            "get_calendar_data",
            json!({ "eventId": TDC, "states": ["nope"] }),
        ),
        ErrorCode::InvalidParams,
    );
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "get_calendar_data",
            json!({ "eventId": TDC }),
        ),
        ErrorCode::NotFound,
    );
    assert_code(
        &err(
            &db,
            &ctx(&admin()),
            "get_calendar_data",
            json!({ "eventId": "nope" }),
        ),
        ErrorCode::NotFound,
    );
}

#[test]
fn dashboard_counts() {
    let db = demo();
    let admin_data: DashboardData = ok(&db, &ctx(&admin()), "get_dashboard", json!({}));
    assert_eq!(
        (
            admin_data.events,
            admin_data.upcoming_events,
            admin_data.venues,
            admin_data.activities,
            admin_data.time_slots
        ),
        (2, 2, 2, 3, 11)
    );
    assert_eq!(admin_data.users, Some(5));
    assert_eq!(
        serde_json::to_value(&admin_data.scheduled_activities).unwrap(),
        json!({ "created": 3, "pending_review": 2, "rejected": 1, "accepted": 2 })
    );
    let visitor: DashboardData = ok(&db, &ctx(&owner()), "get_dashboard", json!({}));
    assert_eq!(
        (
            visitor.events,
            visitor.venues,
            visitor.activities,
            visitor.time_slots,
            visitor.users
        ),
        (1, 1, 2, 0, None)
    );
    assert_eq!(
        serde_json::to_value(&visitor.scheduled_activities).unwrap(),
        json!({ "created": 0, "pending_review": 1, "rejected": 1, "accepted": 2 })
    );
}

// ---------------------------------------------------------------------------------------------
// Public site

#[test]
fn public_events_and_pages() {
    let db = demo();
    let events: Vec<PublicEventSummary> = ok(&db, &anonymous(), "list_public_events", json!({}));
    assert_eq!(names(&events, |e| &e.name), vec!["TDC", "Custom event"]);
    assert_eq!(events[0].venue_address, "Le Puy");
    exec(
        &db,
        &format!("UPDATE events SET is_published = 0 WHERE id = '{CUSTOM_EVENT}'"),
    );
    let events: Vec<PublicEventSummary> = ok(&db, &anonymous(), "list_public_events", json!({}));
    assert_eq!(events.len(), 1);
    assert_code(
        &err(
            &db,
            &anonymous(),
            "get_public_event",
            json!({ "slug": "custom-event" }),
        ),
        ErrorCode::NotFound,
    );
    assert_code(
        &err(
            &db,
            &anonymous(),
            "get_public_event",
            json!({ "slug": "nope" }),
        ),
        ErrorCode::NotFound,
    );

    let view: PublicEventView = ok(
        &db,
        &ctx(&owner()),
        "get_public_event",
        json!({ "slug": "tdc" }),
    );
    assert_eq!(
        names(&view.days, |d| &d.date),
        vec!["2026-04-25", "2026-04-26"]
    );
    let slots: Vec<&PublicTimeSlot> = view
        .days
        .iter()
        .flat_map(|d| &d.floors)
        .flat_map(|f| &f.rooms)
        .flat_map(|r| &r.time_slots)
        .collect();
    // BR-018: open slots + slots with an accepted activity (closed ones hidden).
    assert_eq!(slots.len(), 8);
    let with_accepted = slots.iter().find(|s| s.id == SLOT_1D5).unwrap();
    let accepted = with_accepted.accepted_activity.as_ref().unwrap();
    assert_eq!(
        (
            accepted.activity_name.as_str(),
            accepted.attendees_count,
            accepted.user_registered,
            accepted.can_be_registered_to
        ),
        ("Visitor activity", 1, true, true)
    );
    assert!(!with_accepted.can_submit_activity);
    assert!(slots.iter().all(|s| s.id != SLOT_CLOSED));

    let page: PublicTimeSlotPage = ok(
        &db,
        &local(),
        "get_public_time_slot",
        json!({ "timeSlotId": SLOT_ED5 }),
    );
    assert!(page.time_slot.can_submit_activity && page.time_slot.accepted_activity.is_none());
    assert_eq!(page.my_activities.len(), 3);
    let anonymous_page: PublicTimeSlotPage = ok(
        &db,
        &anonymous(),
        "get_public_time_slot",
        json!({ "timeSlotId": SLOT_ED5 }),
    );
    assert!(anonymous_page.my_activities.is_empty());
    assert_code(
        &err(
            &db,
            &anonymous(),
            "get_public_time_slot",
            json!({ "timeSlotId": "nope" }),
        ),
        ErrorCode::NotFound,
    );

    let schedule: PublicScheduledActivityPage = ok(
        &db,
        &ctx(&owner()),
        "get_public_scheduled_activity",
        json!({ "scheduledActivityId": SA_ACCEPTED }),
    );
    assert!(schedule.already_registered);
    assert_eq!(schedule.event.slug, "tdc");
    assert_code(
        &err(
            &db,
            &anonymous(),
            "get_public_scheduled_activity",
            json!({ "scheduledActivityId": "nope" }),
        ),
        ErrorCode::NotFound,
    );
    // F-18: proposals are never public, even for their submitter.
    for id in [SA_CREATED, SA_PENDING, SA_VISITOR_PENDING, SA_REJECTED] {
        for c in [anonymous(), ctx(&owner()), local()] {
            assert_code(
                &err(
                    &db,
                    &c,
                    "get_public_scheduled_activity",
                    json!({ "scheduledActivityId": id }),
                ),
                ErrorCode::NotFound,
            );
        }
    }
}

/// BR-036 / D-4: a web user may only propose their own activities; local targets every activity.
#[test]
fn selectable_activities_depend_on_the_mode() {
    let db = demo();
    let web: PublicTimeSlotPage = ok(
        &db,
        &ctx(&owner()),
        "get_public_time_slot",
        json!({ "timeSlotId": SLOT_ED5 }),
    );
    assert_eq!(
        names(&web.my_activities, |r| &r.name),
        vec!["Activité de jeu", "Visitor activity"]
    );
    let local_owner = ctx(&owner()).with_mode(crate::context::Mode::Tauri);
    let local_page: PublicTimeSlotPage = ok(
        &db,
        &local_owner,
        "get_public_time_slot",
        json!({ "timeSlotId": SLOT_ED5 }),
    );
    assert_eq!(local_page.my_activities.len(), 3);
    let e = err(
        &db,
        &ctx(&owner()),
        "submit_activity_to_slot",
        json!({ "timeSlotId": SLOT_ED5, "payload": { "activity_id": CONCERT } }),
    );
    assert_eq!(
        violations(&e),
        v(&[("activity_id", "validators.not_found")])
    );
}

/// F-04: back-office creation applies the public slot rules to users who are neither admin nor
/// creator of the slot's event (same order as the TS `createScheduledActivity`).
#[test]
fn create_scheduled_activity_slot_rules() {
    let db = demo();
    let create = |c: &crate::context::Ctx, activity: &str, slot: &str| {
        call(
            &db,
            c,
            "create_scheduled_activity",
            json!({ "payload": { "activity_id": activity, "time_slot_id": slot } }),
        )
    };
    let visitor = ctx(&owner());
    let closed = v(&[("time_slot_id", "event.error.cannot_submit_activity_to_slot")]);
    // Slot not open.
    let e = create(&visitor, VISITOR_ACTIVITY, SLOT_CLOSED).unwrap_err();
    assert_eq!(violations(&e), closed);
    // Accepted schedule: BR-009 is reported instead of "closed".
    let e = create(&visitor, VISITOR_ACTIVITY, SLOT_1D5).unwrap_err();
    assert_eq!(
        violations(&e),
        v(&[
            ("activity_id", "validators.schedule_overlap"),
            ("time_slot_id", "")
        ])
    );
    // Event refusing proposals.
    exec(
        &db,
        &format!("UPDATE events SET allow_activity_registration = 0 WHERE id = '{TDC}'"),
    );
    let e = create(&visitor, VISITOR_ACTIVITY, SLOT_ED5).unwrap_err();
    assert_eq!(violations(&e), closed);
    // Unpublished event: reported like an unknown slot, before BR-009.
    exec(
        &db,
        &format!("UPDATE events SET is_published = 0 WHERE id = '{TDC}'"),
    );
    for slot in [SLOT_ED5, SLOT_1D5, "nope"] {
        let e = create(&visitor, VISITOR_ACTIVITY, slot).unwrap_err();
        assert_eq!(
            violations(&e),
            v(&[("time_slot_id", "validators.not_found")])
        );
    }
    // Admins and creators of the event (ash owns TDC) may use any slot.
    let admin_created: ScheduledActivity =
        serde_json::from_value(create(&ctx(&admin()), CONCERT, SLOT_CLOSED).unwrap()).unwrap();
    assert_eq!(admin_created.time_slot_id, SLOT_CLOSED);
    exec(
        &db,
        &format!(
            "INSERT INTO activity_creators (activity_id, user_id) VALUES ('{CONCERT}', '{}')",
            other().id
        ),
    );
    let creator_created: ScheduledActivity =
        serde_json::from_value(create(&ctx(&other()), CONCERT, SLOT_ED5).unwrap()).unwrap();
    assert_eq!(creator_created.event_id, TDC);
    let e = create(&ctx(&other()), CONCERT, SLOT_1D5).unwrap_err();
    assert_eq!(
        violations(&e),
        v(&[
            ("activity_id", "validators.schedule_overlap"),
            ("time_slot_id", "")
        ])
    );
}

#[test]
fn submit_activity_to_slot() {
    let db = demo();
    let c = local();
    assert_eq!(
        err(
            &db,
            &c,
            "submit_activity_to_slot",
            json!({ "timeSlotId": SLOT_CLOSED, "payload": {} })
        )
        .message,
        "event.error.cannot_submit_activity_to_slot"
    );
    assert_eq!(
        err(
            &db,
            &c,
            "submit_activity_to_slot",
            json!({ "timeSlotId": SLOT_1D5, "payload": {} })
        )
        .message,
        "event.error.cannot_submit_activity_to_slot"
    );
    let e = err(
        &db,
        &c,
        "submit_activity_to_slot",
        json!({ "timeSlotId": SLOT_ED5, "payload": {} }),
    );
    assert_eq!(
        violations(&e),
        v(&[("activity_id", "validators.activity_required")])
    );
    let e = err(
        &db,
        &c,
        "submit_activity_to_slot",
        json!({ "timeSlotId": SLOT_ED5, "payload": { "new_activity": { "name": "" } } }),
    );
    assert_eq!(
        violations(&e),
        v(&[("new_activity.name", "validators.name_blank")])
    );

    let created: ScheduledActivity = ok(
        &db,
        &c,
        "submit_activity_to_slot",
        json!({ "timeSlotId": SLOT_ED5, "payload": { "activity_id": ACTIVITE_DE_JEU } }),
    );
    assert_eq!(
        (created.state.as_str(), created.submitted_by_id.as_deref()),
        ("pending_review", Some(crate::context::LOCAL_USER_ID))
    );
    let e = err(
        &db,
        &c,
        "submit_activity_to_slot",
        json!({ "timeSlotId": SLOT_ED5, "payload": { "activity_id": ACTIVITE_DE_JEU } }),
    );
    assert_eq!(
        violations(&e),
        v(&[("", "event.error.already_submitted_activity")])
    );
    let new: ScheduledActivity = ok(
        &db,
        &c,
        "submit_activity_to_slot",
        json!({ "timeSlotId": SLOT_ED5, "payload": { "activity_id": "ignored", "new_activity": { "name": "Brand new", "max_number_of_participants": 4 } } }),
    );
    assert_eq!(new.activity_name, "Brand new");
    assert_eq!(count(&db, &format!("SELECT COUNT(*) FROM activity_creators WHERE activity_id = '{}' AND user_id = '{}'", new.activity_id, crate::context::LOCAL_USER_ID)), 1);
}

#[test]
fn anonymous_submission_creates_an_account() {
    let db = demo();
    let e = err(
        &db,
        &anonymous(),
        "submit_activity_to_slot",
        json!({ "timeSlotId": SLOT_ED5, "payload": { "email": "visitor@test.localhost", "new_activity": { "name": "X" } } }),
    );
    assert_eq!(
        violations(&e),
        v(&[("email", "validators.email_requires_login")])
    );
    let e = err(
        &db,
        &anonymous(),
        "submit_activity_to_slot",
        json!({ "timeSlotId": SLOT_ED5, "payload": { "email": "bad", "new_activity": { "name": "X" } } }),
    );
    assert_eq!(violations(&e), v(&[("email", "validators.email_invalid")]));
    let created: ScheduledActivity = ok(
        &db,
        &anonymous(),
        "submit_activity_to_slot",
        json!({ "timeSlotId": SLOT_ED5, "locale": "en", "payload": { "email": "admin@elsewhere.test", "new_activity": { "name": "X" } } }),
    );
    // Username `admin` is taken: suffixed (OQ-019); unconfirmed e-mail → state `created` (BR-011).
    assert_eq!(
        (
            created.state.as_str(),
            created.submitted_by_username.as_deref()
        ),
        ("created", Some("admin-1"))
    );
    assert_eq!(count(&db, "SELECT COUNT(*) FROM users WHERE email = 'admin@elsewhere.test' AND locale = 'en' AND email_confirmed_at IS NULL"), 1);
}

#[test]
fn register_attendee() {
    let db = demo();
    let c = local();
    assert_eq!(err(&db, &c, "register_attendee", json!({ "scheduledActivityId": SA_CREATED, "payload": { "name": "A", "number_of_attendees": 1 } })).message, "event.error.cannot_register_to_activity");
    assert_code(
        &err(
            &db,
            &c,
            "register_attendee",
            json!({ "scheduledActivityId": "nope", "payload": {} }),
        ),
        ErrorCode::NotFound,
    );
    let e = err(
        &db,
        &c,
        "register_attendee",
        json!({ "scheduledActivityId": SA_ACCEPTED, "payload": { "name": " ", "number_of_attendees": 0 } }),
    );
    assert_eq!(
        violations(&e),
        v(&[
            ("name", "validators.name_blank"),
            ("number_of_attendees", "validators.integer_min")
        ])
    );
    let attendee: Attendee = ok(
        &db,
        &c,
        "register_attendee",
        json!({ "scheduledActivityId": SA_ACCEPTED, "payload": { "name": "Me", "number_of_attendees": 5 } }),
    );
    assert_eq!(
        (
            attendee.name.as_str(),
            attendee.number_of_attendees,
            attendee.registered_by_username.as_str()
        ),
        ("Me", 5, "local-admin")
    );
    let e = err(
        &db,
        &c,
        "register_attendee",
        json!({ "scheduledActivityId": SA_ACCEPTED, "payload": { "name": "Me", "number_of_attendees": 1 } }),
    );
    // QUIRKS-1 Q-03: a dedicated code, no violations.
    assert_code(&e, ErrorCode::AlreadyRegistered);
    assert_eq!(e.message, "event.error.already_registered_to_activity");
    assert!(e.violations.is_none());
    let e = err(
        &db,
        &ctx(&owner()),
        "register_attendee",
        json!({ "scheduledActivityId": SA_ACCEPTED, "payload": { "name": "Me" } }),
    );
    // QUIRKS-1 Q-03: a dedicated code, no violations.
    assert_code(&e, ErrorCode::AlreadyRegistered);
    assert_eq!(e.message, "event.error.already_registered_to_activity");
    assert!(e.violations.is_none());
}

/// The commands check their registry access themselves (first line), so that Tauri, which does
/// not go through the test dispatcher, gates them too: `unauthenticated` without user, then
/// `forbidden` for non-admins on the admin-only commands, before any lookup.
#[test]
fn commands_enforce_their_own_access() {
    use crate::commands::*;
    use crate::context::Mode;

    let db = demo();
    let anonymous = anonymous().with_mode(Mode::Demo).session();
    let owner = ctx(&owner()).with_mode(Mode::Demo).session();
    type Command<'a> = Box<dyn Fn() -> Result<(), crate::error::AppError> + 'a>;
    let id = |id: &str| id.to_string();
    let admin_only: Vec<(&str, Command)> = vec![
        (
            "reset_demo_data",
            Box::new(|| reset_demo_data::reset_demo_data(&db)),
        ),
        (
            "delete_venue",
            Box::new(|| delete_venue::delete_venue(&db, id(CPC))),
        ),
        (
            "delete_floor",
            Box::new(|| delete_floor::delete_floor(&db, id(RDC))),
        ),
        (
            "delete_room",
            Box::new(|| delete_room::delete_room(&db, id(HALL_PRINCIPAL))),
        ),
        (
            "delete_booth",
            Box::new(|| delete_booth::delete_booth(&db, id(TABLE_JDR_1))),
        ),
        (
            "delete_event",
            Box::new(|| delete_event::delete_event(&db, id(TDC))),
        ),
        (
            "delete_time_slot",
            Box::new(|| delete_time_slot::delete_time_slot(&db, id(SLOT_28B))),
        ),
        (
            "delete_activity",
            Box::new(|| delete_activity::delete_activity(&db, id(CONCERT))),
        ),
        (
            "delete_many",
            Box::new(|| {
                delete_many::delete_many(&db, DeletableEntity::Event, vec![id(TDC)]).map(|_| ())
            }),
        ),
    ];
    for (name, command) in &admin_only {
        db.set_session(anonymous.clone());
        assert_code(&command().unwrap_err(), ErrorCode::Unauthenticated);
        db.set_session(owner.clone());
        let e = command().unwrap_err();
        assert_code(&e, ErrorCode::Forbidden);
        assert_eq!(e.message, "errors.forbidden", "{name}");
    }
    assert_eq!(count(&db, "SELECT COUNT(*) FROM events"), 2);

    db.set_session(anonymous);
    for result in [
        list_venues::list_venues(&db, None, None, None, None, None).map(|_| ()),
        get_venue::get_venue(&db, id(CPC)).map(|_| ()),
        list_upcoming_events::list_upcoming_events(&db).map(|_| ()),
        list_venue_options::list_venue_options(&db).map(|_| ()),
        list_event_options::list_event_options(&db).map(|_| ()),
        list_time_slot_options::list_time_slot_options(&db, None).map(|_| ()),
        accept_scheduled_activity::accept_scheduled_activity(&db, id(SA_PENDING)).map(|_| ()),
        get_dashboard::get_dashboard(&db).map(|_| ()),
    ] {
        assert_code(&result.unwrap_err(), ErrorCode::Unauthenticated);
    }
    // Public commands need no user.
    assert!(list_public_events::list_public_events(&db).is_ok());
    assert!(current_user::current_user(&db).unwrap().is_none());
}

/// The app runs as the session of `DbState`: the local administrator by default; replacing the
/// session (what a future `login` command would do) changes who the commands run as.
#[test]
fn commands_run_as_the_session_user() {
    use crate::commands::{current_user, list_venues};
    use crate::context::{Session, LOCAL_USER_ID};

    let db = demo();
    db.set_session(Session::default());
    let user = current_user::current_user(&db).unwrap().unwrap();
    assert_eq!(user.id, LOCAL_USER_ID);
    let all = list_venues::list_venues(&db, None, None, None, None, None).unwrap();
    assert_eq!(all.total, 2);
    db.set_session(ctx(&other()).session());
    let user = current_user::current_user(&db).unwrap().unwrap();
    assert_eq!(user.id, other().id);
    let theirs = list_venues::list_venues(&db, None, None, None, None, None).unwrap();
    assert!(theirs.total < 2);
}
