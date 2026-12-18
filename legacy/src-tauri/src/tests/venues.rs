use crate::context::Ctx;
use crate::db::DbState;
use crate::entities::venues::{Venue, VenueListItem};
use crate::error::ErrorCode;
use crate::models::Paginated;
use crate::tests::support::*;
use serde_json::{json, Value};

const PNG: &str = "data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=";

fn payload(overrides: Value) -> Value {
    let mut base = json!({
        "name": "CPC", "address1": "12 rue des Jeux", "address2": null, "state": null,
        "zip_code": "43000", "city": "Le Puy", "country": "FR", "latitude": null, "longitude": null,
        "contact_name": null, "contact_email": null, "contact_phone": null
    });
    for (k, v) in overrides.as_object().unwrap() {
        base[k] = v.clone();
    }
    base
}

fn create(db: &DbState, c: &Ctx, overrides: Value) -> Venue {
    ok(
        db,
        c,
        "create_venue",
        json!({ "payload": payload(overrides) }),
    )
}

#[test]
fn create_trims_and_nulls_blank_values() {
    let db = test_db();
    let venue = create(
        &db,
        &ctx(&admin()),
        json!({ "name": "  CPC  ", "address2": "   ", "contact_email": "contact@example.com" }),
    );
    assert_eq!(venue.name, "CPC");
    assert_eq!(venue.address2, None);
    assert_eq!(venue.city.as_deref(), Some("Le Puy"));
    assert_eq!(venue.contact_email.as_deref(), Some("contact@example.com"));
    assert_eq!(venue.map_image, None);
    assert!(venue.floors.is_empty());
    assert_eq!(venue.created_at, "2026-01-15T10:30:00");
    assert_eq!(venue.updated_at, "2026-01-15T10:30:00");
    assert_eq!(venue.id.len(), 36);
}

#[test]
fn create_makes_a_non_admin_creator_the_owner() {
    let db = test_db();
    assert_eq!(
        create(&db, &ctx(&owner()), json!({})).creator_ids,
        vec![owner().id]
    );
    assert!(create(&db, &ctx(&admin()), json!({}))
        .creator_ids
        .is_empty());
    assert_code(
        &err(
            &db,
            &anonymous(),
            "create_venue",
            json!({ "payload": payload(json!({})) }),
        ),
        ErrorCode::Unauthenticated,
    );
}

#[test]
fn create_validates_the_payload() {
    let db = test_db();
    let error = err(
        &db,
        &local(),
        "create_venue",
        json!({ "payload": payload(json!({
        "name": " ", "city": "x".repeat(256), "contact_email": "nope", "map_image": "data:text/plain;base64,AAAA"
    })) }),
    );
    assert_code(&error, ErrorCode::ValidationFailed);
    assert_eq!(
        error.violation_pairs(),
        vec![
            ("name", "validators.name_blank"),
            ("city", "validators.too_long"),
            ("contact_email", "validators.email_invalid"),
            ("map_image", "validators.image_invalid"),
        ]
    );
    // A PNG signature without IHDR: no readable dimensions, none sent by the client (F-29).
    let error = err(
        &db,
        &local(),
        "create_venue",
        json!({ "payload": payload(json!({ "map_image": "data:image/png;base64,iVBORw0KGgo=" })) }),
    );
    assert_eq!(
        error.violation_pairs(),
        vec![("map_image", "validators.map_dimensions_invalid")]
    );
    // The dimensions of a readable header win over the client's ones.
    let venue: Venue = ok(
        &db,
        &local(),
        "create_venue",
        json!({ "payload": payload(json!({ "name": "Header size", "map_image": PNG, "map_width": 800, "map_height": 600 })) }),
    );
    assert_eq!((venue.map_width, venue.map_height), (Some(1), Some(1)));
    assert_code(
        &err(
            &db,
            &local(),
            "create_venue",
            json!({ "payload": payload(json!({ "name": 3 })) }),
        ),
        ErrorCode::InvalidParams,
    );
    assert_code(
        &err(&db, &local(), "create_venue", json!({})),
        ErrorCode::InvalidParams,
    );
}

