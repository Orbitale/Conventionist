# Contract scenarios

Shared, backend-agnostic scenarios: the **same JSON files** run against

- the TS commands on both SQL drivers (`node:sqlite`, `sql.js`): `contract.test.ts` (Vitest, project
  `unit`, `pnpm test`);
- the Rust commands (`src-tauri/src/commands/*.rs`) through the name-based test dispatcher
  `conventionist_lib::dispatch::execute` (target filter, access gate, typed parameters, then the
  command function), each step running as the session of the database (`DbState::set_session`:
  user, mode, fixed clock):
  `src-tauri/tests/contract.rs` (`cargo test`).

`permissions.json` is the separate permission matrix (`permissions.test.ts` / `permissions.rs`).

## Files

- `scenarios/*.json`: `{ "$comment"?, "scenarios": Scenario[] }`.
- `known-failures.json`: `{ "ts": { name: reason }, "rust": { name: reason } }`. A listed scenario
  **must** fail on that backend (documented bug or drift, with file:line and owner); the runner
  fails as soon as it passes, so remove the entry when the bug is fixed.
- `matcher.ts` / `runner.ts`: TS engine. `src-tauri/tests/contract.rs` is its Rust port: keep both in
  sync.

## Scenario

```jsonc
{
	"name": "unique name (used by known-failures.json)",
	"rules": ["BR-007", "OQ-012"], // SPEC ids, required
	"fixtures": "demo", // default: database/fixtures/demo.json; "users": only the users table
	"user": "admin", // default user of the steps
	"targets": ["ts"], // optional: restrict to "ts" and/or "rust" (default: both)
	"note": "free text",
	"steps": [
		{
			"name": "slot", // optional: stores the result for "$ref:slot.id"
			"user": "visitor", // admin | ash | visitor | unvalidated (fixture users), local, anonymous
			"command": "create_time_slot",
			"params": { "payload": { "event_id": "…" } },
			"expect": { "ok": true, "match": { "id": "$id" } }
			// or: "expect": { "error": "validation_failed", "match": { "violations": [...] } }
		}
	]
}
```

- Clock: `2026-01-15 10:30:00` (`$today+100d` of the fixtures = 2026-04-25).
- Mode: steps of the `local` user run in `tauri` mode (built-in local admin, D-4); every other user
  runs in `web` mode. The Rust backend has no web mode: scenarios about web-only behaviour are
  `"targets": ["ts"]`.
- A fresh database per scenario (fixtures loaded with the fixed clock).

## Patterns (`expect.match`)

| Pattern | Meaning |
|---|---|
| object | every listed key matches (extra keys ignored) |
| array | same length, element-wise |
| `{ "$length": n }` | array/string length |
| `{ "$keys": [...] }` | exact set of keys (shape drift) |
| `{ "$includes": [p...] }` | each pattern matches at least one item (items may be shared) |
| `{ "$unordered": [p...] }` | same length, one-to-one match in any order |
| `{ "$excludes": [p...] }` | no item matches |
| `"$any"`, `"$absent"`, `"$null"`, `"$id"`, `"$datetime"` | present / absent / null / UUID / `YYYY-MM-DDTHH:mm:ss` |
| `"$ref:step.path"` | equal to a value of an earlier named step (`$ref:copy.floors.0.id`) |

Parameter generators: `"$ref:..."`, `{ "$repeat": ["a", 256] }`,
`{ "$dataUrl": { "mime": "image/png", "bytes": 64, "width"?: 300, "height"?: 200 } }`.
