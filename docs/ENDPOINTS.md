# Points d'accès : Rust (Tauri) · API HTTP · base locale

> **Archive.** Ce document décrit une version de Conventionist dont le code a été supprimé du dépôt
> (dernier état : commit `bef2e56`). Il ne décrit pas l'application actuelle : voir
> `docs/FUNCTIONAL-SPECS.md`, `docs/ARCHITECTURE.md` et `docs/API-CONTRACT.md`.

> Généré par `node scripts/endpoints-doc.mjs` : ne pas éditer à la main. Avec `--check`, le
> script échoue si ce fichier n'est plus à jour ou si TS et Rust divergent (commande absente,
> accès différent).

Chaque commande de `docs/COMMANDS.md` existe sous trois formes, toutes appelées par
`api_call(commande, params)` (`src/lib/api.ts`) :

- **Rust / Tauri** : la `#[tauri::command]` du fichier `src-tauri/src/commands/<commande>.rs`,
  qui appelle les fonctions SQL de `src-tauri/src/entities/` (SQLite natif).
- **API HTTP** : `POST /api/commands/<commande>`, qui exécute la fonction du registre TS
  (`node:sqlite`).
- **Base locale** : la démo exécute **la même** fonction TS dans le navigateur (sql.js + IndexedDB).

L'API HTTP et la base locale partagent donc le même code ; Rust le réimplémente, et les scénarios
`tests/contract/scenarios/*.json` vérifient que les deux se comportent de la même façon.

Un « — » est volontaire : l'authentification et les comptes n'existent que sur le web
(`src/lib/server/commands/`), et `reset_demo_data` que sur les cibles locales.