#[test]
fn map_is_stored_kept_and_removed() {
    let db = test_db();
    let c = local();
    let venue = create(
        &db,
        &c,
        json!({ "map_image": PNG, "map_width": 1, "map_height": 1 }),
    );
    assert_eq!(venue.map_mime_type.as_deref(), Some("image/png"));
    assert_eq!(venue.map_width, Some(1));
    let kept: Venue = ok(
        &db,
        &c,
        "update_venue",
        json!({ "venueId": venue.id, "payload": payload(json!({ "name": "Renamed" })) }),
    );
    assert_eq!(kept.name, "Renamed");
    assert_eq!(kept.map_image.as_deref(), Some(PNG));
    let removed: Venue = ok(
        &db,
        &c,
        "update_venue",
        json!({ "venueId": venue.id, "payload": payload(json!({ "map_image": null })) }),
    );
    assert_eq!(removed.map_image, None);
    assert_eq!(removed.map_mime_type, None);
    let list: Paginated<VenueListItem> = ok(&db, &c, "list_venues", json!({}));
    assert!(!list.items[0].has_map);
}

#[test]
fn get_checks_existence_then_ownership() {
    let db = test_db();
    let venue = create(&db, &ctx(&owner()), json!({}));
    let got: Venue = ok(
        &db,
        &ctx(&owner()),
        "get_venue",
        json!({ "venueId": venue.id }),
    );
    assert_eq!(got, venue);
    let _: Venue = ok(
        &db,
        &ctx(&admin()),
        "get_venue",
        json!({ "venueId": venue.id }),
    );
    assert_code(
        &err(
            &db,
            &ctx(&other()),
            "get_venue",
            json!({ "venueId": venue.id }),
        ),
        ErrorCode::Forbidden,
    );
    assert_code(
        &err(
            &db,
            &ctx(&other()),
            "get_venue",
            json!({ "venueId": "nope" }),
        ),
        ErrorCode::NotFound,
    );
    assert_code(
        &err(&db, &ctx(&other()), "get_venue", json!({})),
        ErrorCode::InvalidParams,
    );
}

#[test]
fn update_checks_ownership_and_validates() {
    let db = test_db();
    let venue = create(&db, &ctx(&owner()), json!({}));
    let params = json!({ "venueId": venue.id, "payload": payload(json!({ "name": "New" })) });
    assert_code(
        &err(&db, &ctx(&other()), "update_venue", params.clone()),
        ErrorCode::Forbidden,
    );
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "update_venue",
            json!({ "venueId": "nope", "payload": payload(json!({})) }),
        ),
        ErrorCode::NotFound,
    );
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "update_venue",
            json!({ "venueId": venue.id, "payload": payload(json!({ "name": "" })) }),
        ),
        ErrorCode::ValidationFailed,
    );
    let updated: Venue = ok(
        &db,
        &Ctx::new(Some(owner()), fixed_now() + chrono::Duration::hours(1)),
        "update_venue",
        params,
    );
    assert_eq!(updated.name, "New");
    assert_eq!(updated.created_at, "2026-01-15T10:30:00");
    assert_eq!(updated.updated_at, "2026-01-15T11:30:00");
    assert_eq!(updated.creator_ids, vec![owner().id]);
}

#[test]
fn list_scopes_sorts_searches_and_paginates() {
    let db = test_db();
    create(
        &db,
        &ctx(&owner()),
        json!({ "name": "Beta", "city": "Paris" }),
    );
    create(
        &db,
        &ctx(&owner()),
        json!({ "name": "alpha", "city": "Lyon" }),
    );
    create(
        &db,
        &ctx(&admin()),
        json!({ "name": "Gamma_1", "city": "Nice" }),
    );
    exec(&db, "INSERT INTO floors (id, name, venue_id) SELECT 'f1', 'RDC', id FROM venues WHERE name = 'Beta'");

    let all: Paginated<VenueListItem> = ok(
        &db,
        &ctx(&admin()),
        "list_venues",
        json!({ "sort": "name", "direction": "asc" }),
    );
    assert_eq!(all.total, 3);
    assert_eq!(
        all.items
            .iter()
            .map(|v| v.name.as_str())
            .collect::<Vec<_>>(),
        vec!["alpha", "Beta", "Gamma_1"]
    );
    assert_eq!(all.items[1].floors_count, 1);

    let mine: Paginated<VenueListItem> = ok(
        &db,
        &ctx(&owner()),
        "list_venues",
        json!({ "sort": "name" , "direction": "desc"}),
    );
    assert_eq!(
        mine.items
            .iter()
            .map(|v| v.name.as_str())
            .collect::<Vec<_>>(),
        vec!["Beta", "alpha"]
    );
    let none: Paginated<VenueListItem> = ok(&db, &ctx(&other()), "list_venues", json!({}));
    assert_eq!(none.total, 0);

    let search: Paginated<VenueListItem> = ok(
        &db,
        &ctx(&admin()),
        "list_venues",
        json!({ "search": " PAR " }),
    );
    assert_eq!(search.items.len(), 1);
    let escaped: Paginated<VenueListItem> = ok(
        &db,
        &ctx(&admin()),
        "list_venues",
        json!({ "search": "a_1" }),
    );
    assert_eq!(
        escaped
            .items
            .iter()
            .map(|v| v.name.as_str())
            .collect::<Vec<_>>(),
        vec!["Gamma_1"]
    );
    let none: Paginated<VenueListItem> =
        ok(&db, &ctx(&admin()), "list_venues", json!({ "search": "%" }));
    assert_eq!(none.total, 0);

    let page: Paginated<VenueListItem> = ok(
        &db,
        &ctx(&admin()),
        "list_venues",
        json!({ "sort": "name", "page": 2, "perPage": 2 }),
    );
    assert_eq!(
        (page.total, page.page, page.per_page, page.items.len()),
        (3, 2, 2, 1)
    );
    assert_code(
        &err(
            &db,
            &ctx(&admin()),
            "list_venues",
            json!({ "sort": "password" }),
        ),
        ErrorCode::InvalidParams,
    );
    assert_code(
        &err(&db, &anonymous(), "list_venues", json!({})),
        ErrorCode::Unauthenticated,
    );
}

