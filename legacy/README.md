# Conventionist

SvelteKit 3 + Svelte 5 + Bootstrap 5 application (a rewrite of the former Symfony application, still
available in the git history; its behaviour is described in `docs/SPEC.md`). One codebase, four
deliverables:

| Target | What | Backend of `api_call` | Build output |
|---|---|---|---|
| `tauri` | desktop / mobile app (Tauri 2, `src-tauri/`) | Rust commands → SQLite (rusqlite) | `build/` |
| `web` | hosted multi-user web app + HTTP API (one Node process) | `POST /api/commands/{name}` → TS commands → `node:sqlite` | `build-web/` |
| `demo` | public static demo, no server | TS commands in the browser → sql.js (WASM) + IndexedDB, seeded with demo data | `build-demo/` |

Architecture: `.claude/skills/conventionist-architecture/SKILL.md`. Command contract:
`docs/COMMANDS.md`. Shared schema: `database/migrations/*.sql`. Demo data: `database/fixtures/`.

## Requirements

- Node.js ≥ 24 (`node:sqlite`), pnpm ≥ 10.
- Rust + the Tauri 2 prerequisites for the `tauri` target only.

```sh
pnpm install
```

## Running each target

### Web (multi-user server)

```sh
pnpm dev:web                                     # dev server on http://localhost:1420
pnpm build:web                                   # → build-web/
ORIGIN=https://conventionist.example.com DATABASE_PATH=./conventionist.db PORT=3000 pnpm start:web
```

