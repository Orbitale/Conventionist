use serde_json::{json, Value};

use crate::error::ErrorCode;
use crate::models::DeleteManyResult;
use crate::tests::support::*;

const TDC: &str = "322c94a8-ab40-41c6-b272-d605d03e068f";
const CUSTOM_VENUE: &str = "5bf81d94-dcec-49cb-a1d4-485b05d0c2d7";

fn demo() -> crate::db::DbState {
    let db = test_db();
    call(&db, &local(), "reset_demo_data", json!({})).unwrap();
    db
}

fn insert_event(db: &crate::db::DbState, id: &str) {
    exec(
        db,
        &format!(
            "INSERT INTO events (id, slug, name, description, venue_id, starts_at, ends_at, locale, created_at, updated_at)
             VALUES ('{id}', 'e-{id}', 'E {id}', '', '{CUSTOM_VENUE}', '2026-05-01 08:00:00', '2026-05-02 08:00:00', 'fr', '{FIXED_NOW}', '{FIXED_NOW}')"
        ),
    );
}

#[test]
fn deletes_each_id_and_reports_the_refused_ones() {
    let db = demo();
    insert_event(&db, "a");
    insert_event(&db, "b");
    let result: DeleteManyResult = ok(
        &db,
        &ctx(&admin()),
        "delete_many",
        json!({ "entity": "event", "ids": ["a", TDC, "nope", "a", "b"] }),
    );
    assert_eq!(result.deleted, vec!["a", "b"]);
    let refused: Vec<_> = result
        .refused
        .iter()
        .map(|r| (r.id.as_str(), r.code.as_str(), r.message.as_str()))
        .collect();
    assert_eq!(
        refused,
        vec![
            (TDC, "conflict", "errors.delete_has_dependents"),
            ("nope", "not_found", "errors.not_found"),
        ]
    );
    assert_eq!(
        count(&db, "SELECT COUNT(*) FROM events WHERE id IN ('a', 'b')"),
        0
    );
    assert_eq!(
        count(
            &db,
            &format!("SELECT COUNT(*) FROM events WHERE id = '{TDC}'")
        ),
        1
    );
}

#[test]
fn result_has_exactly_the_contract_keys() {
    let db = demo();
    let value = call(
        &db,
        &ctx(&admin()),
        "delete_many",
        json!({ "entity": "time_slot", "ids": ["nope"] }),
    )
    .unwrap();
    assert_eq!(
        value,
        json!({ "deleted": [], "refused": [{ "id": "nope", "code": "not_found", "message": "errors.not_found", "blocking": [] }] })
    );
}

#[test]
fn every_entity_is_routed_to_its_single_delete() {
    let db = demo();
    for entity in [
        "venue",
        "floor",
        "room",
        "booth",
        "event",
        "time_slot",
        "activity",
    ] {
        let result: DeleteManyResult = ok(
            &db,
            &ctx(&admin()),
            "delete_many",
            json!({ "entity": entity, "ids": ["missing"] }),
        );
        assert!(result.deleted.is_empty(), "{entity}");
        assert_eq!(result.refused[0].code, "not_found", "{entity}");
    }
}

#[test]
fn is_admin_only_and_validates_its_parameters() {
    let db = demo();
    assert_code(
        &err(
            &db,
            &ctx(&owner()),
            "delete_many",
            json!({ "entity": "event", "ids": [TDC] }),
        ),
        ErrorCode::Forbidden,
    );
    assert_code(
        &err(
            &db,
            &anonymous(),
            "delete_many",
            json!({ "entity": "event", "ids": [TDC] }),
        ),
        ErrorCode::Unauthenticated,
    );
    let too_many: Vec<Value> = (0..101).map(|i| json!(format!("id-{i}"))).collect();
    let hundred_dupes: Vec<Value> = (0..150).map(|i| json!(format!("id-{}", i % 100))).collect();
    for (params, message) in [
        (
            json!({ "entity": "user", "ids": ["x"] }),
            "Invalid argument `entity`: expected one of venue, floor, room, booth, event, time_slot, activity",
        ),
        (
            json!({ "entity": "scheduled_activity", "ids": ["x"] }),
            "Invalid argument `entity`: expected one of venue, floor, room, booth, event, time_slot, activity",
        ),
        (
            json!({ "ids": ["x"] }),
            "Invalid argument `entity`: expected one of venue, floor, room, booth, event, time_slot, activity",
        ),
        (
            json!({ "entity": "event", "ids": "x" }),
            "Invalid argument `ids`: expected an array of strings",
        ),
        (
            json!({ "entity": "event", "ids": [1] }),
            "Invalid argument `ids`: expected an array of strings",
        ),
        (
            json!({ "entity": "event", "ids": [] }),
            "Invalid argument `ids`: expected 1 to 100 identifiers",
        ),
        (
            json!({ "entity": "event", "ids": too_many }),
            "Invalid argument `ids`: expected 1 to 100 identifiers",
        ),
    ] {
        let e = err(&db, &ctx(&admin()), "delete_many", params);
        assert_code(&e, ErrorCode::InvalidParams);
        assert_eq!(e.message, message);
    }
    // 100 distinct ids after de-duplication are accepted.
    let result: DeleteManyResult = ok(
        &db,
        &ctx(&admin()),
        "delete_many",
        json!({ "entity": "event", "ids": hundred_dupes }),
    );
    assert_eq!(result.refused.len(), 100);
}
