# Conventionist Tauri app (`src-tauri/`)

Rust implementation of the command contract (`../docs/COMMANDS.md`) over the shared SQLite schema,
plus the Tauri 2 shell. See `../README.md` for the commands to run.

- Without the `app` Cargo feature the crate is the pure backend (`cargo test`, `cargo clippy` work
  without WebKitGTK). `tauri.conf.json` enables `app` for `tauri dev|build|android|ios`; check the
  shell with `cargo clippy --all-targets --features app -- -D warnings` (needs `../build/`, so run
  `pnpm build:tauri` first).
- `src/commands/<command>.rs`: **one file per command**, one short function named like the
  command, which is the `#[tauri::command]` itself (feature `app`) and a plain function in tests.
  It always does the same three things:

  ```rust
  #[cfg_attr(feature = "app", tauri::command(async))]
  pub fn get_venue(db: Db<'_>, venue_id: String) -> AppResult<Venue> {
      let ctx = db.context();
      ctx.user()?; // 1. access (`ctx.admin()?` for admin, nothing for public) and input checks
      let conn = db.lock()?;
      venues::find_visible(&conn, &ctx, &venue_id) // 2. the entity runs the SQL, 3. return it
  }
  ```

  Parameters are the contract ones (camelCase in JSON). `payload` objects are a raw
  `serde_json::Value`, validated field by field by `entities::<entity>::<Entity>Input::from_payload`
  (`args::Args`, same `invalid_params` / `validation_failed` messages as the TS backend); `list_*`
  commands take `page`, `perPage`, `sort`, `direction`, `search` and their filters, checked by
  `list::ListQuery::new`. Every command is listed in `generate_handler!` (`src/lib.rs`). Commands
  are `async` (they run on Tauri's async runtime, never on the UI thread). A wrongly typed argument
  is refused by Tauri with a string error, which `api_call` maps to `invalid_params`.
- `src/entities/<entity>.rs`: the entity's serialisable struct(s) (the TS types of
  `src/lib/types.ts`), its row mapping and plain functions over a `&rusqlite::Connection` with
  readable literal SQL (`list`, `find`, `find_granted`, `create`, `update`, `delete`, `options`...).
  Domain rules that need the database live there: permissions on a loaded row
  (`permissions.rs`), dependents blocking a delete, nested floors/rooms/booths, scheduling
  conflicts. Optional filters are static SQL (`?2 IS NULL OR e.venue_id = ?2`); the owner scope of
  non-admins is `?1 IS NULL OR EXISTS (... c.user_id = ?1)`; text search is the SQL function
  `search_match(search, col1, col2...)` (`search.rs`, same folding as the TS backend).
- `src/db.rs`: `DbState` (the connection behind a mutex, and the **session**: user, mode, clock) and
  `Db<'a>` = `tauri::State<'a, DbState>` in the app, `&'a DbState` in tests. `db.context()` gives
  the `Ctx` of the call (current user, `now`, mode). The session defaults to the local
  administrator; `DbState::set_session` replaces it (tests, and a future `login` command).
- `src/dispatch.rs` (tests only): name-based dispatcher (`dispatch::execute(db, name, params_json)`)
  used by the unit tests (`src/tests/`) and the shared contract scenarios (`tests/contract.rs`):
  target filter, access gate, then the top-level parameters read with `Args` (same
  `invalid_params` messages as the TS backend), then the command function. A unit test checks that
  every file of `src/commands/` defines its command, is in `generate_handler!` and is dispatched.
- `clippy.toml`: `too-many-arguments-threshold = 10`, for the flat parameters of the `list_*`
  commands.

## Content Security Policy

`tauri.conf.json` → `app.security.csp`:

| Directive | Value | Why |
|---|---|---|
| `default-src` | `'self'` | Only the bundled front-end (`tauri://localhost`, `http://tauri.localhost` on Windows/Android). |
| `script-src` | `'self'` | SvelteKit's static output has two inline scripts in `build/index.html` (the theme bootstrap of `src/app.html` and the SvelteKit start script). At build time `tauri::generate_context!` hashes every inline `<script>` of the HTML assets and appends `'sha256-…'` to `script-src` (`tauri-codegen` `inject_script_hashes`, applied at runtime by `tauri::manager::set_csp`), so they keep running when `src/app.html` changes, without any manual hash. Tauri's IPC initialisation scripts are injected by the webview, not through the page, and are not affected. No `'unsafe-inline'`, no `'unsafe-eval'` (nothing in the bundle uses `eval`/`new Function`). |
| `style-src` | `'self' 'unsafe-inline'` | Style **attributes** are used by SvelteKit (`<div style="display: contents">`), `@event-calendar/core`, Svelte `style:` directives and Bootstrap/Popper. Attributes cannot be allowed by hash without `'unsafe-hashes'` on every value, so `'unsafe-inline'` is needed. |
| `img-src` | `'self' data:` | Venue/floor maps are stored as data URLs (D-2); Bootstrap's CSS uses `data:image/svg+xml` icons. |
| `font-src` | `'self'` | Font Awesome woff2 files are bundled. |
| `connect-src` | `'self' ipc: http://ipc.localhost` | Tauri 2 IPC (`invoke`) goes through the `ipc:` custom protocol (`http://ipc.localhost` on Windows/Android). No remote server is ever contacted. |
| `object-src`, `frame-src` | `'none'` | No plugins, no frames. |
| `base-uri`, `form-action` | `'self'` | Prevent `<base>` hijacking and form posts elsewhere. |

`dangerousDisableAssetCspModification: ["style-src"]`: Tauri adds a nonce to `style-src` as soon as
an HTML asset contains a `<style>` element, and browsers **ignore `'unsafe-inline'` when a nonce or
hash is present**, which would silently break every style attribute above. Disabling Tauri's
modification for `style-src` only keeps the policy exactly as written; `script-src` keeps its
automatic hashes and nonces.

In development (`tauri dev`) the desktop webview loads `http://localhost:1420` directly (Vite, with
HMR), and mobile dev proxies the dev server: in Tauri 2.13 neither path injects a CSP (checked in
`tauri::protocol::tauri` / `tauri-codegen`: the policy is only attached to embedded assets, and
`tauri dev` embeds none). `app.security.devCsp` is still set, as a guard in case a future Tauri version applies it
to dev pages: same policy as `csp`, plus `'unsafe-inline'` scripts (the
inline scripts of the dev HTML are not hashed when no asset is embedded) and the Vite dev server and
HMR websocket in `connect-src` (`http://localhost:1420`, `ws://localhost:1420`, `ws://localhost:1421`).
Check the production policy on a release or `--debug` build (the devtools of a debug build show any
violation).
