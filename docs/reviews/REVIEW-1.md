# REVIEW-1 : conformité à la spec et qualité du code (fin de la phase 2)

> **Archive.** Ce document décrit une version de Conventionist dont le code a été supprimé du dépôt
> (dernier état : commit `bef2e56`). Il ne décrit pas l'application actuelle : voir
> `docs/FUNCTIONAL-SPECS.md`, `docs/ARCHITECTURE.md` et `docs/API-CONTRACT.md`.

- Date : 2026-12-14. Relecteur : responsable QA (spec-compliance-review, section B).
- Périmètre : `app/` (SvelteKit + Svelte 5 + Bootstrap 5, backend TS, backend Rust `src-tauri/`) vérifié par rapport à
  `docs/SPEC.md` (les décisions D-1..D-4 de la section 7bis priment sur la parité avec l'existant), `docs/COMMANDS.md`
  et le contrat `conventionist-architecture`.
- Écarts acceptés (non signalés comme constats) : pas de vérification HaveIBeenPwned, les participants sont en lecture seule,
  les sessions sont toujours persistantes (pas de « se souvenir de moi »), `@event-calendar/core` v5 fournit la vue timeline.
- Contexte : un agent QA ajoutait des tests en même temps. Ses fichiers de test ont été exécutés mais pas relus en
  profondeur. Toutes les observations proviennent de la lecture du code et des commandes de la section 6.

## 0. Résumé

| | Nombre |
|---|---|
| Éléments de la spec vérifiés | 99 (BR 55, PUB 7, ADM 24 dont ADM-016a, AUTH 13) |
| Statut de la cible web | **done 83**, **partial 9**, **deviates 5**, **missing 1**, n/a 1 (AUTH-013) |
| Constats | **P0 : 3**, **P1 : 9**, **P2 : 18** |
| Contrat des commandes | 64 commandes partagées concordent entre COMMANDS.md, le registre TS et le registre Rust (mêmes noms et mêmes contrôles d'accès). Les 10 commandes réservées au web ne sont enregistrées que sur le serveur. Aucune divergence bloquante Rust/TS ; 6 mineures (F-20). |
| Vérification | check, lint, test (46 fichiers, 520 tests), les 3 builds, `cargo test` (54), `cargo clippy --all-targets -D warnings` : **tout passe**. `cargo clippy --features app` **ne peut pas compiler ici** (pas de glib/WebKitGTK), donc le shell Tauri n'a pas été compilé dans cette revue. |

Principaux points bloquants (détails en section 7) :

1. **F-01 (P0, sécurité)** : les liens des e-mails de réinitialisation de mot de passe et de vérification sont construits à partir de l'en-tête
   `Host` de la requête quand `ORIGIN` n'est pas défini. C'est un empoisonnement de lien de réinitialisation, pouvant mener à une prise de contrôle de compte.
2. **F-02 (P0, sécurité)** : `reset_demo_data` est accessible sur la cible **web**. Un seul appel admin efface les
   données de production et recrée les comptes de fixtures avec des mots de passe connus (`admin`/`admin`, `ROLE_ADMIN`).
3. **F-03 (P0, fonctionnel)** : la boîte de confirmation (`z-index: 100`) est dessinée **sous** la modale du calendrier
   (`z-index: 1050`). Accepter, refuser, enregistrer le créneau et supprimer le créneau depuis le calendrier ne peuvent pas être confirmés,
   donc ADM-017 et ADM-019 sont inutilisables.

---

## 1. Matrice de conformité

Légende : `done`, `partial`, `missing`, `deviates`. `n/a` signifie que l'élément ne s'applique pas à cette cible
(SPEC section 5). « (D-x / OQ-y) » signifie que le comportement suit une décision contraignante.

**À propos de la colonne tauri :** elle est déduite de la parité des commandes Rust (section 2) et de l'UI partagée. Le
shell Tauri (`--features app`) n'a jamais été compilé ni exécuté dans cette revue (F-10).

### 1.1 Règles métier

| Id | web | tauri | demo | Preuve / note |
|---|---|---|---|---|
| BR-001 | done | done | done | `src/lib/backend/sql.ts` `newId` (UUID v4), `src-tauri/src/sql.rs` `new_id` |
| BR-002 | done | done | done | `validation.ts` `requiredText` → `validators.name_blank` ; `venues.test.ts`, `events.test.ts` |
| BR-003 | done | done | done | `events.ts` (description nettoyée, `''` autorisé) ; `activities.ts` |
| BR-004 | done | done | done | les horodatages viennent de `ctx.now()` dans chaque insert et update (`venues.ts:236,283`) |
| BR-005 | **deviates** | deviates | deviates | Le slug est créé une fois et **jamais régénéré lors d'un renommage** (`events.ts` `updateEvent` ; COMMANDS §4.1). L'existant le régénère (Gedmo `updatable`). Aucune OQ ni décision ne couvre ce point, voir F-19. |
| BR-006 | done | done | done | `validation.ts` `validateDateRange`, `src-tauri/src/validation.rs` |
| BR-007 | done | done | done | `time-slots.ts` `validateTimeSlot`, `time_slots.rs:185-194` |
| BR-008 | done (OQ-012) | done | done | Chevauchement vérifié par stand : `time-slots.ts` `validateTimeSlot`, `time_slots.rs:195-212` |
| BR-009 | done | done | done | `scheduled-activities.ts:217-224`, `scheduled_activities.rs:244-255` |
| BR-010 | done (OQ-014) | done | done | `permissions.ts:85` `canChangeState` ; accepter renvoie `errors.schedule_state_final` |
| BR-011 | done | done | done | `scheduled-activities.ts:164`, `scheduled_activities.rs:180` |
| BR-012 | done | n/a | n/a | `server/commands/auth.ts:162-187` |
| BR-013 | done (OQ-014) | done | done | `scheduled-activities.ts:248-277`, `scheduled_activities.rs:272` |
| BR-014 | done | done | done | `scheduled-activities.ts:283-299`, `scheduled_activities.rs:310` |
| BR-015 | done | done | done | `STATE_COLORS`, `display/states.ts` |
| BR-016 | done | done (contournement admin) | done (contournement admin) | `permissions.ts` ; matrice partagée `tests/contract/permissions.json`. Le balayage à l'exécution de la section 6 le confirme. |
| BR-017 | done | done | done | Appliqué à la soumission publique (`public.ts:438-441`). Le chemin back-office le contourne (F-04). |
| BR-018 | done | done | done | `public.ts:245-252`, `public.rs` |
| BR-019 | done | done | done | `public.ts:153-157` |
| BR-020 | done (OQ-015) | done | done | `public.ts:112-125` `eventDays`, `public.rs` `event_days` |
| BR-021 | done | done | done | `public.test.ts:86-87` (4e carte « Visitor activity 12:00 - 13:00 », 6e « Concert 11:00 - 15:00 ») |
| BR-022 | done (OQ-010) | done | done | `events.ts` `upcomingThreshold` ; la liste publique filtre sur `is_published` |
| BR-023 | done | done | done | `permissions.ts`, `common.ts` `ownedBy` |
| BR-024 | done (OQ-007) | done | done | `common.ts` `resolveCreatorIds`, `src-tauri/src/common.rs:146` |
| BR-025 | done | n/a | n/a | `server/commands/users.ts:386-408` (les rôles ne peuvent qu'être ajoutés) |
| BR-026 | done (OQ-021) | n/a | n/a | `users.ts:334-354` |
| BR-027 | **partial** | n/a | n/a | `register` transmet la locale. Les formulaires publics n'envoient jamais `locale`, donc les comptes créés automatiquement reçoivent toujours `fr` (F-07). |
| BR-028 | done | n/a | n/a | `auth.ts:101-109` |
| BR-029 | done | n/a | n/a | `auth.ts:111-113`, `session.ts:270-272` |
| BR-030 | **partial** (OQ-018/019) | n/a | n/a | `public.ts:366-419`. La locale est erronée (F-07) et il n'y a pas de limitation de débit (F-05). |
| BR-031 | done | done | done | `public.ts:525-534` |
| BR-032 | done | done | done | `RegisterAttendeePage.svelte:50` |
| BR-033 | done | done | done | `public.ts:462-472`, `public.rs:598` |
| BR-034 | done | done | done | `public.ts:449-456` |
| BR-035 | done | done | done | `public.ts:488` |
| BR-036 | done (D-4) | done | done | `public.ts:287-299`. Rust ignore le mode (F-20b). |
| BR-037 | done | done | done | `components/fields/equipment.ts`, `validation.rs:222` |
| BR-038 | done | done | done | `venues.ts:334-389`, `venues.rs:422` (les horodatages sont mis à maintenant, comme documenté dans COMMANDS §3.1) |
| BR-039 | done (OQ-016) | done | done | `layout.ts`, `layout.rs`, `layout.test.ts` |
| BR-040 | **partial** | done | done | Web : adapter-node rejette les corps de plus de 512 Ko, alors que les plans peuvent atteindre 5 Mo (F-06). Largeur et hauteur sont mesurées par le client et non vérifiées côté serveur (F-29). |
| BR-041 | done (accepté : pas de HIBP) | n/a | n/a | `server/auth/password-rules.ts` |
| BR-042 | done | n/a | n/a | `tokens.ts`, `auth.ts:76-98`. Oracle temporel : F-16. |
| BR-043 | done (OQ-022) | n/a | n/a | `users.ts:356-384` |
| BR-044 | done (OQ-033) | done | done | `calendar.ts:26-42`, `calendar.rs:22-51` |
| BR-045 | done | done | done | `calendar.ts:125-166` |
| BR-046 | done (OQ-001/006) | done | done | `time-slots.ts` `createTimeSlotFromCalendar`, `time_slots.rs:322` |
| BR-047 | done (OQ-011) | done | done | Dates-heures « murales » (sans fuseau) partout (`sql.ts`) |
| BR-048 | **partial** | partial | partial | La locale vient de la route et de `localStorage` (`i18n/index.ts`). `?lang=` n'est pas pris en charge et la locale de l'utilisateur connecté n'est jamais appliquée (F-08). |
| BR-049 | done (OQ-024) | done | done | `admin/save.ts` (`crud.created` / `crud.updated`, traduits) |
| BR-050 | done | done | done | `BOOTH_LABEL_SQL`, `common.rs:82` |
| BR-051 | done | done | done | `events.ts` `FLAG_DEFAULTS`, `layout.rs:54` |
| BR-052 | done | done | done | `calendar.ts:149-152`, `calendar.rs:211` |
| BR-053 | done (accepté) | n/a | n/a | `session.ts`. Le Max-Age du cookie n'est pas renouvelé en cas d'activité (F-13). |
| BR-054 | done (OQ-016) | done | done | `errors.delete_has_dependents` explicite dans chaque `delete_*`, plus la correspondance FK dans `errors.ts:481` et `error.rs:149` |
| BR-055 | done | done | done | Proche de la validation stricte, sans être identique (F-26) |

### 1.2 Pages publiques

| Id | web | tauri | demo | Preuve / note |
|---|---|---|---|---|
| PUB-001 | done | done | done | `routes/+page.ts` (307 au lieu de 302 ; locale issue du stockage ou du navigateur) |
| PUB-002 | done (D-4) | done | done | `HomePage.svelte` ; les cibles locales affichent le bouton du back-office |
| PUB-003 | **partial** | partial | partial | `LocaleMenu.svelte`, `paths.ts` `switchLocalePath`. `?lang=` manque (F-08). |
| PUB-004 | **deviates** (UX) | deviates | deviates | `EventPage.svelte:75-122`. Les jours sont des onglets au lieu d'une colonne par jour ; les 8 cartes `.activity` restent toutes dans le DOM. Acceptable pour le mobile mais non documenté. Les onglets n'ont pas de navigation aux flèches (F-28). |
| PUB-005 | done (OQ-024) | done | done | `VenueMap.svelte` (titre traduit en `event.venue_map`) |
| PUB-006 | done | done (D-4) | done (D-4) | `RegisterAttendeePage.svelte`, `public.ts:510-560` |
| PUB-007 | done (OQ-026) | done (D-4) | done (D-4) | `SubmitActivityPage.svelte`, `public.ts:430-505` |

### 1.3 Back-office

| Id | web | tauri | demo | Preuve / note |
|---|---|---|---|---|
| ADM-001 | **deviates** (URL) | deviates | deviates | `admin/nav.ts`, `AdminSidebar.svelte`. Le menu correspond à l'existant (Utilisateurs réservé à l'admin et au web). Les URL sont `/admin/...` sans préfixe `/{locale}`, ce qui n'est pas documenté (F-25). |
| ADM-002 | done (OQ-028) | done | done | `Dashboard.svelte` (la carte Lieux mène à `/admin/venues` ; mêmes cartes pour tous) |
| ADM-003 | done (OQ-010) | done | done | `EventForm.svelte` (`is_published` modifiable ; créateurs masqués sur les cibles locales, D-4) |
| ADM-004 | done | done | done | `VenueForm.svelte`, charges utiles imbriquées dans `layout.ts` / `layout.rs` |
| ADM-005 | done | done | done | `VenueDetail.svelte:28-34` (confirmation, puis `copy_venue`) |
| ADM-006 | **partial** | done | done | `ImageField.svelte`. Sur le web, les plans de plus d'environ 380 Ko échouent avec un HTTP 413 (F-06). |
| ADM-007 | done | done | done | `routes/admin/floors/+page.svelte` (filtre par lieu) |
| ADM-008 | done | done | done | `routes/admin/rooms/**` |
| ADM-009 | done | done | done | `BoothForm.svelte` |
| ADM-010 | done (OQ-008) | done | done | `ActivityForm.svelte` ; la suppression est réservée à l'admin |
| ADM-011 | done (OQ-005/013) | done | done | `TimeSlotForm.svelte` (`is_open` modifiable) |
| ADM-012 | done | done | done | `routes/admin/scheduled-activities/new/+page.svelte:12-21` (`?slot_id=`, redirige vers le calendrier) |
| ADM-013 | done (OQ-001) | done | done | `admin/schedules.ts` `decideSchedule` depuis les pages de liste et de détail |
| ADM-014 | done | done | done | idem |
| ADM-015 | done | done | done | `EventPicker.svelte`, `routes/admin/calendar/+page.svelte` |
| ADM-016 | done (OQ-011/029) | done | done | `EventCalendar.svelte:57-72` (`resourceTimelineDay`, `validRange`, `highlightedDates`) |
| ADM-016a | done | done | done | `CalendarFilters.svelte` |
| ADM-017 | **partial** | partial | partial | La sélection fonctionne, mais la **confirmation Enregistrer/Supprimer est masquée** derrière la modale (F-03) |
| ADM-018 | done | done | done | `CalendarModal.svelte` (lien `?slot_id=`) |
| ADM-019 | **partial** | partial | partial | Accepter/Refuser depuis la modale du calendrier ne peut pas être confirmé (F-03) |
| ADM-020 | done | n/a | n/a | `routes/admin/users/**`, garde `users/+layout.svelte` |
| ADM-021 | done (D-3 OQ-009) | done | done | `attendees.ts`, `ScheduledActivityDetail.svelte:20` |
| ADM-022 | done | done | done | `EquipmentField.svelte`, `ItemList.svelte` |
| ADM-023 | **partial** | partial | partial | Pagination, recherche et tri sont dans `CrudTable.svelte`. La suppression par lot manque (F-25). |

### 1.4 Authentification

| Id | web | tauri | demo | Preuve / note |
|---|---|---|---|---|
| AUTH-001 | done | n/a | n/a | `LoginPage.svelte`, `auth.ts:101`, `server.test.ts` « logs in and out » |
| AUTH-002 | done (OQ-023/035) | n/a | n/a | `paths.ts` `safeRedirect` |
| AUTH-003 | done (OQ-036) | n/a | n/a | `logout` est une commande POST (`components/auth/logout.ts`) |
| AUTH-004 | done | n/a | n/a | `auth.ts:111-113` |
| AUTH-005 | done (accepté) | n/a | n/a | toujours persistante |
| AUTH-006 | done | n/a | n/a | `RegisterPage.svelte`, `auth.ts:140-160` |
| AUTH-007 | done | n/a | n/a | `emails.ts`. L'origine provient de l'en-tête Host (F-01). |
| AUTH-008 | **deviates** | n/a | n/a | `VerifyEmailPage.svelte`. Le jeton seul confirme l'e-mail, sans demande d'identifiants. Acceptable, mais doit être consigné dans la section 7bis de la SPEC. |
| AUTH-009 | done | n/a | n/a | `PasswordRequestPage.svelte` |
| AUTH-010 | done | n/a | n/a | `emails.ts` (objet et corps dans la même locale) |
| AUTH-011 | **deviates** | n/a | n/a | Le jeton reste dans l'URL (`?token=` ou `/password/reset/{token}`) ; l'existant le déplace dans la session (F-17) |
| AUTH-012 | **missing** | n/a | n/a | Rien n'applique `session.user.locale` après la connexion (grep `locale.set` : uniquement les routes et `LocaleMenu`) (F-08) |
| AUTH-013 | n/a | done | done | `components/auth/guard.ts` (`webOnly` donne 404), `PublicNavbar.svelte`, `context.ts` `LOCAL_USER` |

---

## 2. Parité du contrat (COMMANDS.md, registre TS, `invoke_handler!` Rust, scénarios de contrat)

Méthode : les trois listes ont été extraites par script (tableaux de `docs/COMMANDS.md`, registres
`src/lib/backend/commands/*.ts` et `src/lib/server/commands/*.ts`, et la macro `commands!`
de `src-tauri/src/commands/mod.rs`). Chaque domaine a ensuite été comparé par script sur ses clés i18n d'erreur/violation
et sur les vérifications `Permission` utilisées. Lieux, évènements, calendrier, public, créneaux et activités
programmées ont aussi été lus ligne à ligne des deux côtés.

| Vérification | Résultat |
|---|---|
| Noms | 64 commandes partagées sont présentes aux trois endroits. Les 10 commandes réservées au web (`login`, `logout`, `register`, `verify_email`, `request_password_reset`, `reset_password`, `list_users`, `get_user`, `create_user`, `update_user`) n'existent que dans `serverCommands`. Rust répond `unknown_command` pour elles (test `unknown_and_web_only_commands` de `system.rs`). |
| Contrôle d'accès | Identique pour les 64 commandes (public / user / admin). |
| Paramètres | Les clés des wrappers Rust (`mod.rs:153-233`) correspondent aux clés TS `args.*` : arguments de premier niveau en camelCase, objets `payload` en snake_case. Tauri fait correspondre `per_page` à `perPage` et `venue_id` à `venueId`. |
| Formes des résultats | `models.rs` reflète `types.ts` champ par champ, y compris les formes figées tardivement : `CalendarData` / `CalendarEntry` (`resourceId`, `extendedProps`, `can_be_validated` optionnel), les types de vue `Public*`, `booth_label` / `label` / `*_count` / `closed_for_planning`, `creators: Ref[]`, `DashboardData`, `TimeSlotOption`, `BoothOption`. Les charges utiles imbriquées des lieux sont lues de la même façon dans `layout.ts` et `layout.rs`. |
| Codes et messages d'erreur | Même ensemble de clés `validators.*`, `errors.*` et `event.error.*` dans chaque domaine (diff scripté : aucune différence). La correspondance des contraintes SQLite est identique (`errors.ts:481`, `error.rs:149`). |
| Vérifications de permission et ordre | Même usage de `Permission` par domaine (diff scripté : aucune différence). Même ordre : contrôle d'accès, arguments, `not_found`, `forbidden`, validation, conflit. |
| Fixtures | Rust embarque le même `database/fixtures/demo.json` (`fixtures.rs:13`), donc le décalage de +8 h (OQ-032) est partagé. Les tests Rust ne vérifient que le nombre de 8 créneaux (`tests.rs:1394`), pas les titres des cartes que TS vérifie (`public.test.ts:86-87`). |
| Scénarios de contrat | Seule la **matrice de permissions** (`tests/contract/permissions.json`) est partagée (`permissions.test.ts`, `permissions.rs:211`). Aucun scénario au niveau des commandes n'est exécuté sur les deux backends (F-11 ; travail QA en cours). |

Divergences trouvées (toutes P2, F-20) :

- a. `calendar.ts:106` utilise `findEvent(...).catch(() => null)`, ce qui transforme **n'importe quelle** erreur (y compris
  `internal`) en `not_found`. Rust propage l'erreur réelle (`calendar.rs:135-147`).
- b. `public.rs:366` `selectable_activities` renvoie toutes les activités dès qu'il y a un utilisateur. TS limite
  cela à `mode !== 'web'` (`public.ts:291`). Sans conséquence aujourd'hui car Tauri est uniquement local, mais les deux
  implémentations diffèrent.
- c. Vérification d'e-mail : `\s` en JS (`validation.ts:58`) inclut U+FEFF ; `char::is_whitespace` en Rust
  (`validation.rs:81`) non.
- d. Nom d'utilisateur créé automatiquement : tronqué à 170 unités de code UTF-16 en TS (`public.ts:401`) mais à 170 `char`
  en Rust (`public.rs`).
- e. Les commandes Tauri sont des `#[tauri::command] fn` synchrones (`mod.rs:134-143`), elles s'exécutent donc sur le **thread
  principal**. Les commandes lourdes (`copy_venue`, `reset_demo_data`, plans de 5 Mo) bloquent l'UI. Utiliser
  `#[tauri::command(async)]`.
- f. `list_scheduled_activities` a un argument de commande nommé `state` à côté du paramètre `state:
  tauri::State` (`mod.rs:137` et `:205`). L'hygiène de `macro_rules!` devrait les séparer, mais
  cela ne peut pas être vérifié ici (F-10). Renommer le paramètre State (par exemple `db_state`) lève le
  doute.

---

## 3. Conformité à l'architecture

| Règle | Résultat | Preuve |
|---|---|---|
| L'UI passe uniquement par `api_call` | OK | Aucun `fetch(` ni `invoke(` en dehors de `api.ts`, `backend/browser`, `lib/server` |
| Pas de code serveur dans les builds statiques | OK | `build/` et `build-demo/` ne contiennent ni `node:crypto`, ni `nodemailer`, ni `process.env`, ni `DUMMY_HASH`, ni `conventionist_session`. `node:sqlite` et `scrypt` n'apparaissent que dans le commentaire SQL de migration embarqué et dans les hachages des fixtures (chunk `DGooyNaa.js`). |
| Taille du build statique | P2 | `build/` (tauri) embarque aussi le backend de démo, le wasm sql.js et les fixtures, car `api_call` bascule selon un argument `target` à l'exécution (`api.ts:93-122`) (F-21) |
| Injection SQL | OK | Les colonnes de tri viennent de listes autorisées (`list.ts`, `list.rs`). Les identifiants interpolés sont des unions typées ou passent par `assertIdentifier`. Tout le reste est lié par paramètres. |
| Uniquement les runes Svelte 5 | OK | Aucun `export let`, `$:`, `on:` ni `<slot>`. `svelte/store` est encore utilisé pour l'i18n (`i18n/index.ts:1`) et lu avec `get()` (`admin/save.ts`, `admin/schedules.ts`). C'est autorisé, mais un store à runes `.svelte.ts` serait plus cohérent (P2). |
| Style uniquement Bootstrap | en grande partie | Aucun autre framework CSS ni bloc `<style>`. Il y a 19 attributs `style=` en ligne (`ConfirmModal.svelte:24,33`, `CalendarModal.svelte:43,53`, `EquipmentField.svelte:41,42,61`, `admin/+layout.svelte:63,126`, ...). Certains ont des équivalents en utilitaires Bootstrap (`text-wrap`, `z-*`, `mw-*`). Les modales sont faites à la main au lieu d'utiliser `.modal`/`.modal-dialog` de Bootstrap (F-22). |
| i18n | OK | `en.json` et `fr.json` ont les mêmes 375 clés et les mêmes `{params}` (vérification scriptée). Chaque clé référencée statiquement existe. Chaînes en dur : `aria-label="breadcrumb"` (`Breadcrumb.svelte:9`) et le message en anglais de `api.ts:103` (F-23). Les clés de l'ancien plan sont conservées (OQ-031). |
| `{@html}` | OK | Uniquement des chaînes de traduction avec des paramètres générés par l'application (`LoginPage.svelte:82`, `RegisterPage.svelte:72`, `PasswordRequestPage.svelte:40`, `EmailField.svelte:53`, où l'URL de connexion passe par `safeRedirect` et `encodeURIComponent`) |
| Schéma / migrations partagés | OK | `build.rs` embarque chaque `database/migrations/*.sql` ; le côté TS utilise `import.meta.glob` |
| Docs à jour | **obsolètes** | F-27 |