| Commande | Accès | Paramètres | Résultat | Rust / Tauri | API HTTP | Base locale |
|---|---|---|---|---|---|---|
| **Système et tableau de bord** | | | | | | |
| `current_user` | public | — | `Option<CurrentUser>` | [`current_user.rs:8`](../src-tauri/src/commands/current_user.rs#L8) | [`system.ts:8`](../src/lib/backend/commands/system.ts#L8) | [`system.ts:8`](../src/lib/backend/commands/system.ts#L8) |
| `reset_demo_data` | admin | — | `()` | [`reset_demo_data.rs:8`](../src-tauri/src/commands/reset_demo_data.rs#L8) | — | [`system.ts:17`](../src/lib/backend/commands/system.ts#L17) |
| `get_dashboard` | user | — | `DashboardData` | [`get_dashboard.rs:7`](../src-tauri/src/commands/get_dashboard.rs#L7) | [`dashboard.ts:13`](../src/lib/backend/commands/dashboard.ts#L13) | [`dashboard.ts:13`](../src/lib/backend/commands/dashboard.ts#L13) |
| **Lieux** | | | | | | |
| `list_venues` | user | `page`, `perPage`, `sort`, `direction`, `search` | `Paginated<VenueListItem>` | [`list_venues.rs:9`](../src-tauri/src/commands/list_venues.rs#L9) | [`venues.ts:179`](../src/lib/backend/commands/venues.ts#L179) | [`venues.ts:179`](../src/lib/backend/commands/venues.ts#L179) |
| `get_venue` | user | `venueId` | `Venue` | [`get_venue.rs:7`](../src-tauri/src/commands/get_venue.rs#L7) | [`venues.ts:227`](../src/lib/backend/commands/venues.ts#L227) | [`venues.ts:227`](../src/lib/backend/commands/venues.ts#L227) |
| `create_venue` | user | `payload` | `LayoutSaveResult<Venue>` | [`create_venue.rs:11`](../src-tauri/src/commands/create_venue.rs#L11) | [`venues.ts:234`](../src/lib/backend/commands/venues.ts#L234) | [`venues.ts:234`](../src/lib/backend/commands/venues.ts#L234) |
| `update_venue` | user | `venueId`, `payload` | `LayoutSaveResult<Venue>` | [`update_venue.rs:10`](../src-tauri/src/commands/update_venue.rs#L10) | [`venues.ts:279`](../src/lib/backend/commands/venues.ts#L279) | [`venues.ts:279`](../src/lib/backend/commands/venues.ts#L279) |
| `delete_venue` | admin | `venueId` | `()` | [`delete_venue.rs:7`](../src-tauri/src/commands/delete_venue.rs#L7) | [`venues.ts:319`](../src/lib/backend/commands/venues.ts#L319) | [`venues.ts:319`](../src/lib/backend/commands/venues.ts#L319) |
| `copy_venue` | user | `venueId`, `name` | `Venue` | [`copy_venue.rs:7`](../src-tauri/src/commands/copy_venue.rs#L7) | [`venues.ts:351`](../src/lib/backend/commands/venues.ts#L351) | [`venues.ts:351`](../src/lib/backend/commands/venues.ts#L351) |
| **Étages** | | | | | | |
| `list_floors` | user | `page`, `perPage`, `sort`, `direction`, `search`, `venueId` | `Paginated<Floor>` | [`list_floors.rs:10`](../src-tauri/src/commands/list_floors.rs#L10) | [`floors.ts:87`](../src/lib/backend/commands/floors.ts#L87) | [`floors.ts:87`](../src/lib/backend/commands/floors.ts#L87) |
| `get_floor` | user | `floorId` | `Floor` | [`get_floor.rs:8`](../src-tauri/src/commands/get_floor.rs#L8) | [`floors.ts:134`](../src/lib/backend/commands/floors.ts#L134) | [`floors.ts:134`](../src/lib/backend/commands/floors.ts#L134) |
| `create_floor` | user | `payload` | `LayoutSaveResult<Floor>` | [`create_floor.rs:10`](../src-tauri/src/commands/create_floor.rs#L10) | [`floors.ts:151`](../src/lib/backend/commands/floors.ts#L151) | [`floors.ts:151`](../src/lib/backend/commands/floors.ts#L151) |
| `update_floor` | user | `floorId`, `payload` | `LayoutSaveResult<Floor>` | [`update_floor.rs:11`](../src-tauri/src/commands/update_floor.rs#L11) | [`floors.ts:175`](../src/lib/backend/commands/floors.ts#L175) | [`floors.ts:175`](../src/lib/backend/commands/floors.ts#L175) |
| `delete_floor` | admin | `floorId` | `()` | [`delete_floor.rs:7`](../src-tauri/src/commands/delete_floor.rs#L7) | [`floors.ts:199`](../src/lib/backend/commands/floors.ts#L199) | [`floors.ts:199`](../src/lib/backend/commands/floors.ts#L199) |
| **Salles** | | | | | | |
| `list_rooms` | user | `page`, `perPage`, `sort`, `direction`, `search`, `floorId`, `venueId` | `Paginated<Room>` | [`list_rooms.rs:10`](../src-tauri/src/commands/list_rooms.rs#L10) | [`rooms.ts:62`](../src/lib/backend/commands/rooms.ts#L62) | [`rooms.ts:62`](../src/lib/backend/commands/rooms.ts#L62) |
| `get_room` | user | `roomId` | `Room` | [`get_room.rs:8`](../src-tauri/src/commands/get_room.rs#L8) | [`rooms.ts:114`](../src/lib/backend/commands/rooms.ts#L114) | [`rooms.ts:114`](../src/lib/backend/commands/rooms.ts#L114) |
| `create_room` | user | `payload` | `LayoutSaveResult<Room>` | [`create_room.rs:10`](../src-tauri/src/commands/create_room.rs#L10) | [`rooms.ts:131`](../src/lib/backend/commands/rooms.ts#L131) | [`rooms.ts:131`](../src/lib/backend/commands/rooms.ts#L131) |
| `update_room` | user | `roomId`, `payload` | `LayoutSaveResult<Room>` | [`update_room.rs:11`](../src-tauri/src/commands/update_room.rs#L11) | [`rooms.ts:155`](../src/lib/backend/commands/rooms.ts#L155) | [`rooms.ts:155`](../src/lib/backend/commands/rooms.ts#L155) |
| `delete_room` | admin | `roomId` | `()` | [`delete_room.rs:7`](../src-tauri/src/commands/delete_room.rs#L7) | [`rooms.ts:179`](../src/lib/backend/commands/rooms.ts#L179) | [`rooms.ts:179`](../src/lib/backend/commands/rooms.ts#L179) |
| **Stands** | | | | | | |
| `list_booths` | user | `page`, `perPage`, `sort`, `direction`, `search`, `roomId`, `floorId`, `venueId` | `Paginated<Booth>` | [`list_booths.rs:11`](../src-tauri/src/commands/list_booths.rs#L11) | [`booths.ts:65`](../src/lib/backend/commands/booths.ts#L65) | [`booths.ts:65`](../src/lib/backend/commands/booths.ts#L65) |
| `get_booth` | user | `boothId` | `Booth` | [`get_booth.rs:8`](../src-tauri/src/commands/get_booth.rs#L8) | [`booths.ts:113`](../src/lib/backend/commands/booths.ts#L113) | [`booths.ts:113`](../src/lib/backend/commands/booths.ts#L113) |
| `create_booth` | user | `payload` | `Booth` | [`create_booth.rs:9`](../src-tauri/src/commands/create_booth.rs#L9) | [`booths.ts:139`](../src/lib/backend/commands/booths.ts#L139) | [`booths.ts:139`](../src/lib/backend/commands/booths.ts#L139) |
| `update_booth` | user | `boothId`, `payload` | `Booth` | [`update_booth.rs:10`](../src-tauri/src/commands/update_booth.rs#L10) | [`booths.ts:152`](../src/lib/backend/commands/booths.ts#L152) | [`booths.ts:152`](../src/lib/backend/commands/booths.ts#L152) |
| `delete_booth` | admin | `boothId` | `()` | [`delete_booth.rs:7`](../src-tauri/src/commands/delete_booth.rs#L7) | [`booths.ts:169`](../src/lib/backend/commands/booths.ts#L169) | [`booths.ts:169`](../src/lib/backend/commands/booths.ts#L169) |
| **Options des listes déroulantes** | | | | | | |
| `list_venue_options` | user | — | `Vec<Ref>` | [`list_venue_options.rs:8`](../src-tauri/src/commands/list_venue_options.rs#L8) | [`options.ts:45`](../src/lib/backend/commands/options.ts#L45) | [`options.ts:45`](../src/lib/backend/commands/options.ts#L45) |
| `list_floor_options` | user | `venueId` | `Vec<Ref>` | [`list_floor_options.rs:9`](../src-tauri/src/commands/list_floor_options.rs#L9) | [`options.ts:59`](../src/lib/backend/commands/options.ts#L59) | [`options.ts:59`](../src/lib/backend/commands/options.ts#L59) |
| `list_room_options` | user | `floorId`, `venueId` | `Vec<Ref>` | [`list_room_options.rs:9`](../src-tauri/src/commands/list_room_options.rs#L9) | [`options.ts:76`](../src/lib/backend/commands/options.ts#L76) | [`options.ts:76`](../src/lib/backend/commands/options.ts#L76) |
| `list_booth_options` | user | `venueId` | `Vec<BoothOption>` | [`list_booth_options.rs:8`](../src-tauri/src/commands/list_booth_options.rs#L8) | [`options.ts:95`](../src/lib/backend/commands/options.ts#L95) | [`options.ts:95`](../src/lib/backend/commands/options.ts#L95) |
| `list_event_booth_options` | user | `eventId` | `Vec<BoothOption>` | [`list_event_booth_options.rs:7`](../src-tauri/src/commands/list_event_booth_options.rs#L7) | [`options.ts:122`](../src/lib/backend/commands/options.ts#L122) | [`options.ts:122`](../src/lib/backend/commands/options.ts#L122) |
| `list_event_options` | user | — | `Vec<Ref>` | [`list_event_options.rs:8`](../src-tauri/src/commands/list_event_options.rs#L8) | [`options.ts:147`](../src/lib/backend/commands/options.ts#L147) | [`options.ts:147`](../src/lib/backend/commands/options.ts#L147) |
| `list_activity_options` | user | — | `Vec<Ref>` | [`list_activity_options.rs:8`](../src-tauri/src/commands/list_activity_options.rs#L8) | [`activities.ts:256`](../src/lib/backend/commands/activities.ts#L256) | [`activities.ts:256`](../src/lib/backend/commands/activities.ts#L256) |
| `list_time_slot_options` | user | `eventId` | `Vec<TimeSlotOption>` | [`list_time_slot_options.rs:8`](../src-tauri/src/commands/list_time_slot_options.rs#L8) | [`options.ts:165`](../src/lib/backend/commands/options.ts#L165) | [`options.ts:165`](../src/lib/backend/commands/options.ts#L165) |
| `list_user_options` | user | `search` | `Vec<Ref>` | [`list_user_options.rs:8`](../src-tauri/src/commands/list_user_options.rs#L8) | [`options.ts:207`](../src/lib/backend/commands/options.ts#L207) | [`options.ts:207`](../src/lib/backend/commands/options.ts#L207) |
| **Événements** | | | | | | |
| `list_events` | user | `page`, `perPage`, `sort`, `direction`, `search` | `Paginated<Event>` | [`list_events.rs:9`](../src-tauri/src/commands/list_events.rs#L9) | [`events.ts:112`](../src/lib/backend/commands/events.ts#L112) | [`events.ts:112`](../src/lib/backend/commands/events.ts#L112) |
| `get_event` | user | `eventId` | `Event` | [`get_event.rs:8`](../src-tauri/src/commands/get_event.rs#L8) | [`events.ts:155`](../src/lib/backend/commands/events.ts#L155) | [`events.ts:155`](../src/lib/backend/commands/events.ts#L155) |
| `create_event` | user | `payload` | `Event` | [`create_event.rs:10`](../src-tauri/src/commands/create_event.rs#L10) | [`events.ts:250`](../src/lib/backend/commands/events.ts#L250) | [`events.ts:250`](../src/lib/backend/commands/events.ts#L250) |
| `update_event` | user | `eventId`, `payload` | `Event` | [`update_event.rs:10`](../src-tauri/src/commands/update_event.rs#L10) | [`events.ts:270`](../src/lib/backend/commands/events.ts#L270) | [`events.ts:270`](../src/lib/backend/commands/events.ts#L270) |
| `delete_event` | admin | `eventId` | `()` | [`delete_event.rs:7`](../src-tauri/src/commands/delete_event.rs#L7) | [`events.ts:307`](../src/lib/backend/commands/events.ts#L307) | [`events.ts:307`](../src/lib/backend/commands/events.ts#L307) |
| `list_upcoming_events` | user | — | `Vec<Ref>` | [`list_upcoming_events.rs:8`](../src-tauri/src/commands/list_upcoming_events.rs#L8) | [`events.ts:348`](../src/lib/backend/commands/events.ts#L348) | [`events.ts:348`](../src/lib/backend/commands/events.ts#L348) |
| **Créneaux** | | | | | | |
| `list_time_slots` | user | `page`, `perPage`, `sort`, `direction`, `search`, `eventId`, `boothId` | `Paginated<TimeSlot>` | [`list_time_slots.rs:11`](../src-tauri/src/commands/list_time_slots.rs#L11) | [`time-slots.ts:75`](../src/lib/backend/commands/time-slots.ts#L75) | [`time-slots.ts:75`](../src/lib/backend/commands/time-slots.ts#L75) |
| `get_time_slot` | user | `timeSlotId` | `TimeSlot` | [`get_time_slot.rs:8`](../src-tauri/src/commands/get_time_slot.rs#L8) | [`time-slots.ts:123`](../src/lib/backend/commands/time-slots.ts#L123) | [`time-slots.ts:123`](../src/lib/backend/commands/time-slots.ts#L123) |
| `create_time_slot` | user | `payload` | `TimeSlot` | [`create_time_slot.rs:9`](../src-tauri/src/commands/create_time_slot.rs#L9) | [`time-slots.ts:253`](../src/lib/backend/commands/time-slots.ts#L253) | [`time-slots.ts:253`](../src/lib/backend/commands/time-slots.ts#L253) |
| `update_time_slot` | user | `timeSlotId`, `payload` | `TimeSlot` | [`update_time_slot.rs:10`](../src-tauri/src/commands/update_time_slot.rs#L10) | [`time-slots.ts:266`](../src/lib/backend/commands/time-slots.ts#L266) | [`time-slots.ts:266`](../src/lib/backend/commands/time-slots.ts#L266) |
| `delete_time_slot` | admin | `timeSlotId` | `()` | [`delete_time_slot.rs:7`](../src-tauri/src/commands/delete_time_slot.rs#L7) | [`time-slots.ts:294`](../src/lib/backend/commands/time-slots.ts#L294) | [`time-slots.ts:294`](../src/lib/backend/commands/time-slots.ts#L294) |
| `create_time_slot_from_calendar` | user | `eventId`, `boothId`, `startsAt`, `endsAt` | `TimeSlot` | [`create_time_slot_from_calendar.rs:7`](../src-tauri/src/commands/create_time_slot_from_calendar.rs#L7) | [`time-slots.ts:323`](../src/lib/backend/commands/time-slots.ts#L323) | [`time-slots.ts:323`](../src/lib/backend/commands/time-slots.ts#L323) |
| **Activités** | | | | | | |
| `list_activities` | user | `page`, `perPage`, `sort`, `direction`, `search` | `Paginated<Activity>` | [`list_activities.rs:9`](../src-tauri/src/commands/list_activities.rs#L9) | [`activities.ts:69`](../src/lib/backend/commands/activities.ts#L69) | [`activities.ts:69`](../src/lib/backend/commands/activities.ts#L69) |
| `get_activity` | user | `activityId` | `Activity` | [`get_activity.rs:8`](../src-tauri/src/commands/get_activity.rs#L8) | [`activities.ts:112`](../src/lib/backend/commands/activities.ts#L112) | [`activities.ts:112`](../src/lib/backend/commands/activities.ts#L112) |
| `create_activity` | user | `payload` | `Activity` | [`create_activity.rs:10`](../src-tauri/src/commands/create_activity.rs#L10) | [`activities.ts:184`](../src/lib/backend/commands/activities.ts#L184) | [`activities.ts:184`](../src/lib/backend/commands/activities.ts#L184) |
| `update_activity` | user | `activityId`, `payload` | `Activity` | [`update_activity.rs:10`](../src-tauri/src/commands/update_activity.rs#L10) | [`activities.ts:195`](../src/lib/backend/commands/activities.ts#L195) | [`activities.ts:195`](../src/lib/backend/commands/activities.ts#L195) |
| `delete_activity` | admin | `activityId` | `()` | [`delete_activity.rs:7`](../src-tauri/src/commands/delete_activity.rs#L7) | [`activities.ts:222`](../src/lib/backend/commands/activities.ts#L222) | [`activities.ts:222`](../src/lib/backend/commands/activities.ts#L222) |
| `list_my_activities` | user | — | `Vec<Ref>` | [`list_my_activities.rs:8`](../src-tauri/src/commands/list_my_activities.rs#L8) | [`activities.ts:251`](../src/lib/backend/commands/activities.ts#L251) | [`activities.ts:251`](../src/lib/backend/commands/activities.ts#L251) |
| **Activités programmées** | | | | | | |
| `list_scheduled_activities` | user | `page`, `perPage`, `sort`, `direction`, `search`, `eventId`, `timeSlotId`, `activityId`, `state` | `Paginated<ScheduledActivity>` | [`list_scheduled_activities.rs:12`](../src-tauri/src/commands/list_scheduled_activities.rs#L12) | [`scheduled-activities.ts:102`](../src/lib/backend/commands/scheduled-activities.ts#L102) | [`scheduled-activities.ts:102`](../src/lib/backend/commands/scheduled-activities.ts#L102) |
| `get_scheduled_activity` | user | `scheduledActivityId` | `ScheduledActivity` | [`get_scheduled_activity.rs:7`](../src-tauri/src/commands/get_scheduled_activity.rs#L7) | [`scheduled-activities.ts:150`](../src/lib/backend/commands/scheduled-activities.ts#L150) | [`scheduled-activities.ts:150`](../src/lib/backend/commands/scheduled-activities.ts#L150) |
| `create_scheduled_activity` | user | `payload` | `ScheduledActivity` | [`create_scheduled_activity.rs:9`](../src-tauri/src/commands/create_scheduled_activity.rs#L9) | [`scheduled-activities.ts:210`](../src/lib/backend/commands/scheduled-activities.ts#L210) | [`scheduled-activities.ts:210`](../src/lib/backend/commands/scheduled-activities.ts#L210) |
| `accept_scheduled_activity` | user | `scheduledActivityId` | `ScheduledActivity` | [`accept_scheduled_activity.rs:7`](../src-tauri/src/commands/accept_scheduled_activity.rs#L7) | [`scheduled-activities.ts:283`](../src/lib/backend/commands/scheduled-activities.ts#L283) | [`scheduled-activities.ts:283`](../src/lib/backend/commands/scheduled-activities.ts#L283) |
| `reject_scheduled_activity` | user | `scheduledActivityId` | `ScheduledActivity` | [`reject_scheduled_activity.rs:7`](../src-tauri/src/commands/reject_scheduled_activity.rs#L7) | [`scheduled-activities.ts:348`](../src/lib/backend/commands/scheduled-activities.ts#L348) | [`scheduled-activities.ts:348`](../src/lib/backend/commands/scheduled-activities.ts#L348) |
| `preview_accept_scheduled_activity` | user | `scheduledActivityId` | `Vec<ScheduledActivity>` | [`preview_accept_scheduled_activity.rs:7`](../src-tauri/src/commands/preview_accept_scheduled_activity.rs#L7) | [`scheduled-activities.ts:322`](../src/lib/backend/commands/scheduled-activities.ts#L322) | [`scheduled-activities.ts:322`](../src/lib/backend/commands/scheduled-activities.ts#L322) |
| **Participants** | | | | | | |
| `list_attendees` | user | `page`, `perPage`, `sort`, `direction`, `search`, `scheduledActivityId` | `Paginated<Attendee>` | [`list_attendees.rs:11`](../src-tauri/src/commands/list_attendees.rs#L11) | [`attendees.ts:34`](../src/lib/backend/commands/attendees.ts#L34) | [`attendees.ts:34`](../src/lib/backend/commands/attendees.ts#L34) |
| **Calendrier** | | | | | | |
| `get_calendar_data` | user | `eventId`, `states` | `CalendarData` | [`get_calendar_data.rs:7`](../src-tauri/src/commands/get_calendar_data.rs#L7) | [`calendar.ts:98`](../src/lib/backend/commands/calendar.ts#L98) | [`calendar.ts:98`](../src/lib/backend/commands/calendar.ts#L98) |
| **Site public** | | | | | | |
| `list_public_events` | public | — | `Vec<PublicEventSummary>` | [`list_public_events.rs:7`](../src-tauri/src/commands/list_public_events.rs#L7) | [`public.ts:88`](../src/lib/backend/commands/public.ts#L88) | [`public.ts:88`](../src/lib/backend/commands/public.ts#L88) |
| `get_public_event` | public | `slug` | `PublicEventView` | [`get_public_event.rs:7`](../src-tauri/src/commands/get_public_event.rs#L7) | [`public.ts:212`](../src/lib/backend/commands/public.ts#L212) | [`public.ts:212`](../src/lib/backend/commands/public.ts#L212) |
| `get_public_time_slot` | public | `timeSlotId` | `PublicTimeSlotPage` | [`get_public_time_slot.rs:7`](../src-tauri/src/commands/get_public_time_slot.rs#L7) | [`public.ts:307`](../src/lib/backend/commands/public.ts#L307) | [`public.ts:307`](../src/lib/backend/commands/public.ts#L307) |
| `submit_activity_to_slot` | public | `timeSlotId`, `payload`, `locale` | `ScheduledActivity` | [`submit_activity_to_slot.rs:10`](../src-tauri/src/commands/submit_activity_to_slot.rs#L10) | [`public.ts:472`](../src/lib/backend/commands/public.ts#L472) | [`public.ts:472`](../src/lib/backend/commands/public.ts#L472) |
| `get_public_scheduled_activity` | public | `scheduledActivityId` | `PublicScheduledActivityPage` | [`get_public_scheduled_activity.rs:7`](../src-tauri/src/commands/get_public_scheduled_activity.rs#L7) | [`public.ts:337`](../src/lib/backend/commands/public.ts#L337) | [`public.ts:337`](../src/lib/backend/commands/public.ts#L337) |
| `register_attendee` | public | `scheduledActivityId`, `payload`, `locale` | `Attendee` | [`register_attendee.rs:10`](../src-tauri/src/commands/register_attendee.rs#L10) | [`public.ts:552`](../src/lib/backend/commands/public.ts#L552) | [`public.ts:552`](../src/lib/backend/commands/public.ts#L552) |
| **Utilisateurs** | | | | | | |
| `list_users` | admin | voir COMMANDS.md | voir COMMANDS.md | — | — | — |
| `get_user` | admin | voir COMMANDS.md | voir COMMANDS.md | — | — | — |
| `create_user` | admin | voir COMMANDS.md | voir COMMANDS.md | — | — | — |
| `update_user` | admin | voir COMMANDS.md | voir COMMANDS.md | — | — | — |
| **Authentification** | | | | | | |
| `login` | public | voir COMMANDS.md | voir COMMANDS.md | — | — | — |
| `logout` | public | voir COMMANDS.md | voir COMMANDS.md | — | — | — |
| `register` | public | voir COMMANDS.md | voir COMMANDS.md | — | — | — |
| `check_email_verification` | public | voir COMMANDS.md | voir COMMANDS.md | — | — | — |
| `verify_email` | public | voir COMMANDS.md | voir COMMANDS.md | — | — | — |
| `resend_set_password_email` | public | voir COMMANDS.md | voir COMMANDS.md | — | — | — |
| `resend_verification_email` | public | voir COMMANDS.md | voir COMMANDS.md | — | — | — |
| `request_password_reset` | public | voir COMMANDS.md | voir COMMANDS.md | — | — | — |
| `check_password_reset` | public | voir COMMANDS.md | voir COMMANDS.md | — | — | — |
| `reset_password` | public | voir COMMANDS.md | voir COMMANDS.md | — | — | — |
| **Suppression par lot** | | | | | | |
| `delete_many` | admin | `entity`, `ids` | `DeleteManyResult` | [`delete_many.rs:8`](../src-tauri/src/commands/delete_many.rs#L8) | [`batch.ts:36`](../src/lib/backend/commands/batch.ts#L36) | [`batch.ts:36`](../src/lib/backend/commands/batch.ts#L36) |
| **Équipes** | | | | | | |
| `list_volunteer_teams` | user | `page`, `perPage`, `sort`, `direction`, `search`, `eventId` | `Paginated<VolunteerTeam>` | [`list_volunteer_teams.rs:11`](../src-tauri/src/commands/list_volunteer_teams.rs#L11) | [`volunteer-teams.ts:71`](../src/lib/backend/commands/volunteer-teams.ts#L71) | [`volunteer-teams.ts:71`](../src/lib/backend/commands/volunteer-teams.ts#L71) |
| `get_volunteer_team` | user | `teamId` | `VolunteerTeam` | [`get_volunteer_team.rs:7`](../src-tauri/src/commands/get_volunteer_team.rs#L7) | [`volunteer-teams.ts:106`](../src/lib/backend/commands/volunteer-teams.ts#L106) | [`volunteer-teams.ts:106`](../src/lib/backend/commands/volunteer-teams.ts#L106) |
| `create_volunteer_team` | user | `payload` | `VolunteerTeam` | [`create_volunteer_team.rs:9`](../src-tauri/src/commands/create_volunteer_team.rs#L9) | [`volunteer-teams.ts:184`](../src/lib/backend/commands/volunteer-teams.ts#L184) | [`volunteer-teams.ts:184`](../src/lib/backend/commands/volunteer-teams.ts#L184) |
| `update_volunteer_team` | user | `teamId`, `payload` | `VolunteerTeam` | [`update_volunteer_team.rs:9`](../src-tauri/src/commands/update_volunteer_team.rs#L9) | [`volunteer-teams.ts:204`](../src/lib/backend/commands/volunteer-teams.ts#L204) | [`volunteer-teams.ts:204`](../src/lib/backend/commands/volunteer-teams.ts#L204) |
| `delete_volunteer_team` | user | `teamId` | `()` | [`delete_volunteer_team.rs:7`](../src-tauri/src/commands/delete_volunteer_team.rs#L7) | [`volunteer-teams.ts:223`](../src/lib/backend/commands/volunteer-teams.ts#L223) | [`volunteer-teams.ts:223`](../src/lib/backend/commands/volunteer-teams.ts#L223) |
| **Postes** | | | | | | |
| `list_volunteer_posts` | user | `page`, `perPage`, `sort`, `direction`, `search`, `eventId`, `teamId` | `Paginated<VolunteerPost>` | [`list_volunteer_posts.rs:11`](../src-tauri/src/commands/list_volunteer_posts.rs#L11) | [`volunteer-posts.ts:67`](../src/lib/backend/commands/volunteer-posts.ts#L67) | [`volunteer-posts.ts:67`](../src/lib/backend/commands/volunteer-posts.ts#L67) |
| `get_volunteer_post` | user | `postId` | `VolunteerPost` | [`get_volunteer_post.rs:7`](../src-tauri/src/commands/get_volunteer_post.rs#L7) | [`volunteer-posts.ts:106`](../src/lib/backend/commands/volunteer-posts.ts#L106) | [`volunteer-posts.ts:106`](../src/lib/backend/commands/volunteer-posts.ts#L106) |
| `create_volunteer_post` | user | `payload` | `VolunteerPost` | [`create_volunteer_post.rs:9`](../src-tauri/src/commands/create_volunteer_post.rs#L9) | [`volunteer-posts.ts:183`](../src/lib/backend/commands/volunteer-posts.ts#L183) | [`volunteer-posts.ts:183`](../src/lib/backend/commands/volunteer-posts.ts#L183) |
| `update_volunteer_post` | user | `postId`, `payload` | `VolunteerPost` | [`update_volunteer_post.rs:9`](../src-tauri/src/commands/update_volunteer_post.rs#L9) | [`volunteer-posts.ts:209`](../src/lib/backend/commands/volunteer-posts.ts#L209) | [`volunteer-posts.ts:209`](../src/lib/backend/commands/volunteer-posts.ts#L209) |
| `delete_volunteer_post` | user | `postId` | `()` | [`delete_volunteer_post.rs:7`](../src-tauri/src/commands/delete_volunteer_post.rs#L7) | [`volunteer-posts.ts:237`](../src/lib/backend/commands/volunteer-posts.ts#L237) | [`volunteer-posts.ts:237`](../src/lib/backend/commands/volunteer-posts.ts#L237) |
| **Créneaux de bénévoles** | | | | | | |
| `list_volunteer_shifts` | user | `page`, `perPage`, `sort`, `direction`, `search`, `eventId`, `teamId`, `postId` | `Paginated<VolunteerShift>` | [`list_volunteer_shifts.rs:11`](../src-tauri/src/commands/list_volunteer_shifts.rs#L11) | [`volunteer-shifts.ts:40`](../src/lib/backend/commands/volunteer-shifts.ts#L40) | [`volunteer-shifts.ts:40`](../src/lib/backend/commands/volunteer-shifts.ts#L40) |
| `get_volunteer_shift` | user | `shiftId` | `VolunteerShift` | [`get_volunteer_shift.rs:7`](../src-tauri/src/commands/get_volunteer_shift.rs#L7) | [`volunteer-shifts.ts:81`](../src/lib/backend/commands/volunteer-shifts.ts#L81) | [`volunteer-shifts.ts:81`](../src/lib/backend/commands/volunteer-shifts.ts#L81) |
| `create_volunteer_shift` | user | `payload` | `VolunteerShift` | [`create_volunteer_shift.rs:9`](../src-tauri/src/commands/create_volunteer_shift.rs#L9) | [`volunteer-shifts.ts:173`](../src/lib/backend/commands/volunteer-shifts.ts#L173) | [`volunteer-shifts.ts:173`](../src/lib/backend/commands/volunteer-shifts.ts#L173) |
| `update_volunteer_shift` | user | `shiftId`, `payload` | `VolunteerShift` | [`update_volunteer_shift.rs:9`](../src-tauri/src/commands/update_volunteer_shift.rs#L9) | [`volunteer-shifts.ts:201`](../src/lib/backend/commands/volunteer-shifts.ts#L201) | [`volunteer-shifts.ts:201`](../src/lib/backend/commands/volunteer-shifts.ts#L201) |
| `delete_volunteer_shift` | user | `shiftId` | `()` | [`delete_volunteer_shift.rs:7`](../src-tauri/src/commands/delete_volunteer_shift.rs#L7) | [`volunteer-shifts.ts:231`](../src/lib/backend/commands/volunteer-shifts.ts#L231) | [`volunteer-shifts.ts:231`](../src/lib/backend/commands/volunteer-shifts.ts#L231) |
| **Bénévoles / candidatures** | | | | | | |
| `list_volunteers` | user | `page`, `perPage`, `sort`, `direction`, `search`, `eventId`, `status`, `teamId` | `Paginated<Volunteer>` | [`list_volunteers.rs:11`](../src-tauri/src/commands/list_volunteers.rs#L11) | [`volunteers.ts:102`](../src/lib/backend/commands/volunteers.ts#L102) | [`volunteers.ts:102`](../src/lib/backend/commands/volunteers.ts#L102) |
| `get_volunteer` | user | `volunteerId` | `Volunteer` | [`get_volunteer.rs:7`](../src-tauri/src/commands/get_volunteer.rs#L7) | [`volunteers.ts:149`](../src/lib/backend/commands/volunteers.ts#L149) | [`volunteers.ts:149`](../src/lib/backend/commands/volunteers.ts#L149) |
| `create_volunteer` | user | `payload` | `Volunteer` | [`create_volunteer.rs:9`](../src-tauri/src/commands/create_volunteer.rs#L9) | [`volunteers.ts:236`](../src/lib/backend/commands/volunteers.ts#L236) | [`volunteers.ts:236`](../src/lib/backend/commands/volunteers.ts#L236) |
| `update_volunteer` | user | `volunteerId`, `payload` | `Volunteer` | [`update_volunteer.rs:9`](../src-tauri/src/commands/update_volunteer.rs#L9) | [`volunteers.ts:280`](../src/lib/backend/commands/volunteers.ts#L280) | [`volunteers.ts:280`](../src/lib/backend/commands/volunteers.ts#L280) |
| `set_volunteer_status` | user | `volunteerId`, `status` | `Volunteer` | [`set_volunteer_status.rs:9`](../src-tauri/src/commands/set_volunteer_status.rs#L9) | [`volunteers.ts:313`](../src/lib/backend/commands/volunteers.ts#L313) | [`volunteers.ts:313`](../src/lib/backend/commands/volunteers.ts#L313) |
| `delete_volunteer` | user | `volunteerId` | `()` | [`delete_volunteer.rs:7`](../src-tauri/src/commands/delete_volunteer.rs#L7) | [`volunteers.ts:334`](../src/lib/backend/commands/volunteers.ts#L334) | [`volunteers.ts:334`](../src/lib/backend/commands/volunteers.ts#L334) |
| **Affectations et présence** | | | | | | |
| `assign_volunteer` | user | `shiftId`, `volunteerId`, `force` | `VolunteerAssignment` | [`assign_volunteer.rs:7`](../src-tauri/src/commands/assign_volunteer.rs#L7) | [`volunteer-assignments.ts:42`](../src/lib/backend/commands/volunteer-assignments.ts#L42) | [`volunteer-assignments.ts:42`](../src/lib/backend/commands/volunteer-assignments.ts#L42) |
| `unassign_volunteer` | user | `assignmentId` | `()` | [`unassign_volunteer.rs:7`](../src-tauri/src/commands/unassign_volunteer.rs#L7) | [`volunteer-assignments.ts:100`](../src/lib/backend/commands/volunteer-assignments.ts#L100) | [`volunteer-assignments.ts:100`](../src/lib/backend/commands/volunteer-assignments.ts#L100) |
| `check_in_volunteer` | user | `assignmentId` | `VolunteerAssignment` | [`check_in_volunteer.rs:7`](../src-tauri/src/commands/check_in_volunteer.rs#L7) | [`volunteer-assignments.ts:117`](../src/lib/backend/commands/volunteer-assignments.ts#L117) | [`volunteer-assignments.ts:117`](../src/lib/backend/commands/volunteer-assignments.ts#L117) |
| `check_out_volunteer` | user | `assignmentId`, `at` | `VolunteerAssignment` | [`check_out_volunteer.rs:7`](../src-tauri/src/commands/check_out_volunteer.rs#L7) | [`volunteer-assignments.ts:139`](../src/lib/backend/commands/volunteer-assignments.ts#L139) | [`volunteer-assignments.ts:139`](../src/lib/backend/commands/volunteer-assignments.ts#L139) |
| `mark_volunteer_no_show` | user | `assignmentId` | `VolunteerAssignment` | [`mark_volunteer_no_show.rs:7`](../src-tauri/src/commands/mark_volunteer_no_show.rs#L7) | [`volunteer-assignments.ts:173`](../src/lib/backend/commands/volunteer-assignments.ts#L173) | [`volunteer-assignments.ts:173`](../src/lib/backend/commands/volunteer-assignments.ts#L173) |
| `reset_volunteer_attendance` | user | `assignmentId` | `VolunteerAssignment` | [`reset_volunteer_attendance.rs:7`](../src-tauri/src/commands/reset_volunteer_attendance.rs#L7) | [`volunteer-assignments.ts:189`](../src/lib/backend/commands/volunteer-assignments.ts#L189) | [`volunteer-assignments.ts:189`](../src/lib/backend/commands/volunteer-assignments.ts#L189) |
| **Page « Bénévolat » d'un événement** | | | | | | |
| `list_volunteering_events` | user | — | `Vec<Ref>` | [`list_volunteering_events.rs:8`](../src-tauri/src/commands/list_volunteering_events.rs#L8) | [`volunteering.ts:60`](../src/lib/backend/commands/volunteering.ts#L60) | [`volunteering.ts:60`](../src/lib/backend/commands/volunteering.ts#L60) |
| `get_volunteering_overview` | user | `eventId` | `VolunteeringOverview` | [`get_volunteering_overview.rs:7`](../src-tauri/src/commands/get_volunteering_overview.rs#L7) | [`volunteering.ts:71`](../src/lib/backend/commands/volunteering.ts#L71) | [`volunteering.ts:71`](../src/lib/backend/commands/volunteering.ts#L71) |
| **Commandes destinées aux bénévoles** | | | | | | |
| `get_volunteer_registration` | public | `slug` | `VolunteerRegistrationPage` | [`get_volunteer_registration.rs:7`](../src-tauri/src/commands/get_volunteer_registration.rs#L7) | [`volunteer-public.ts:130`](../src/lib/backend/commands/volunteer-public.ts#L130) | [`volunteer-public.ts:130`](../src/lib/backend/commands/volunteer-public.ts#L130) |
| `register_volunteer` | public | `eventId`, `payload`, `locale` | `MyVolunteerApplication` | [`register_volunteer.rs:9`](../src-tauri/src/commands/register_volunteer.rs#L9) | [`volunteer-public.ts:156`](../src/lib/backend/commands/volunteer-public.ts#L156) | [`volunteer-public.ts:156`](../src/lib/backend/commands/volunteer-public.ts#L156) |
| `get_my_volunteering` | user | `slug` | `MyVolunteering` | [`get_my_volunteering.rs:7`](../src-tauri/src/commands/get_my_volunteering.rs#L7) | [`volunteer-public.ts:209`](../src/lib/backend/commands/volunteer-public.ts#L209) | [`volunteer-public.ts:209`](../src/lib/backend/commands/volunteer-public.ts#L209) |
| `sign_up_volunteer_shift` | user | `shiftId` | `VolunteerAssignment` | [`sign_up_volunteer_shift.rs:8`](../src-tauri/src/commands/sign_up_volunteer_shift.rs#L8) | [`volunteer-public.ts:316`](../src/lib/backend/commands/volunteer-public.ts#L316) | [`volunteer-public.ts:316`](../src/lib/backend/commands/volunteer-public.ts#L316) |
| `withdraw_volunteer_shift` | user | `assignmentId` | `()` | [`withdraw_volunteer_shift.rs:7`](../src-tauri/src/commands/withdraw_volunteer_shift.rs#L7) | [`volunteer-public.ts:377`](../src/lib/backend/commands/volunteer-public.ts#L377) | [`volunteer-public.ts:377`](../src/lib/backend/commands/volunteer-public.ts#L377) |
| `withdraw_volunteer_application` | user | `volunteerId` | `MyVolunteerApplication` | [`withdraw_volunteer_application.rs:7`](../src-tauri/src/commands/withdraw_volunteer_application.rs#L7) | [`volunteer-public.ts:399`](../src/lib/backend/commands/volunteer-public.ts#L399) | [`volunteer-public.ts:399`](../src/lib/backend/commands/volunteer-public.ts#L399) |

## Incohérences

Aucune.