`pnpm start:web` runs `node scripts/serve-web.js` (the adapter-node server of `build-web/` plus
`X-Content-Type-Options: nosniff` on the static files) with `BODY_SIZE_LIMIT=8M` unless you set it
yourself (adapter-node's default, 512K, is too small for 5 MB venue maps: they would fail with
HTTP 413). See [Deployment (web)](#deployment-web) for a production setup.

Environment variables:

| Variable | Default | Purpose |
|---|---|---|
| `ORIGIN` (or `PUBLIC_URL`) | **required** | Public URL of the app (`https://conventionist.example.com`). The links of the verification and password-reset e-mails are built from it, **never** from the request's `Host` header (which can be forged). The server refuses to start without it, except with `NODE_ENV=development` or `test` (fallback `http://localhost:$PORT`). `PUBLIC_URL` wins when both are set; `ORIGIN` also tells adapter-node the request origin. The session cookie is `Secure` when this URL is https. |
| `BODY_SIZE_LIMIT` | `512K` (`8M` with `pnpm start:web`) | Max request body (adapter-node). Use at least `8M` (5 MB images are sent base64 in JSON). |
| `DATABASE_PATH` | `conventionist.db` (cwd) | SQLite file, created and migrated on first request |
| `DATABASE_SEED` | — | `demo`: load `database/fixtures/demo.json` **once**, when the database is created (users `admin`/`admin`, `visitor`/`visitor`, ...). Never use it in production. `reset_demo_data` does not exist on the web target. |
| `MAILER_DSN` | `console://` | `console://` (printed), `null://` (discarded) or a nodemailer URL (`smtp://user:pass@host:587`) |
| `MAILER_SENDER` | `no-reply@conventionist.localhost` | Sender address of the e-mails |
| `RATE_LIMIT_MAX` | `5` | Attempts per client and account per window on `login`, `verify_email` (password prompt of the verification link), `register`, `request_password_reset` and the public forms that create accounts (`submit_activity_to_slot`, `register_attendee`), **logged in or not**; `0` disables the whole limiter. Over the limit: HTTP 429 `too_many_requests`. |
| `RATE_LIMIT_IP_MAX` | `25` | Same commands, per client, all accounts together; `0` disables this per-IP limit only (the per-account limit stays) |
| `RATE_LIMIT_WINDOW` | `60` | Window in seconds |
| `PASSWORD_HASH_CONCURRENCY` | `2` | scrypt hashes computed at the same time (128 MiB each); extra logins/registrations wait |
| `PORT`, `HOST`, `SOCKET_PATH`, `ADDRESS_HEADER`, `XFF_DEPTH`, `PROTOCOL_HEADER`, `HOST_HEADER` | adapter-node defaults | see `@sveltejs/adapter-node` and [Deployment (web)](#deployment-web). Behind a reverse proxy `ADDRESS_HEADER` is required for rate limiting. |

The web target sends a Content-Security-Policy (`vite.config.js`), `Referrer-Policy: no-referrer`,
`X-Content-Type-Options: nosniff` and `X-Frame-Options: DENY` on the pages and the API
(`src/hooks.server.ts`), and `nosniff` on the static files too when started with
`scripts/serve-web.js` (`pnpm start:web`).

The API answers `POST /api/commands/{command}` with a JSON object body (`Content-Type:
application/json` is required), e.g.:

```sh
curl -X POST -H 'Content-Type: application/json' -d '{}' http://localhost:3000/api/commands/current_user
```

Accounts (login, registration with e-mail verification, password reset) are web-only pages
(`docs/COMMANDS.md` §9); `src/hooks.server.ts` resolves the session from the
`conventionist_session` cookie. As in legacy, the verification link asks for the account's password
before confirming the address, and a password reset link (`/password/reset/{token}`) is exchanged
by the server for a 15-minute reset session (HttpOnly `conventionist_reset` cookie, table
`password_reset_sessions`) before redirecting to `/password/reset` without the token (SPEC D-5).
The back office lives under `/fr/admin` and `/en/admin`; old `/admin/...` links redirect there. It is
built with [SvelteAdmin](https://github.com/Orbitale/SvelteAdmin) (`@orbitale/svelte-admin`, Bootstrap
theme; `docs/SVELTEADMIN.md`): `/{locale}/admin/{crud}/{list|new}` and
`/{locale}/admin/{crud}/{view|edit}/{id}` (`/fr/admin/venues/edit/{id}`); the URLs of the earlier
admin (`/fr/admin/venues/{id}/edit`) and the transitional `…/edit?id={id}` ones redirect (308)
there. The package is linked from a local checkout (`link:../SvelteAdmin`, next to this
repository): build it first (`pnpm install && pnpm run prepack` in SvelteAdmin).

### Deployment (web)

One Node process (Node ≥ 24) serves the pages, the static files and the API; it owns one SQLite
file. Checklist:

1. **Build**: `pnpm install --frozen-lockfile && pnpm build:web`. Ship `build-web/`,
   `scripts/serve-web.js`, `package.json`, `pnpm-lock.yaml`, and install the production
   dependencies next to them (`pnpm install --prod --frozen-lockfile`): the built server imports
   some packages (e.g. `nodemailer`) from `node_modules/`.
2. **Public URL**: `ORIGIN=https://conventionist.example.com` (or `PUBLIC_URL`, which wins). It is
   mandatory outside development: the server refuses to start without it. The e-mail links are
   built from it (never from the `Host` header), and the session cookie is `Secure` when it is
   https. Serve the app over https in production.
3. **Body size**: start with `pnpm start:web`, which sets `BODY_SIZE_LIMIT=8M` (venue maps up to
   5 MB travel base64-encoded in JSON). If you start the server another way, set
   `BODY_SIZE_LIMIT=8M` yourself and use `node scripts/serve-web.js` rather than `node build-web`
   so that static files get `X-Content-Type-Options: nosniff` (or set that header on the proxy).
   The reverse proxy must accept bodies of that size too (`client_max_body_size 8m;` in nginx).
4. **Database**: `DATABASE_PATH=/var/lib/conventionist/conventionist.db` on a persistent disk,
   writable by the service user (SQLite also creates `-wal` / `-shm` files next to it: WAL mode).
   It is created and migrated on the first request. Run **one** process per database: the rate
   limiter and the scrypt semaphore live in memory. Never set `DATABASE_SEED=demo` in production.
5. **E-mails**: `MAILER_DSN=smtp://user:password@smtp.example.com:587` (any nodemailer URL;
   `smtps://...:465` for implicit TLS) and `MAILER_SENDER=no-reply@example.com`. The default
   `console://` only prints the e-mails (registration and password reset then cannot work for
   real users); `null://` drops them.
6. **Rate limiting**: defaults are 5 attempts per client and account and 25 per client per
   60 s window, for `login`, `register`, `request_password_reset`, `submit_activity_to_slot` and
   `register_attendee`, whether the caller is logged in or not. Tune with `RATE_LIMIT_MAX`,
   `RATE_LIMIT_IP_MAX`, `RATE_LIMIT_WINDOW`; `0` means "no limit" for either variable
   (`RATE_LIMIT_MAX=0` turns the limiter off entirely). IPv6 clients are counted per /64.
7. **Behind a reverse proxy** (nginx, Caddy, Traefik, a load balancer): without
   `ADDRESS_HEADER`, every request seems to come from the proxy, so all visitors share **one**
   rate-limit budget and 25 bad logins per minute lock everybody out. Configure the proxy to set
   `X-Forwarded-For` and `X-Forwarded-Proto`, then:

   ```sh
   HOST=127.0.0.1 PORT=3000 \
   ADDRESS_HEADER=X-Forwarded-For XFF_DEPTH=1 PROTOCOL_HEADER=X-Forwarded-Proto \
   ORIGIN=https://conventionist.example.com DATABASE_PATH=/var/lib/conventionist/conventionist.db \
   MAILER_DSN=smtp://user:password@smtp.example.com:587 MAILER_SENDER=no-reply@example.com \
   pnpm start:web
   ```

   `XFF_DEPTH` is the number of trusted proxies in front of Node (1 for a single nginx): the
   client address is read that many entries from the **right** of `X-Forwarded-For`, so a forged
   left-most value is ignored. Never set `ADDRESS_HEADER` when Node is reachable directly (clients
   could then choose their IP). The server warns on the console when it listens on loopback or a
   Unix socket without `ADDRESS_HEADER`, when a request carries `X-Forwarded-For` / `Forwarded` /
   `X-Real-IP` while `ADDRESS_HEADER` is unset, and when the configured header is missing from a
   request (such requests share one `unknown` budget). Minimal nginx location:

   ```nginx
   location / {
       proxy_pass http://127.0.0.1:3000;
       proxy_set_header Host $host;
       proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
       proxy_set_header X-Forwarded-Proto $scheme;
       client_max_body_size 8m;
   }
   ```

8. **Memory**: a password hash (scrypt N=2^17, r=8) needs 128 MiB; at most
   `PASSWORD_HASH_CONCURRENCY` (default 2) run at once, so plan about 256 MiB on top of the base
   process (~100 MiB). Raise the variable only with matching memory.
9. **Backups**: back up the SQLite database with SQLite itself, not by copying the file while the
   server runs (the `-wal` file holds recent writes). Either
   `sqlite3 "$DATABASE_PATH" ".backup '/backups/conventionist-$(date +%F).db'"` or
   `sqlite3 "$DATABASE_PATH" "VACUUM INTO '/backups/conventionist-$(date +%F).db'"`, e.g. from a
   daily cron job, then copy the result off the machine. Both are safe while the server is running.
   To restore: stop the server, replace the database file, delete the old `-wal`/`-shm` files,
   start the server. Venue maps are stored in the database, so there are no other files to save.
10. **Process manager**: run it under systemd (or a container) with `Restart=on-failure`; the
    server stops gracefully on SIGTERM (`SHUTDOWN_TIMEOUT`, default 30 s).

### Demo (static, in-browser database)

```sh
pnpm dev:demo                                    # dev server, data in the browser's IndexedDB
pnpm build:demo                                  # → build-demo/, deployable on any static host
```

Every page without a runtime id is **prerendered** to its own HTML file (`/fr.html`,
`/en/admin/venues/list.html`, `/fr/admin/events/new.html`...; list in `vite.config.js`), so a static
host answers these URLs directly; the host should serve `.html` for extension-less URLs (most do).
Pages whose path carries data (`/evenement/{slug}`, `/fr/admin/calendar/{id}`,
`/fr/admin/venues/view/{id}`, `/fr/admin/venues/edit/{id}`, the earlier `/fr/admin/venues/{id}/edit`...), `/` and the old `/admin/...` URLs are served by the SPA
fallback: the host must serve `index.html` for unknown paths. Data is
always loaded in the browser: a page shows its loading state, then the data or an error message.
The first visit creates the database from the migrations and loads the demo fixtures;
`reset_demo_data` restores them.

Rendering (all targets, `src/routes/+layout.ts`): SSR is on; the static targets (demo, tauri)
prerender at build time, the web target renders each page on request (so the hooks' security headers
and CSP nonce apply). Code must not read browser APIs or `url.search` while rendering (use
`#lib/url.ts` and `onMount` / effects); the account pages are web-only and not prerendered.

### Tauri (desktop / mobile)

Prerequisites (desktop, Debian/Ubuntu): Rust (stable, `rustup`) and the WebKitGTK stack:

```sh
sudo apt install libwebkit2gtk-4.1-dev libgtk-3-dev libsoup-3.0-dev librsvg2-dev \
  build-essential curl wget file libssl-dev libayatana-appindicator3-dev
```

(other systems: https://v2.tauri.app/start/prerequisites/). Then:

```sh
pnpm build:tauri                                 # front-end only → build/
pnpm tauri dev                                   # desktop app with hot reload
pnpm tauri build                                 # release binary + installers (src-tauri/target/release/bundle/)
```

`pnpm dev` (no target) runs the `tauri` front-end on port 1420, which is what `tauri dev` expects.
The app runs as the built-in local administrator (no login); `reset_demo_data` restores the demo
data.

**Android**: install Android Studio (SDK, platform tools, NDK) and a JDK 17+, then:

```sh
export JAVA_HOME=/path/to/jdk-17
export ANDROID_HOME="$HOME/Android/Sdk"
export NDK_HOME="$ANDROID_HOME/ndk/<version>"
rustup target add aarch64-linux-android armv7-linux-androideabi i686-linux-android x86_64-linux-android
pnpm tauri android init                          # once, generates src-tauri/gen/android
pnpm tauri android dev                           # emulator or USB device
pnpm tauri android build --apk                   # APK(s) under src-tauri/gen/android/app/build/outputs/
```

**iOS** needs macOS with Xcode (and CocoaPods): `rustup target add aarch64-apple-ios
aarch64-apple-ios-sim x86_64-apple-ios`, then `pnpm tauri ios init`, `pnpm tauri ios dev`,
`pnpm tauri ios build`. It cannot be built on Linux.

Rust checks: `cd src-tauri && cargo test && cargo clippy --all-targets -- -D warnings` work without
the system libraries; `cargo clippy --features app -- -D warnings` (the Tauri shell itself) needs
the WebKitGTK packages above.

## Quality

```sh
pnpm check        # svelte-check, 0 errors / 0 warnings
pnpm lint         # prettier --check
pnpm format       # prettier --write
pnpm test         # vitest: unit (node) + component (jsdom) projects
pnpm test:watch
```

Backend command tests run every scenario on both TS drivers (node:sqlite and sql.js); the
permission matrix `tests/contract/permissions.json` is shared with the Rust tests.

## Where things are

```
database/migrations/0001-init.sql      shared SQLite schema (append-only)
database/fixtures/demo.json            demo data (format: database/fixtures/README.md)
translations/{en,fr}.json              all UI/e-mail messages, one JSON per language (#translations/*), shared by
                                       the UI and the web server; the TS and Rust backends only send their keys
src/lib/api.ts                         api_call dispatcher + ApiError
src/lib/types.ts                       shared types (mirror of src-tauri/src/entities/*.rs and models.rs)
src-tauri/src/commands/<command>.rs    Rust: one #[tauri::command] per file (access + input checks, entity call)
src-tauri/src/entities/<entity>.rs     Rust: entity types and their raw SQL (rusqlite)
src/lib/backend/                       TS backend: driver, migrations, errors, permissions, commands
src/lib/backend/browser/               demo backend (sql.js + IndexedDB)
src/lib/server/                        web-only code (node:sqlite driver, sessions, passwords)
src/routes/api/commands/[command]/     HTTP API
src/lib/server/config.ts               web runtime configuration (public origin, cookies, startup check)
src/lib/server/rate-limit.ts           in-memory rate limiter of the HTTP API (client-address.ts: client IP)
scripts/serve-web.js                   production entry of the web target (pnpm start:web)
src/lib/components/crud/               Breadcrumb (calendar and crud pages)
src/lib/components/fields/             form fields with violation display
src/lib/components/Modal.svelte        Bootstrap modal (stacking + focus trap, src/lib/modal-stack.ts)
src/lib/components/ConfirmModal.svelte confirm() dialog (src/lib/confirm.svelte.ts); Toasts.svelte
src/lib/components/public/             public site pages (event, submission, registration)
src/lib/components/auth/               login, registration, password reset (web only)
src/lib/components/calendar/           back-office calendar (@event-calendar)
src/lib/admin/                         back office: SvelteAdmin dashboard (dashboard.ts), one CrudDefinition
                                       per resource (cruds/*.ts) calling api_call, custom fields (fields.ts)
src/lib/components/admin/              dashboard home, view page with actions, Conventionist field widgets
src/routes/[locale=locale]/admin/      backoffice, /{fr|en}/admin/[crud]/[operation=operation]/[[id]] (ADM-001); src/routes/admin/ redirects old URLs
src/lib/i18n/                          i18n store (messages: translations/*.json)
```

To add a domain, copy the **venue** pattern: `src/lib/backend/commands/venues.ts` (+ its test),
register it in `src/lib/backend/commands/index.ts`, document it in `docs/COMMANDS.md`, port it to
Rust (`src-tauri/src/entities/venues.rs` + one `src-tauri/src/commands/<command>.rs` per command,
listed in `generate_handler!` of `src-tauri/src/lib.rs` and in `src-tauri/src/dispatch.rs`), then
a `CrudDefinition` in `src/lib/admin/cruds/` (see `venues.ts`: fields, provider/processor through
`createProvider`/`createProcessor` of `src/lib/admin/crud-api.ts`), registered in `createCruds` of
`src/lib/admin/dashboard.ts` and `ADMIN_CRUDS` of `src/lib/admin/paths.ts` (links through
`$adminUrls`), and flip `available: true` in `src/lib/admin/nav.ts`.

`docs/ENDPOINTS.md` maps every command to its Rust/Tauri endpoint (`src-tauri/src/commands/<command>.rs`),
HTTP API endpoint and local DB (demo) endpoint, with its access, parameters and result type. It is
generated: run `node scripts/endpoints-doc.mjs` after changing a command, and
`node scripts/endpoints-doc.mjs --check` to fail on drift (missing command, different access, stale
file).
