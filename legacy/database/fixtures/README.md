# Demo / seed data

`demo.json` is the port of the legacy `src/DataFixtures/*Fixture.php` (same UUIDs, same names, same
relations). It is loaded, identically, by:

- the **demo** target (browser, sql.js) on first run and by the `reset_demo_data` command
  (`src/lib/backend/fixtures.ts`, imported as JSON);
- the **web** target when the database is created with `DATABASE_SEED=demo`
  (`src/lib/server/db/index.ts`), or at any time by an admin with `reset_demo_data`;
- the **Rust** backend's `load_demo_data` command (`include_str!("../../database/fixtures/demo.json")`).

## Format

```jsonc
{
	"$comment": "free text, ignored",
	"version": 1,
	"tables": [
		{ "table": "users", "rows": [ { "id": "…", "username": "admin", "roles": ["ROLE_ADMIN"], … } ] },
		{ "table": "venues", "rows": [ … ] },
		…
	]
}
```

- `tables` is **ordered**: insert the tables in this order (parents before children), inside one
  transaction. To wipe, delete in the reverse order.
- Each row is a map **column name → value**, using the exact column names of
  `database/migrations/*.sql`. Columns that are absent take their SQL `DEFAULT`.
- Value conversion (the same in every seeder):
  - `string` / `number` / `null` → bound as is;
  - `boolean` → `1` / `0`;
  - `array` / `object` → `JSON.stringify(value)` (JSON columns: `roles`, `*_equipment`);
  - date placeholders, resolved at seeding time with the **local** clock:
    - `"$now"` → current datetime `YYYY-MM-DD HH:MM:SS`;
    - `"$today+Nd HH:MM:SS"` / `"$today-Nd HH:MM:SS"` → today's date plus/minus `N` days, at the
      given time (legacy fixtures use `new DateTimeImmutable('+100 days')->setTime(8, 0)`), e.g.
      `"$today+100d 08:00:00"`. This keeps the demo events always in the future.
- Many-to-many "creators" are plain rows of the join tables (`venue_creators`, `event_creators`,
  `activity_creators`).

## Users

| username      | password      | roles        | e-mail confirmed |
| ------------- | ------------- | ------------ | ---------------- |
| `admin`       | `admin`       | `ROLE_ADMIN` | yes              |
| `ash`         | `ash`         | —            | yes              |
| `visitor`     | `visitor`     | —            | yes              |
| `unvalidated` | `unvalidated` | —            | **no**           |

The `password` column already holds **scrypt hashes** (`scrypt$N$r$p$<salt b64>$<hash b64>`, see
`src/lib/server/auth/password.ts`): seeders copy them verbatim, they never hash anything. Only the
web target verifies passwords; Rust and the demo never need to.

## Volunteers (docs/VOLUNTEERS.md, migration 0004)

Not in the legacy data: added for the volunteer module and its contract scenarios
(`tests/contract/scenarios/volunteers.json`), on the event **TDC** (owned by `ash`), which has
`allow_volunteer_registration: true` (every other event keeps the default `false`). TDC runs from
`$today+100d 08:00` to `$today+101d 20:00`. Ids follow a readable pattern (`N` = 1, 2, …):

| Table | Ids | Content |
| --- | --- | --- |
| `volunteer_teams` | `7ea30000-0000-4000-8000-00000000000N` | 1 Accueil (lead: `visitor`), 2 Ludothèque, 3 Animation, 4 Buvette, 5 Montage |
| `volunteer_posts` | `9057f000-0000-4000-8000-00000000000N` | 1 Billetterie, 2 Vestiaire (Accueil); 3 Prêt de jeux; 4 Régie de la scène (booth "Participants scène"), 7 Initiation au jeu de rôle (Animation); 5 Buvette; 6 Montage des tables |
| `volunteer_shifts` | `5f1f7000-0000-4000-8000-00000000000N` | 9 shifts; 7 = set-up the day before (`+99d` 14:00–18:00); 5 is attached to the Concert time slot and closed; 6 (Buvette) is full with a waiting list; 8 is closed |
| `volunteers` | `b0100000-0000-4000-8000-0000000000NN` | 01 `visitor` (accepted, checked in and out on shift 1), 02 `unvalidated` (pending, available on day 1), 03–10 without account: accepted, pending (09, no e-mail), rejected (06), withdrawn (07); 10 is accepted but unassigned |
| `volunteer_assignments` | `a5510000-0000-4000-8000-00000000000N` | 8 assignments: 7 confirmed (one checked in only, one no-show) and 1 waitlisted |

Consequence for the other scenarios: deleting TDC is now blocked by
`[time_slot 11, volunteer_team 5, volunteer 10]`; the booth "Participants scène" and the Concert
time slot are blocked by the volunteer post / shift that use them.

## Deviations from the legacy fixtures

- **OQ-032 (decision D-3)**: the legacy time slots violated BR-007 (01:00–07:30 while TDC starts
  at 08:00) and BR-008 (two slots on the "Public" booth at the same time). Every time slot was shifted
  by **+8 hours** (TDC slots now run from 09:00 to 20:00, inside the event), and the open slot
  `e466073c-…` (booth "Public") now runs 15:00–19:00 instead of overlapping the Concert slot
  (11:00–15:00, same booth), so that the fixtures pass the time-slot validation. The public view of `tdc` still shows 8 cards; the 4th
  is now "Visitor activity 12:00 - 13:00" and the 6th "Concert 11:00 - 15:00".

## Changing the data

Edit `demo.json` by hand. To hash a new password:

```sh
node -e "import('./src/lib/server/auth/password.ts').then(async m => console.log(await m.hashPassword('secret')))"
```

The fixture test (`src/lib/backend/fixtures.test.ts`) loads this file on a fresh database and
checks every foreign key, so a broken reference fails `pnpm test`.