---

## 4. Sécurité

| Sujet | Résultat |
|---|---|
| Autorisation côté serveur | **OK, avec une faille.** Un balayage à l'exécution (section 6) a lancé les 74 commandes web en anonyme et en non-propriétaire. Toute commande non publique répond `unauthenticated` aux utilisateurs anonymes. Un non-propriétaire obtient `forbidden` ou `not_found` sur les ressources des autres et des listes restreintes (vides). **Faille : `create_scheduled_activity` accepte n'importe quel créneau** (F-04, reproduit : un visiteur a créé une proposition `pending_review` sur un créneau fermé d'un évènement non publié qui refuse les propositions, et la réponse contient le nom de cet évènement et le libellé du stand). |
| Limitation de débit | **Absente** sur `login`, `register`, `request_password_reset`, `submit_activity_to_slot` et `register_attendee` (les deux derniers créent des comptes et envoient des e-mails à n'importe quelle adresse) (F-05) |
| Liens dans les e-mails | **P0** : `services.ts:164` utilise `process.env.ORIGIN \|\| url.origin`. Sans `ORIGIN`, adapter-node construit `url.origin` à partir de l'en-tête `Host` (`build-web/server/adapter-node-handler.js:599-610`), et le README indique `ORIGIN` comme optionnel (`README.md:40`) (F-01). |
| Réinitialisation des données de production | **P0** : `reset_demo_data` n'a aucune restriction `targets` (`system.ts:22-25`) (F-02) |
| Cookie de session | `HttpOnly`, `SameSite=Lax`, `Path=/`, `Max-Age` 7 jours. `Secure` dépend de `url.protocol === 'https:'` (`services.ts:169`), ce qui n'est correct que si `ORIGIN` ou `PROTOCOL_HEADER` est bien défini. L'architecture exige `Secure` sans condition en production. Le Max-Age n'est pas renouvelé quand le serveur prolonge la session (F-13). |
| Gestion des sessions | Jeton opaque de 256 bits, stocké en SHA-256, renouvelé à la connexion (ancienne session supprimée), toutes les sessions supprimées lors d'une réinitialisation de mot de passe, utilisateurs non confirmés rejetés à chaque requête (`session.ts:250-282`). Bien. |
| CSRF | Le point d'accès uniquement JSON (415 sinon) plus SameSite=Lax suffit (`+server.ts:272-278` ; test `server.test.ts` « requires a JSON content type »). La déconnexion est en POST (OQ-036). |
| Fuites d'erreurs | Les erreurs internes sont journalisées et renvoyées sous forme d'un `internal` générique (`index.ts:225-231`, `+server.ts:306-311`, `error.rs:158`). Les messages `invalid_params` ne reprennent que les noms des arguments. |
| Hachage des mots de passe | scrypt N=2^14, r=8, p=1, sel de 16 octets, comparaison à temps constant, utilisateurs inconnus vérifiés contre un hachage factice. N est en dessous de la référence OWASP actuelle (2^17) et il n'y a pas de re-hachage à la connexion (F-14). `DUMMY_HASH` est le hachage `admin` des fixtures, et non un « mot de passe aléatoire » comme l'indique le commentaire (F-15). |
| Jetons de vérification/réinitialisation | Sélecteur + vérificateur, SHA-256 au repos, durée de vie d'1 h, usage unique (`tokens.ts`). Les jetons restent dans les URL des pages et la cible web ne définit aucun en-tête de sécurité (pas de CSP, `Referrer-Policy`, `frame-ancestors`, `nosniff`) (F-17). `request_password_reset` n'envoie le mail de façon synchrone que si le compte existe, ce qui révèle son existence par la mesure du temps (F-16). |
| Redirections ouvertes | Corrigé : `safeRedirect` (`paths.ts`) est appliqué à `?target=` (OQ-023/035) |
| Exposition de données publiques | `get_public_scheduled_activity` renvoie les propositions non acceptées (état, description de l'activité) des évènements publiés à quiconque possède l'id (`public.ts:311-345`) (F-18) |
| Capacités Tauri | `capabilities/default.json` n'accorde `core:default` qu'à `main` ; pas de fonctionnalité devtools en build release. Bien. |
| CSP Tauri | `"csp": null` (`tauri.conf.json:24`). Aucun contenu distant n'est chargé et `{@html}` n'affiche que des traductions, mais sans CSP tout script injecté obtient toutes les commandes en tant qu'admin local (y compris `reset_demo_data`) (F-09). |

---

## 5. Qualité du code

- Duplication : les pages new/edit des 8 entités (`routes/admin/*/new`, `*/[id]/edit`, 705 lignes au total)
  sont des quasi-copies (chargement, puis `saveAndRedirect`, `Breadcrumb`, `<XForm>`). Les pages de liste sont déjà
  factorisées (`CrudIndex`/`CrudTable`) et `EntityLoader` est partagé. Un `CrudEditPage` générique supprimerait
  l'essentiel du reste (F-24, P2).
- Accessibilité : les champs ont des libellés, `aria-invalid` et `aria-describedby`. Les tableaux ont une légende,
  `scope` et `aria-sort`. Les toasts utilisent `role=status/alert`, mais chaque toast crée sa propre région live
  (`Toasts.svelte:8-12`) au lieu d'annoncer via une région existante unique. Les modales faites à la main
  (`ConfirmModal.svelte`, `CalendarModal.svelte`) n'ont ni focus initial, ni piège de focus, ni restauration du focus, et
  `ConfirmModal` n'a pas d'`aria-labelledby`/`aria-describedby` (F-12). Les onglets de la page d'évènement n'ont pas de
  navigation aux flèches (F-28).
- Mobile (lecture du code) : la barre latérale admin se replie en dessous de `md` (`admin/+layout.svelte:123-128`). Les tableaux
  sont `table-responsive` avec les colonnes secondaires masquées (`d-none d-md-table-cell`). La barre de navigation publique
  se replie (`PublicNavbar.svelte:31-47`). Le conteneur du calendrier est en `overflow-auto`. Des onglets de jours et des grilles
  `col-12 col-lg` / `col-12 col-md` sont utilisés sur la page d'évènement. `ConfirmModal` se trouve sous la barre de navigation
  admin collante (z 100 contre 1020). Aucun problème bloquant par ailleurs.
- Concurrence : en TS, la vérification de chevauchement BR-008 et la vérification de programmation acceptée BR-009 s'exécutent hors de la
  transaction qui écrit (`time-slots.ts` `readTimeSlotPayload` puis `insertTimeSlot` ;
  `scheduled-activities.ts:217-228`). Avec un `await` entre la vérification et l'écriture, deux requêtes web concurrentes
  peuvent toutes deux passer (F-30, P2).
- Commentaires de code morts ou obsolètes : `hooks.server.ts:5-8` et `venues.ts:11` (mentionne un
  `venues.sqljs.test.ts` inexistant), voir F-27.
- Aucun `any` trouvé dans le code de production. Les erreurs sont typées (`BackendError`, `ApiError`, `AppError`).

---

## 6. Journal de vérification

Toutes les commandes ont été exécutées par le relecteur le 2026-12-14 depuis `/home/pierstoval/work/Conventionist/app`.
Un agent QA modifiait les tests en même temps ; les résultats ci-dessous sont ceux observés au moment de l'exécution.

| Commande | Résultat |
|---|---|
| `pnpm check` | exit 0 : `771 FILES 0 ERRORS 0 WARNINGS 0 FILES_WITH_PROBLEMS` |
| `pnpm lint` | exit 0 : « All matched files use Prettier code style! » |
| `pnpm test` | exit 0 : `Test Files 46 passed (46)`, `Tests 520 passed (520)` |
| `pnpm build:tauri` | exit 0 : adapter-static, « Wrote site to build » |
| `pnpm build:demo` | exit 0 : « Wrote site to build-demo » |
| `pnpm build:web` | exit 0 : adapter-node, `build-web/` |
| `cd src-tauri && cargo test` | exit 0 : `54 passed; 0 failed` (lib), 0 doc-tests |
| `cargo clippy --all-targets -- -D warnings` | exit 0 (sans la fonctionnalité `app`) |
| `cargo clippy --features app -- -D warnings` | **exit 101** : `glib-2.0` introuvable par pkg-config (environnement). Le shell Tauri n'est **pas vérifié**. |
| Analyse du bundle statique : `grep -rl` de `node:crypto`, `node:sqlite`, `nodemailer`, `scrypt`, `DUMMY_HASH`, `conventionist_session`, `MAILER_DSN`, `process.env` dans `build/` et `build-demo/` | Seuls `node:sqlite` (dans un commentaire SQL de migration) et `scrypt` (hachages de mots de passe des fixtures) correspondent, tous deux dans `DGooyNaa.js` / `hhcIagSi.js`. Aucun code serveur. |
| Origine et limite de corps d'adapter-node (`build-web/server/adapter-node-handler.js:534,599-610`) | L'origine se rabat sur l'en-tête `Host` ; `BODY_SIZE_LIMIT` vaut `512K` par défaut |
| Balayage d'autorisation ad hoc (script temporaire, non commité) : `ssrLoadModule` de Vite + `node:sqlite` en mémoire + fixtures de démo, chaque entrée de `serverCommands` exécutée en anonyme et en `visitor` avec des ids non possédés | Anonyme : toutes les commandes non publiques répondent `unauthenticated`. Visiteur : `forbidden` sur get/update/delete/copy/accept/reject d'éléments non possédés et sur l'administration des utilisateurs ; listes restreintes ; `get_calendar_data` donne `not_found`. |
| Reproduction ad hoc de F-04 (même harnais) | `create_scheduled_activity` en tant que `visitor` sur le créneau `cf377cb5-…` (`is_open=0`), avec TDC passé en non publié et propositions interdites, a renvoyé 200 et une programmation `pending_review` exposant `event_name` et `booth_label`. |
| Scripts de registre et de parité (noms, accès, clés i18n, usage de `Permission` par domaine) | Voir section 2. Aucune différence hormis celles listées. |

---

## 7. Liste d'actions par priorité

### P0 : bloquant

| # | Constat | Emplacement | Responsable | Correction attendue |
|---|---|---|---|---|
| F-01 | Liens des e-mails de réinitialisation et de vérification construits à partir de l'en-tête `Host` de la requête quand `ORIGIN` n'est pas défini, ce qui permet l'empoisonnement du lien de réinitialisation et la prise de contrôle de compte | `src/lib/server/services.ts:164`, `src/lib/server/commands/auth.ts:43-45`, `README.md:40` | svelte-developer | Exiger `ORIGIN` sur la cible web : échouer au démarrage ou dans `getDatabase`/les hooks s'il manque en production. Ne jamais utiliser `url.origin` pour les liens d'e-mail. Le documenter comme obligatoire. Ajouter un test. |
| F-02 | `reset_demo_data` est exposé sur la cible web : il efface les données et recrée `admin`/`admin` (ROLE_ADMIN) et les autres comptes de fixtures | `src/lib/backend/commands/system.ts:22-25` | svelte-developer | `targets: ['demo', 'tauri']`, ou ne l'activer qu'avec un drapeau d'environnement explicite comme `DATABASE_SEED=demo`. Ajouter un test vérifiant que le registre web répond `unknown_command`. |
| F-03 | `ConfirmModal` (z-index 100) s'affiche sous `CalendarModal` (1050) et la barre de navigation collante (1020). Les confirmations Accepter, Refuser, Enregistrer le créneau et Supprimer du calendrier sont invisibles et non cliquables, et Échap ferme les deux. | `src/lib/components/ConfirmModal.svelte:24`, `src/lib/components/calendar/CalendarModal.svelte:43`, `CalendarPage.svelte:55-101`, `admin/schedules.ts:20` | svelte-developer | Donner à la boîte de confirmation le niveau d'empilement le plus élevé (z-index `.modal` de Bootstrap 1055+, ou fermer la modale du calendrier avant de confirmer). Empêcher les gestionnaires d'Échap de fermer les deux. Ajouter un test e2e ou d'ordre DOM. |

### P1 : fonctionnalité manquante, durcissement de sécurité, écart à la spec

| # | Constat | Emplacement | Responsable | Correction attendue |
|---|---|---|---|---|
| F-04 | `create_scheduled_activity` du back-office accepte n'importe quel créneau, contournant BR-017, OQ-026 et OQ-010 pour les non-admins et divulguant des données d'évènements non publiés | `src/lib/backend/commands/scheduled-activities.ts:198-230`, `src-tauri/src/commands/scheduled_activities.rs:220-261` | svelte-developer + rust-tauri-developer | Pour les non-admins, appliquer la même règle que `list_time_slot_options` (évènement possédé, ou publié + propositions autorisées + non fermé) ; sinon `forbidden` ou une violation. Ajouter un scénario partagé. |
| F-05 | Aucune limitation sur la connexion, l'inscription, la demande de réinitialisation de mot de passe ni la création publique de comptes (e-mails vers des adresses arbitraires) | `server/commands/auth.ts`, `backend/commands/public.ts:396-425` | svelte-developer | Limiteur par IP et par identifiant (à la manière du `login_throttling` de l'existant : 5 tentatives par minute), plus une limite sur les comptes créés automatiquement et les e-mails de vérification |
| F-06 | Limite de corps web de 512 Ko (défaut d'adapter-node) contre des plans de 5 Mo : HTTP 413 puis une erreur générique | `README.md` (tableau des variables d'environnement), `+server.ts` | svelte-developer | Documenter et définir `BODY_SIZE_LIMIT` (≥ 7M), ou vérifier `content-length` dans le point d'accès et renvoyer un `validators.image_too_large` traduit |
| F-07 | Les formulaires publics n'envoient pas `locale`, donc les comptes créés automatiquement sont toujours en `fr` et leur e-mail de vérification est en français (décision OQ-020) | `SubmitActivityPage.svelte:81`, `RegisterAttendeePage.svelte:70` | svelte-developer | Passer `locale: $locale`. Ajouter un test de composant. |
| F-08 | AUTH-012 manquant (locale de l'utilisateur non appliquée après la connexion ni au chargement de la session) ; `?lang=` de BR-048 non pris en charge | `stores/session.svelte.ts`, `LoginPage.svelte:33-41`, `i18n/index.ts` | svelte-developer | Appliquer `user.locale` quand aucune locale de route n'est présente ; prendre en charge `?lang=`. Sinon consigner l'écart dans la SPEC 7bis. |
| F-09 | `csp: null` dans Tauri | `src-tauri/tauri.conf.json:24` | rust-tauri-developer | `default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; font-src 'self'; connect-src ipc: http://ipc.localhost` (vérifier ce dont `@event-calendar` a besoin) |
| F-10 | Shell Tauri jamais compilé dans cette revue ; les icônes de bundle `icons/icon.icns` et `icons/icon.ico` sont référencées mais absentes, donc `tauri build` échoue sur macOS/Windows | `src-tauri/tauri.conf.json:31-37`, `src-tauri/icons/` | rust-tauri-developer | Générer les icônes (`pnpm tauri icon`). Ajouter un job CI avec WebKitGTK exécutant `cargo clippy --features app -D warnings` et `tauri build --debug`. |
| F-11 | Aucun scénario de contrat au niveau des commandes partagé entre TS et Rust (seulement `permissions.json`) ; Rust ne vérifie pas les titres des cartes publiques après le décalage de +8 h | `tests/contract/`, `src-tauri/src/commands/tests.rs:1394` | qa-tests-developer | Scénarios JSON (commande, ctx, paramètres, sous-ensemble de code/résultat attendu) exécutés par vitest sur les deux pilotes et par `cargo test`. Inclure les cas F-04 et F-02. |
| F-12 | Accessibilité des modales : pas de focus initial, de piège de focus ni de restauration du focus ; `ConfirmModal` n'a pas de nom accessible | `ConfirmModal.svelte:22-29`, `CalendarModal.svelte:41-49` | svelte-developer | Utiliser le balisage et la sémantique des modales Bootstrap (`aria-labelledby`, `aria-describedby`), donner le focus au bouton principal, piéger Tab, restaurer le focus à la fermeture |

### P2 : qualité, documentation, écarts mineurs

| # | Constat | Emplacement | Responsable |
|---|---|---|---|
| F-13 | `Secure` du cookie dépend du protocole de la requête ; Max-Age non renouvelé par la session glissante ; `clearSessionCookie` sans attributs correspondants ; sessions expirées jamais purgées en masse | `server/auth/session.ts:288-300`, `services.ts:169` | svelte-developer |
| F-14 | scrypt N=2^14 (en dessous de l'OWASP 2^17) ; pas de re-hachage quand les paramètres changent | `server/auth/password.ts:307-310` | svelte-developer |
| F-15 | `DUMMY_HASH` est le hachage `admin` des fixtures, et non un hachage aléatoire comme l'indique le commentaire | `server/commands/auth.ts:34-36` | svelte-developer |
| F-16 | Le temps de réponse de `request_password_reset` révèle si le compte existe (mail envoyé de façon synchrone) | `server/commands/auth.ts:190-204`, `mailer.ts` | svelte-developer |
| F-17 | Jetons de réinitialisation/vérification conservés dans les URL ; aucun en-tête de sécurité sur la cible web (CSP, Referrer-Policy, frame-ancestors, nosniff) | `routes/(public)/[locale=locale]/reset-password/+page.svelte`, `hooks.server.ts` | svelte-developer |
| F-18 | `get_public_scheduled_activity` expose les propositions non acceptées | `backend/commands/public.ts:311-345`, `public.rs` `load_public_schedule` | svelte-developer + rust-tauri-developer |
| F-19 | Écart BR-005 (slug non régénéré lors d'un renommage) non couvert par une OQ/décision | `events.ts` `updateEvent`, `docs/SPEC.md` 7bis | orchestrateur / svelte-developer (doc) |
| F-20 | Divergences mineures Rust/TS a–f (section 2) | voir section 2 | rust-tauri-developer (b, d, e, f), svelte-developer (a, c) |
| F-21 | Le bundle front-end tauri embarque le backend de démo + le wasm sql.js + les fixtures | `src/lib/api.ts:93-122` | svelte-developer (brancher sur la constante `__APP_TARGET__` pour que Vite élimine la branche morte) |
| F-22 | 19 attributs `style=` en ligne ; modales faites à la main au lieu de `.modal` de Bootstrap | liste en section 3 | svelte-developer |
| F-23 | `aria-label="breadcrumb"` non traduit ; message en anglais dans `api.ts:103` ; une région live par toast | `crud/Breadcrumb.svelte:9`, `api.ts:103`, `Toasts.svelte:8-12` | svelte-developer |
| F-24 | Pages new/edit dupliquées (~705 lignes) | `routes/admin/*/new`, `routes/admin/*/[id]/edit` | svelte-developer |
| F-25 | Suppression par lot ADM-023 absente ; les URL admin n'ont pas le préfixe `/{locale}` (ADM-001). Consigner les deux comme écarts ou les implémenter. | `crud/CrudTable.svelte`, `routes/admin/` | svelte-developer / orchestrateur |
| F-26 | L'e-mail « strict » de BR-055 est approché par un motif simple (accepte `a"b@x.y`), dans les deux backends | `validation.ts:58`, `validation.rs:77-87` | svelte-developer + rust-tauri-developer |
| F-27 | Docs obsolètes : COMMANDS.md:11-13 (fait référence à une colonne de statut Rust inexistante), :141 (note sur `load_demo_data`, déjà exposé sous le nom `reset_demo_data`), :484 (règle Secure) ; README.md:49-50 (« Login/registration pages come with the auth work ») ; la section « Where things are » du README ne liste que CrudTable/CrudForm ; `hooks.server.ts:5-8` ; `venues.ts:11` (`venues.sqljs.test.ts` n'existe pas) | comme listé | svelte-developer, rust-tauri-developer (colonne de statut Rust) |
| F-28 | Les onglets de jours de la page d'évènement n'ont pas de navigation aux flèches (motif ARIA tabs) ; changement de mise en page PUB-004 non documenté | `public/EventPage.svelte:75-90` | svelte-developer |
| F-29 | Largeur/hauteur du plan fournies par le client et non vérifiées ; type MIME non vérifié par rapport aux octets magiques (sans danger dans `<img>`) | `validation.ts:78-105`, `validation.rs:107-150` | svelte-developer + rust-tauri-developer |
| F-30 | Les vérifications de chevauchement (BR-008) et de programmation acceptée (BR-009) s'exécutent hors de la transaction d'écriture en TS | `time-slots.ts` create/update, `scheduled-activities.ts:217-228` | svelte-developer |