#[test]
fn delete_is_admin_only_and_refuses_dependents() {
    let db = test_db();
    let venue = create(&db, &ctx(&owner()), json!({}));
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "delete_venue",
            json!({ "venueId": venue.id }),
        ),
        ErrorCode::Forbidden,
    );
    assert_code(
        &err(
            &db,
            &ctx(&admin()),
            "delete_venue",
            json!({ "venueId": "nope" }),
        ),
        ErrorCode::NotFound,
    );
    exec(
        &db,
        &format!(
            "INSERT INTO floors (id, name, venue_id) VALUES ('f1', 'RDC', '{}')",
            venue.id
        ),
    );
    let error = err(
        &db,
        &ctx(&admin()),
        "delete_venue",
        json!({ "venueId": venue.id }),
    );
    assert_eq!(
        serde_json::to_value(error).unwrap(),
        json!({
            "code": "conflict",
            "message": "errors.delete_has_dependents",
            "blocking": [{ "kind": "floor", "count": 1 }]
        })
    );
    exec(&db, "DELETE FROM floors");
    assert_eq!(
        call(
            &db,
            &ctx(&admin()),
            "delete_venue",
            json!({ "venueId": venue.id })
        )
        .unwrap(),
        Value::Null
    );
    assert_eq!(count(&db, "SELECT COUNT(*) FROM venues"), 0);
}

#[test]
fn copy_venue_copies_the_tree_creators_and_map() {
    let db = test_db();
    let venue = create(
        &db,
        &ctx(&owner()),
        json!({ "map_image": PNG, "map_width": 3, "map_height": 2 }),
    );
    exec(&db, &format!(
        "INSERT INTO floors (id, name, venue_id) VALUES ('f1', 'RDC', '{0}');
         INSERT INTO rooms (id, name, floor_id) VALUES ('r1', 'Hall', 'f1');
         INSERT INTO booths (id, name, max_number_of_participants, available_equipment, room_id) VALUES ('b1', 'Table', 6, '{{\"Chairs\":6}}', 'r1');",
        venue.id
    ));
    assert_code(
        &err(
            &db,
            &ctx(&other()),
            "copy_venue",
            json!({ "venueId": venue.id, "name": "Copy" }),
        ),
        ErrorCode::Forbidden,
    );
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "copy_venue",
            json!({ "venueId": "nope", "name": "Copy" }),
        ),
        ErrorCode::NotFound,
    );
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "copy_venue",
            json!({ "venueId": venue.id, "name": " " }),
        ),
        ErrorCode::ValidationFailed,
    );
    let copy: Venue = ok(
        &db,
        &ctx(&owner()),
        "copy_venue",
        json!({ "venueId": venue.id, "name": "CPC (copie)" }),
    );
    assert_ne!(copy.id, venue.id);
    assert_eq!(copy.name, "CPC (copie)");
    assert_eq!(copy.creator_ids, vec![owner().id]);
    assert_eq!(copy.map_image, venue.map_image);
    assert_eq!(copy.floors.len(), 1);
    assert_ne!(copy.floors[0].id, "f1");
    assert_eq!(count(&db, "SELECT COUNT(*) FROM rooms"), 2);
    assert_eq!(count(&db, "SELECT COUNT(*) FROM booths WHERE available_equipment = '{\"Chairs\":6}' AND max_number_of_participants = 6"), 2);
}
