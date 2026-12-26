# Commandes du backend — le contrat

> **Archive.** Ce document décrit une version de Conventionist dont le code a été supprimé du dépôt
> (dernier état : commit `bef2e56`). Il ne décrit pas l'application actuelle : voir
> `docs/FUNCTIONAL-SPECS.md`, `docs/ARCHITECTURE.md` et `docs/API-CONTRACT.md`.

Tout accès aux données depuis l'interface passe par `api_call<T>(command, params)` (`src/lib/api.ts`). Chaque commande
ci-dessous existe, avec les mêmes nom, paramètres, résultat et erreurs, dans :

- le **backend TS** (`src/lib/backend/commands/*.ts`, registre `src/lib/backend/commands/index.ts`),
  utilisé par la cible `demo` (dans le navigateur, sql.js) et la cible `web`
  (`POST /api/commands/{name}`, node:sqlite) ;
- le **backend Rust** (`src-tauri/src/commands/*.rs`), utilisé par la cible `tauri` via `invoke()`.

Légende du statut : ✅ implémentée dans les **deux** backends (TS, testée sur node:sqlite + sql.js, et Rust).
Toutes les commandes partagées de ce document sont ✅ ; les commandes réservées au web (§8, §9)
n'existent qu'en TS, et `reset_demo_data` que sur les cibles locales (tauri, demo).

Les règles fonctionnelles sont référencées par leur identifiant SPEC (`BR-xxx`, `OQ-xxx` dans `docs/SPEC.md`).

---

## 1. Conventions

### 1.1 Noms et paramètres

- Les noms de commandes sont des verbes en `snake_case` : `list_*`, `get_*`, `create_*`, `update_*`, `delete_*`, puis
  des verbes métier (`accept_scheduled_activity`, ...).
- Les paramètres de premier niveau sont en **camelCase** (Tauri convertit les arguments Rust `venue_id` en `venueId`) : les identifiants sont
  `<entity>Id` (`venueId`, `eventId`, ...).
- Les objets de données sont passés dans **`payload`** et gardent des champs en **snake_case**, exactement les
  types `*Payload` de `src/lib/types.ts` (Rust : structs `#[derive(Deserialize)]` en snake_case).
- `update_*` prend `{ <entity>Id, payload }` avec le payload **complet** (sémantique PUT). Exception :
  `update_venue` permet d'omettre `payload.map_image` pour conserver le plan actuel.
- Les dates-heures circulent sous forme de chaînes d'heure locale `YYYY-MM-DDTHH:mm:ss` (sans fuseau horaire, `HH:mm` accepté
  en entrée). Elles sont stockées au format `YYYY-MM-DD HH:MM:SS`.
- Champs texte optionnels : `null`, absent, `""` et espaces sont tous stockés comme `NULL` ; toutes les chaînes
  sont nettoyées des espaces de début et de fin. Longueur maximale 255 pour les colonnes VARCHAR (`validators.too_long`).
- Références d'identifiants dans les payloads (`venue_id`, `event_id`, ...) : absente/vide → violation
  `validators.required` (texte « Please select a value. » : chaque usage de cette clé est une liste déroulante, Q-21) ;
  identifiant inconnu → violation `validators.not_found` sur ce champ ; existant mais
  non modifiable par l'utilisateur → `forbidden` (OQ-004). Identifiants de premier niveau (`eventId`, ...) → `not_found`.
- Dates-heures dans les payloads : absente, `null`, `""` ou vide → `validators.datetime_blank` (QUIRKS-1
  Q-21 ; avant : `datetime_invalid`) ; une chaîne non vide impossible à analyser → `validators.datetime_invalid`.
  `starts_at >= ends_at` (BR-006) → deux violations : `starts_at` `validators.starts_before_ends` et
  `ends_at` `validators.ends_after_starts`.
- Messages de validation (Q-21, harmonisés) : texte/nom vide → `validators.name_blank` (« Please enter
  a name »), liste/identifiant vide → `validators.required` (« Please select a value. »), date vide →
  `validators.datetime_blank` (« Please enter a date and time. »), e-mail vide →
  `validators.email_blank`, nom d'utilisateur vide → `validators.username_blank`, mot de passe vide →
  `validators.password_blank` ; une valeur présente mais incorrecte garde sa clé `*_invalid` /
  `too_long` / `integer_*`.
- Entiers positifs ou nuls optionnels (`max_number_of_participants`) : `null`/absent → `null` ; un
  nombre JSON qui n'est pas un entier ≥ 0 → `validators.integer_invalid` ; tout autre type JSON →
  `invalid_params`.
- Équipement (BR-037) : objet JSON `{ name: quantity }`, `null`/absent → `{}` ; noms nettoyés des espaces ;
  un nom vide ou de plus de 255 caractères, ou une quantité qui n'est pas un entier ≥ 0 → une seule violation
  `validators.equipment_invalid` sur le champ (entrées invalides écartées) ; une valeur qui n'est pas un objet →
  `invalid_params`.
- Les booléens ayant une valeur par défaut BR-051 peuvent être omis (valeurs par défaut ci-dessous) ; une valeur non booléenne → `invalid_params`.
- `creator_ids` (payloads Venue/Event/Activity) : identifiants d'utilisateurs inconnus → violation
  `validators.user_not_found` ; un auteur non administrateur est toujours ajouté (BR-024, également à la mise à jour : OQ-007).
- Une violation avec `field: ""` concerne le formulaire entier (erreur globale de formulaire de l'ancienne application).
- Adresses e-mail (BR-055 « stricte », F-26 ; tout champ `email` / `contact_email`) : après nettoyage des espaces,
  ASCII uniquement, au plus 254 caractères, exactement un `@` ; partie locale de 1 à 64 caractères, un dot-atom :
  des atomes `[A-Za-z0-9!#$%&'*+/=?^_`{|}~-]+` séparés par des points simples (pas de point initial, final ni
  double, pas de guillemets, pas d'espaces) ; domaine : au moins deux libellés séparés par des points, chaque libellé
  comptant 1 à 63 caractères de `[A-Za-z0-9-]` sans commencer ni finir par `-`. Expression régulière utilisée en TS :
  ``^[A-Za-z0-9!#$%&'*+/=?^_`{|}~-]+(\.[A-Za-z0-9!#$%&'*+/=?^_`{|}~-]+)*@[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?)+$``
  plus les deux contrôles de longueur. Échec → `validators.email_invalid`.
- `delete_*` d'une entité qui a encore des enfants → `conflict` `errors.delete_has_dependents`
  (D-3 OQ-016), vérifié explicitement avant la suppression. L'erreur porte **`blocking:
  DeleteBlocker[]`** (QUIRKS-1 Q-23) : `{ kind, count }` pour chaque type d'enfants dont le nombre est
  non nul, dans cet ordre : `delete_venue` → `floor` (ses étages), `event` (événements accueillis) ;
  `delete_floor` → `room` ; `delete_room` → `booth` ; `delete_booth` → `time_slot`, `volunteer_post` ;
  `delete_event` → `time_slot`, `volunteer_team`, `volunteer` ; `delete_time_slot` →
  `scheduled_activity`, `volunteer_shift` ; `delete_activity` → `scheduled_activity` ; module
  bénévoles (§12) : `delete_volunteer_team` → `volunteer_post` ; `delete_volunteer_post` →
  `volunteer_shift` ; `delete_volunteer_shift` → `volunteer_assignment` (confirmées + en liste d'attente) ;
  `delete_volunteer` → `volunteer_assignment` (uniquement celles avec arrivée pointée). Les autres erreurs n'ont pas de
  clé `blocking`.
- Suppression par lot des listes du back-office (ADM-023, SPEC D-5) : une commande générique `delete_many`
  (§10) qui exécute le `delete_*` de l'entité pour chaque identifiant.
- Les résultats sont les types de `src/lib/types.ts` (Rust `src-tauri/src/models.rs`, serde en snake_case).
  `delete_*` et les autres commandes « void » renvoient `null`.

### 1.2 Listes

Toute commande `list_*` accepte `ListParams` et renvoie `Paginated<T>` :

| Paramètre | Type | Défaut | Règle |
|---|---|---|---|
| `page` | entier | 1 | `< 1` → 1 |
| `perPage` | entier | 20 | borné à 1..100 |
| `sort` | chaîne | selon la commande | doit être l'une des clés de tri de la commande, sinon `invalid_params` |
| `direction` | `"asc" \| "desc"` | selon la commande | sinon `invalid_params` |
| `search` | chaîne | `""` | nettoyée des espaces ; chaque mot doit correspondre à l'une des colonnes listées, sans tenir compte de la casse ni des accents (voir « Recherche » ci-dessous) |

`Paginated<T> = { items: T[], total: number, page: number, per_page: number }`. Le tri se termine toujours
par la clé primaire pour des pages stables. Les tris de texte utilisent `COLLATE NOCASE`.

**Recherche (QUIRKS-1 Q-16, `src/lib/backend/search.ts`)** — identique dans les trois backends :

1. le `search` nettoyé est découpé sur les suites d'espaces blancs (JS `/\s+/u` ; Rust
   `split(is_js_whitespace)`), termes vides écartés ; aucun terme → aucun filtre ;
2. chaque terme doit correspondre (**ET**), dans au moins une des colonnes de recherche de la commande (**OU**) ;
3. un terme correspond à une colonne quand `search_fold(column) LIKE '%' || <escaped search_fold(term)> || '%'
   ESCAPE '\'` (`\`, `%`, `_` du terme normalisé préfixés par `\`) ; une colonne `NULL` ne correspond jamais ;
4. `search_fold(text)` est une fonction scalaire SQL enregistrée sur chaque connexion (node:sqlite
   `db.function('search_fold', { deterministic: true }, …)`, sql.js `db.create_function`, rusqlite
   `create_scalar_function("search_fold", 1, SQLITE_DETERMINISTIC | SQLITE_UTF8, …)`) :
   `NULL` → `NULL` ; les nombres sont d'abord convertis en leur texte décimal ; puis
   a. **NFKD** Unicode (`unicode_normalization::UnicodeNormalization::nfkd`) ;
   b. suppression de toute marque combinante, General_Category `M` = Mn | Mc | Me (JS `/\p{M}/gu`, Rust
      `unicode_normalization::char::is_combining_mark`) ;
   c. passage complet en minuscules Unicode (`toLowerCase()`, Rust `str::to_lowercase`) ;
   d. remplacement de `æ`→`ae`, `œ`→`oe`, `ß`→`ss`, `ø`→`o`, `đ`→`d`, `ł`→`l`.
   Ex. `"ÉTAGE Ça Œuvre Straße Łódź"` → `"etage ca oeuvre strasse lodz"`, `"ﬁnal ＡＢＣ x²"` →
   `"final abc x2"`.

Ainsi `bulk 1` trouve « Bulk activity 01 » et `activite jeu` trouve « Activité de jeu ».

**Périmètre de propriété** (surcharges `createIndexQueryBuilder` de l'ancienne application) : pour les non-administrateurs, les listes ne renvoient que
ce que l'utilisateur possède (voir §1.4) ; les administrateurs voient tout.

### 1.3 Erreurs

Tout backend échoue avec `{ code, message, violations?, blocking? }` (TS `BackendError`, Rust
`CommandError` sérialisée de la même façon ; `blocking` uniquement sur les conflits de `delete_*`, §1.1 ; `api_call` les transforme en `ApiError` avec un
`status` de type HTTP). `message` est une clé i18n quand c'est possible.

| `code` | HTTP (web) | Quand |
|---|---|---|
| `invalid_params` | 400 (415 pour un corps non JSON) | paramètres de mauvais type / absents / clé de tri inconnue. Le message est technique (non affiché aux utilisateurs). |
| `unauthenticated` | 401 | la commande exige un utilisateur, absent du contexte (web uniquement) |
| `forbidden` | 403 | permission refusée (§1.4) |
| `not_found` | 404 | l'identifiant n'existe pas (`errors.not_found`) |
| `unknown_command` | 404 | commande inexistante pour cette cible |
| `conflict` | 409 | conflit métier (ex. `errors.delete_has_dependents` + `blocking`, `errors.schedule_conflict`) |
| `already_registered` | 409 | `register_attendee` : l'utilisateur courant est déjà inscrit à cette activité (BR-031, QUIRKS-1 Q-03), message `event.error.already_registered_to_activity` |
| `validation_failed` | 422 | règles du payload ; `violations: { field, message, params? }[]`, `field` = nom du champ du payload, `message` = clé `validators.*` |
| `too_many_requests` | 429 | **web uniquement**, levée par le point d'accès HTTP avant l'exécution de la commande (limitation de débit, voir §9 « Limitation de débit ») ; message `errors.too_many_requests`, en-tête `Retry-After` en secondes. Jamais produite par les commandes TS elles-mêmes ni par Rust. |
| `internal` | 500 | tout cas inattendu (`errors.internal`, détails uniquement dans les journaux du serveur) |

Côté client uniquement (`ApiError.code`, jamais envoyé par un backend) : `network` (serveur injoignable) et
`payload_too_large` (HTTP 413 provenant du `BODY_SIZE_LIMIT` d'adapter-node, message
`errors.payload_too_large`, F-06).

Les contrôles se font dans cet ordre : barrière d'accès (registre) → analyse des paramètres → existence (`not_found`)
→ permission (`forbidden`) → validation → conflits métier. (Les commandes `delete_*` réservées aux administrateurs répondent
`forbidden` avant `not_found` à cause de la barrière d'accès.)

Les erreurs de contrainte SQLite non anticipées par une commande deviennent `conflict` (clé étrangère →
`errors.delete_has_dependents`, unicité → `errors.conflict`) : les relations Doctrine de l'ancienne application n'ont pas
de `ON DELETE`, donc supprimer un parent qui a des enfants échoue (BR-054).

### 1.4 Accès et permissions

La colonne **Accès** est la barrière du registre : `public` (tout le monde, anonymes compris), `user` (authentifié),
`admin` (`ROLE_ADMIN`). Les règles fines viennent de `src/lib/backend/permissions.ts` (Rust
`src-tauri/src/permissions.rs`), testées par la matrice partagée `tests/contract/permissions.json` :

- les administrateurs peuvent tout faire ;
- les `*.delete` des lieux/étages/salles/stands, événements, activités, créneaux, activités programmées,
  ainsi que toute la gestion des utilisateurs sont **réservés aux administrateurs** (voters `CAN_DELETE_*` de l'ancienne application, OQ-008 résolue : la
  suppression d'activité est aussi réservée aux administrateurs) ;
- `venue.create`, `event.create`, `activity.create` : tout utilisateur authentifié ; un créateur non administrateur est
  ajouté aux créateurs (BR-024 ; **y compris pour les lieux**, ce qui résout OQ-003) ;
- consultation/modification : créateurs uniquement. Les étages/salles/stands utilisent les créateurs de leur lieu, les créneaux ceux de leur événement
  (BR-023). Les failles « any* » de l'ancienne application (OQ-002) sont fermées : `get_*`/`update_*` vérifient la propriété ;
- activités programmées : visibles par leur auteur et par les créateurs de l'événement ; acceptation/refus par les
  créateurs de l'événement tant que l'état peut changer (`CAN_VALIDATE_SCHEDULE`, désormais appliqué : OQ-001).

Contrôles fins utilisés par les commandes (tous via `permissions.ts` ; aucune nouvelle permission n'a été
ajoutée à la matrice partagée) :

| Groupe de commandes | Contrôle |
|---|---|
| consultation / modification des étages/salles/stands | `venue.view` / `venue.edit` avec les créateurs du lieu |
| consultation / modification des événements | `event.view` / `event.edit` avec les créateurs de l'événement |
| consultation / modification / création des créneaux | `time_slot.view` / `time_slot.edit` / `event.edit` avec les créateurs de l'événement |
| consultation d'une activité programmée | `scheduled_activity.view` (créateurs de l'événement + auteur de la proposition) |
| acceptation / refus | `event.edit` avec les créateurs de l'événement (propriété ; la partie « état » de `CAN_VALIDATE_SCHEDULE` est signalée en `conflict`, voir §5.2) |
| création d'une activité programmée | `activity.view` sur l'activité |

**Cibles** : dans `tauri` et `demo`, chaque commande s'exécute en tant qu'administrateur local intégré
(`LOCAL_USER` dans `src/lib/backend/context.ts`, identifiant `00000000-0000-4000-8000-000000000001`, inséré
avec `INSERT OR IGNORE` au démarrage par chaque backend local). Les commandes marquées **web** uniquement ne sont
pas enregistrées ailleurs (`unknown_command`).

---

## 2. Système et tableau de bord

| Commande | Paramètres | Résultat | Erreurs | Accès | Cibles | Statut |
|---|---|---|---|---|---|---|
| `current_user` | — | `CurrentUser \| null` | — | public | toutes (local : `LOCAL_USER`) | ✅ |
| `reset_demo_data` | — | `null` | — | admin | **tauri, demo uniquement** (F-02 : jamais enregistrée sur la cible web, qui répond `unknown_command` ; une base web n'est initialisée qu'une seule fois, à sa création, avec `DATABASE_SEED=demo`) | ✅ |
| `get_dashboard` | — | `DashboardData` | — | user | toutes | ✅ |

`reset_demo_data` : en une seule transaction, supprime les lignes de chaque table de
`database/fixtures/demo.json` (enfants d'abord ; pour `users`, uniquement les utilisateurs des fixtures), puis charge les
fixtures (format : `database/fixtures/README.md`). Les utilisateurs absents des fixtures et leurs
sessions sont conservés.

**Fixtures (D-3 OQ-032, QUIRKS-1 Q-06)** : l'événement « TDC 2025 » (slug `tdc-2025`) a été renommé
**« TDC »** (slug **`tdc`**) : ses dates sont relatives au jour d'initialisation, donc une année dans son nom était
fausse la plupart du temps. Tous les créneaux de `demo.json` ont été décalés de +8 h et le créneau ouvert
`e466073c-…` (stand « Public ») va désormais de `$today+101d 15:00 → 19:00`, afin que les fixtures respectent
BR-007/BR-008 (un test le vérifie). Vue publique de `tdc` : toujours 8 cartes, la 4ᵉ « Visitor activity
12:00 - 13:00 », la 6ᵉ « Concert 11:00 - 15:00 ». Détails dans `database/fixtures/README.md`.

`get_dashboard` (ADM-002, OQ-028 : mêmes cartes pour tout le monde) : comptages restreints comme les listes (administrateur :
tout) — `events` (possédés), `upcoming_events` (possédés, seuil BR-022), `venues` (possédés),
`activities` (possédées), `time_slots` (des événements possédés), `scheduled_activities` = comptages `{created,
pending_review, rejected, accepted}` des programmations visibles par l'utilisateur (proposées par lui
ou relevant d'événements possédés), `users` = nombre total de lignes utilisateur pour les administrateurs **sur la cible web uniquement** ;
`null` pour les non-administrateurs et **toujours `null` sur les cibles locales** (tauri, demo : pas de gestion des utilisateurs
là-bas, QUIRKS-1 Q-32).

**Initialisation web (QUIRKS-1 Q-34)** : `DATABASE_SEED=demo` charge uniquement les fixtures ; la ligne de
l'administrateur local intégré (`LOCAL_USER`) n'est jamais créée dans une base web (cibles locales uniquement).

---

## 3. Lieux, étages, salles, stands

### 3.1 Lieux (implémentation de référence : `src/lib/backend/commands/venues.ts`)

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `list_venues` | `ListParams` — tris `name`, `city`, `created_at`, `updated_at` ; par défaut `created_at desc` (tri par défaut de l'ancienne application) ; recherche sur `name`, `city`, `address1`, `zip_code`, `country` | `Paginated<VenueListItem>` (sans données de plan ; `has_map`, `floors_count`) | `invalid_params` | user (restreint à `venue_creators`) | ✅ |
| `get_venue` | `venueId` | `Venue` (avec `creator_ids`, `creators: Ref[]`, `floors: Ref[]` triés par nom) | `not_found`, `forbidden` | user (`venue.view`) | ✅ |
| `create_venue` | `payload: VenuePayload` | `LayoutSaveResult<Venue>` (`Venue` + `kept: []`) | `validation_failed`, `invalid_params`, `conflict` | user (`venue.create`) | ✅ |
| `update_venue` | `venueId`, `payload: VenuePayload` | `LayoutSaveResult<Venue>` (`Venue` + `kept`, voir ci-dessous) | `not_found`, `forbidden`, `validation_failed` | user (`venue.edit`) | ✅ |
| `delete_venue` | `venueId` | `null` | `forbidden`, `not_found`, `conflict` (`errors.delete_has_dependents` quand des étages ou des événements y font référence) | admin | ✅ |
| `copy_venue` | `venueId`, `name` (nom de la copie) | `Venue` (la copie) | `not_found`, `forbidden`, `validation_failed` (`name`) | user (`venue.edit` sur la source) | ✅ |

Validation (`VenuePayload`) : `name` obligatoire (`validators.name_blank`) ; chaque texte ≤ 255 ;
`contact_email` e-mail valide s'il est renseigné (`validators.email_invalid`) ; `map_image` : `null`/`""` supprime
le plan, sinon une URL `data:image/(jpeg|png|gif);base64,...` (`validators.image_invalid`), ≤ 5 Mo
une fois décodée (`validators.image_too_large`, `{max}`). Les octets décodés doivent commencer par le nombre
magique du type déclaré (F-29 : PNG `89 50 4E 47 0D 0A 1A 0A`, GIF `GIF87a`/`GIF89a`, JPEG
`FF D8 FF`), sinon `validators.image_invalid`. Dimensions : quand l'en-tête est lisible (PNG : largeur/hauteur
IHDR, u32 gros-boutiste aux octets 16..24 ; GIF : largeur/hauteur logiques de l'écran, u16 petit-boutiste
aux octets 6..10 ; JPEG : premier marqueur SOF0..SOF15 hors DHT `C4`, JPG `C8`, DAC `CC`, hauteur puis
largeur en u16 gros-boutiste aux positions 5..9 du segment), ce sont les dimensions **de l'image** qui sont stockées et
les `map_width`/`map_height` du client sont ignorées ; sinon les valeurs du client sont utilisées. Dans
les deux cas elles doivent être ≥ 1 (`validators.map_dimensions_invalid`). `map_mime_type` est déduit de
l'URL data (BR-040).
`created_at`/`updated_at` proviennent de l'horloge du contexte (BR-004).

Créateurs (OQ-003) : `payload.creator_ids` optionnel. Création : absent → `[]` pour les administrateurs, `[author]` pour
les non-administrateurs ; présent → la liste (+ auteur non administrateur). Mise à jour : absent → créateurs inchangés ; présent →
remplacés (+ auteur non administrateur).

**Modification imbriquée de l'agencement (ADM-004, BR-039, D-3 OQ-016)** — `payload.floors?: NestedFloorPayload[]`,
`FloorPayload.rooms?: NestedRoomPayload[]`, `RoomPayload.booths?: NestedBoothPayload[]`
(types dans `src/lib/types.ts`, implémentation `src/lib/backend/commands/layout.ts`) :

- une liste **absente** laisse ces enfants intacts ;
- une liste **présente** est la liste complète des enfants : un élément avec `id` met à jour cet enfant
  (il doit appartenir au même parent, sinon violation `validators.not_found` sur `<path>.id`, ex.
  `floors.0.id` ; un identifiant listé deux fois est aussi signalé), un élément sans `id` (ou `null`) en crée
  un, les enfants existants absents sont **supprimés avec leurs propres enfants** ;
- **QUIRKS-1 Q-13** (conforme au texte d'aide du formulaire) : un enfant absent dont la sous-arborescence contient un stand utilisé
  par un créneau est **conservé en entier** (lui-même, ses salles et stands, utilisés ou non) au lieu d'être
  supprimé, et le reste de l'enregistrement se poursuit (plus de `conflict`). Chaque élément conservé est signalé dans
  la propriété **`kept: KeptLayoutItem[]`** du résultat = `{ kind: 'floor'|'room'|'booth', id, name, label,
  reason: 'used_by_time_slots', time_slots_count }` (`label` : étage `"<venue> - <floor>"`, salle
  `"<venue> - <floor> - <room>"`, stand libellé BR-050 ; noms tels que stockés après la mise à jour, donc un
  lieu renommé affiche son nouveau nom ; `time_slots_count` = nombre de créneaux sur les stands de la
  sous-arborescence conservée). Ordre : les suppressions sont traitées niveau par niveau en parcourant le payload —
  d'abord les étages absents du lieu (étages existants dans l'ordre de `rowid`), puis pour chaque étage listé
  (ordre du payload) ses salles absentes (ordre de `rowid`), puis pour chaque salle listée ses stands absents —
  et `kept` les liste dans cet ordre de traitement. Clés du résultat : les clés de l'entité + `kept` (toujours
  présente, `[]` quand rien n'a été conservé, et pour `create_*`) ;
- validation des éléments : `name` obligatoire ; stands comme `create_booth` (`allow_attendee_registration`
  vaut `true` par défaut) ; les champs des violations utilisent des chemins pointés : `floors.1.rooms.0.booths.2.name` ;
- ordre : validation du payload (toutes les violations) → vérification de l'appartenance des identifiants (violations) → écritures
  (suppressions d'abord, puis mises à jour/insertions, dans l'ordre du payload).

`copy_venue` (BR-038) : une seule transaction ; nouveaux identifiants pour le lieu, ses étages, salles et stands (copiés
dans l'ordre d'insertion/de `rowid`) ; la copie est nommée d'après le paramètre `name` (l'interface envoie
`venue.name + $t('venue.copy.suffix')`, donc le suffixe suit la langue de l'utilisateur ; validé comme
`payload.name`) ; adresse, contacts, plan, créateurs et champs des stands (nom, nombre maximal de participants,
équipement, allow_attendee_registration) copiés ; horodatages = maintenant. Les événements et les créneaux ne sont pas
copiés.

### 3.2 Étages (`floors.ts`)

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `list_floors` | `ListParams` + filtre `venueId` optionnel — tris `name`, `venue_name` ; par défaut `name asc` ; recherche sur le nom de l'étage et le nom du lieu | `Paginated<Floor>` (avec `rooms`) | `invalid_params` | user (restreint via `venue_creators`) | ✅ |
| `get_floor` | `floorId` | `Floor` (avec `rooms: Ref[]` triées par nom) | `not_found`, `forbidden` | user (`venue.view` sur son lieu) | ✅ |
| `create_floor` | `payload: FloorPayload` (+ `rooms` imbriquées) | `LayoutSaveResult<Floor>` | `validation_failed` (`name` ; `venue_id` obligatoire/introuvable), `forbidden` (`venue.edit` sur le lieu cible) | user | ✅ |
| `update_floor` | `floorId`, `payload: FloorPayload` | `LayoutSaveResult<Floor>` (suppressions imbriquées : éléments conservés, Q-13) | `not_found`, `forbidden`, `validation_failed` ; **`venue_id` ne peut pas changer** (champ désactivé en modification dans l'ancienne application) : une valeur différente → `validators.cannot_change` sur `venue_id` | user (`venue.edit`) | ✅ |
| `delete_floor` | `floorId` | `null` | `forbidden`, `not_found`, `conflict` (a des salles) | admin | ✅ |

### 3.3 Salles (`rooms.ts`)

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `list_rooms` | `ListParams` + `floorId`, `venueId` optionnels — tris `name`, `floor_name`, `venue_name` ; par défaut `name asc` ; recherche sur les noms de salle, d'étage et de lieu | `Paginated<Room>` (avec `booths`) | `invalid_params` | user (restreint via le lieu) | ✅ |
| `get_room` | `roomId` | `Room` (avec `booths: Ref[]`) | `not_found`, `forbidden` | user | ✅ |
| `create_room` | `payload: RoomPayload` (+ `booths` imbriqués) | `LayoutSaveResult<Room>` | `validation_failed`, `forbidden` (`venue.edit` sur le lieu de l'étage) | user | ✅ |
| `update_room` | `roomId`, `payload: RoomPayload` | `LayoutSaveResult<Room>` | comme les étages ; `floor_id` ne peut pas changer (`validators.cannot_change`) | user | ✅ |
| `delete_room` | `roomId` | `null` | `forbidden`, `not_found`, `conflict` (a des stands) | admin | ✅ |

### 3.4 Stands (`booths.ts`)

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `list_booths` | `ListParams` + `roomId`, `floorId`, `venueId` optionnels — tris `name`, `room_name`, `max_number_of_participants` ; par défaut `name asc` ; recherche sur les noms de stand/salle/étage/lieu | `Paginated<Booth>` | `invalid_params` | user (restreint via le lieu) | ✅ |
| `get_booth` | `boothId` | `Booth` | `not_found`, `forbidden` | user | ✅ |
| `create_booth` | `payload: BoothPayload` | `Booth` | `validation_failed` (`name` ; `max_number_of_participants` ; `available_equipment` ; `room_id`), `forbidden` | user | ✅ |
| `update_booth` | `boothId`, `payload` | `Booth` | `not_found`, `forbidden`, `validation_failed` (la salle peut changer, vers une salle d'un lieu que l'utilisateur peut modifier, sinon `forbidden`) | user | ✅ |
| `delete_booth` | `boothId` | `null` | `forbidden`, `not_found`, `conflict` (créneaux, postes de bénévoles — §1.1) | admin | ✅ |

`Booth.label` = `"<venue> - <floor> - <room> - <booth>"` (BR-050), calculé par le backend.
`allow_attendee_registration` vaut `true` par défaut (BR-051).

### 3.5 Options des listes déroulantes (`options.ts`)

| Commande | Paramètres | Résultat | Accès | Statut |
|---|---|---|---|---|
| `list_venue_options` | — | `Ref[]` des lieux que l'utilisateur peut modifier (administrateur : tous), par nom | user | ✅ |
| `list_floor_options` | `venueId?` | `Ref[]`, `name = "<venue> - <floor>"`, lieux possédés | user | ✅ |
| `list_room_options` | `floorId?`, `venueId?` | `Ref[]`, `name = "<venue> - <floor> - <room>"` | user | ✅ |
| `list_booth_options` | `venueId?` | `BoothOption[]` (`id`, `name`, `label` BR-050, `venue_id`), lieux possédés, triés par libellé | user | ✅ |
| `list_event_booth_options` | `eventId` | `BoothOption[]` : les stands du lieu de l'événement (quel que soit le propriétaire du lieu), pour les administrateurs et les créateurs de l'événement ; `[]` sinon | user | ✅ |
| `list_event_options` | — | `Ref[]` des événements que l'utilisateur peut modifier, `starts_at desc` | user | ✅ |
| `list_activity_options` | — | `Ref[]` de ses propres activités (administrateur : toutes), par nom | user | ✅ |
| `list_time_slot_options` | `eventId?` | `TimeSlotOption[]` (administrateur : tous ; autres : créneaux des événements possédés + créneaux des événements publiés acceptant les propositions et non fermés à la programmation), par `starts_at`, libellé | user | ✅ |
| `list_user_options` | `search?` | `Ref[]`, `name = "username (email)"`. **Administrateur (QUIRKS-1 Q-22)** : suggestions — `search` nettoyé de moins de **2** caractères (points de code) → `[]` ; sinon les règles de recherche des listes du §1.2 (chaque mot, sans tenir compte de la casse ni des accents) sur `username`, `email` ; tri par `username COLLATE NOCASE`, `id` ; au plus **10**. Non-administrateur (D-3 OQ-004, inchangé) : correspondance exacte, insensible à la casse, du nom d'utilisateur **ou** de l'e-mail → 0 ou 1 utilisateur ; recherche vide → `[]` | user | ✅ |

Les options sont filtrées par propriété pour les non-administrateurs (résout OQ-004).

---

## 4. Événements et créneaux

### 4.1 Événements (`events.ts`)

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `list_events` | `ListParams` — tris `name`, `starts_at`, `ends_at`, `created_at` ; par défaut `starts_at desc` ; recherche sur `name`, `slug`, nom du lieu | `Paginated<Event>` (`creators` rempli comme dans `get_event` : des `Ref` triés par nom d'utilisateur, QUIRKS-1 Q-14) | `invalid_params` | user (restreint à `event_creators`) | ✅ |
| `get_event` | `eventId` | `Event` (avec `creators`) | `not_found`, `forbidden` | user (`event.view`) | ✅ |
| `create_event` | `payload: EventPayload` | `Event` | `validation_failed`, `forbidden` | user (`event.create`) | ✅ |
| `update_event` | `eventId`, `payload: EventPayload` | `Event` (slug régénéré quand le nom change, BR-005 / SPEC D-5) | `not_found`, `forbidden`, `validation_failed` | user (`event.edit`) | ✅ |
| `delete_event` | `eventId` | `null` | `forbidden`, `not_found`, `conflict` (créneaux, équipes de bénévoles, bénévoles — §1.1) | admin | ✅ |
| `list_upcoming_events` | — | `Ref[]` des événements à venir (BR-022 : `starts_at ≥ yesterday 00:00`, horloge locale) que l'utilisateur gère (administrateur : tous), triés par `starts_at`, puis par nom | — | user | ✅ |

Validation (`EventPayload`), violations dans cet ordre : `name` obligatoire ; `venue_id` obligatoire ;
dates-heures `starts_at`, `ends_at` ; BR-006 ; `locale`/`url`/contacts ≤ 255 ; `contact_email` e-mail ;
`locale` null ou `fr`/`en` (`validators.locale_invalid`) ; `venue_id` existant
(`validators.not_found`) ; `creator_ids` utilisateurs existants (`validators.user_not_found`). Ensuite le
lieu doit être visible par l'utilisateur (`venue.view`, sinon `forbidden`) — vérifié à la création, et à la
mise à jour seulement quand `venue_id` change. Mise à jour : le lieu ne peut plus changer dès que l'événement a des créneaux
(`validators.cannot_change` sur `venue_id`). `description` texte libre (`""` autorisé, nettoyé des espaces).
Valeurs par défaut des indicateurs (BR-051) quand ils sont omis : `is_online_event=false`, `allow_activity_registration=true`,
`allow_attendee_registration=true`, `is_published=false` (OQ-010 : modifiable),
`allow_volunteer_registration=false` (§12, V-01 ; colonne ajoutée par la migration 0004, `Event` reçoit le
champ booléen juste après `is_published`).
Slug (BR-005) : généré à partir de `name` à la création (NFKD, accents supprimés, `æ→ae`, `œ→oe`, `ß→ss`,
minuscules, toute suite de caractères hors `[a-z0-9]` → `-`, `-` retirés aux extrémités, 240 caractères au maximum, vide → `n-a`), rendu unique
avec un suffixe `-1`, `-2`... **Mise à jour (SPEC D-5, slug Gedmo `updatable` de l'ancienne application)** : quand le `name`
nettoyé diffère de celui stocké (comparaison exacte des chaînes), le slug est régénéré avec le
même slugger et la même règle de suffixe, la **propre** ligne de l'événement étant exclue du contrôle
d'unicité (`SELECT id FROM events WHERE slug = ? AND id <> ?`), dans la transaction de mise à jour ; un nom inchangé
conserve le slug. Ex. renommer « TDC » en « TDC edited » donne `tdc-edited` ; le renommer
en « Custom event » alors qu'un autre événement possède `custom-event` donne `custom-event-1` ; le renommer
encore en « Custom  Event » conserve `custom-event-1`. Les anciennes URL publiques répondent alors `not_found` (comme l'ancienne application).
Contrat : scénarios « update_event regenerates the slug on rename and keeps the non-admin author »
et « update_event keeps the regenerated slug unique and public URLs follow it » (`events.json`,
listés dans `known-failures.json` → `rust` jusqu'à ce que Rust les reproduise). Créateurs : remplacés par
`creator_ids` à la création et à la mise à jour (+ auteur non administrateur, BR-024/OQ-007).

### 4.2 Créneaux (`time-slots.ts`)

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `list_time_slots` | `ListParams` + `eventId`, `boothId` optionnels — tris `starts_at`, `ends_at`, `event_name`, `booth_name` ; par défaut `starts_at asc` ; colonnes de recherche (Q-16/Q-18) : nom de l'événement et libellé du stand (BR-050 `"<venue> - <floor> - <room> - <booth>"`) | `Paginated<TimeSlot>` | `invalid_params` | user (restreint aux créneaux des événements possédés ; résout OQ-005) | ✅ |
| `get_time_slot` | `timeSlotId` | `TimeSlot` | `not_found`, `forbidden` | user (`time_slot.view`) | ✅ |
| `create_time_slot` | `payload: TimeSlotPayload` | `TimeSlot` | `validation_failed`, `forbidden` (`event.edit` sur l'événement) | user | ✅ |
| `update_time_slot` | `timeSlotId`, `payload` | `TimeSlot` | `not_found`, `forbidden` (`time_slot.edit` sur l'événement actuel, `event.edit` sur l'événement du payload), `validation_failed` | user | ✅ |
| `delete_time_slot` | `timeSlotId` | `null` | `forbidden`, `not_found`, `conflict` (activités programmées, créneaux de bénévoles — §1.1) | admin | ✅ |
| `create_time_slot_from_calendar` | `eventId`, `boothId`, `startsAt`, `endsAt` | `TimeSlot` (`is_open: true`, sans équipement) | `not_found` (événement), `forbidden` (`event.edit`, OQ-001/OQ-006), `validation_failed` (champs signalés comme `booth_id`, `starts_at`, `ends_at`) | user | ✅ |

`TimeSlot` comporte `booth_label` (BR-050), `closed_for_planning` (BR-017 : `!is_open` ou une programmation
acceptée) et `scheduled_activities_count`. `is_open` est modifiable (OQ-013), `true` par défaut.

Validation (violations rassemblées) : `event_id`, `booth_id` obligatoires ; dates-heures ; l'événement
existe (`validators.not_found` sur `event_id`, vérifié **avant** les autres : un événement existant que
l'utilisateur ne peut pas modifier → `forbidden`) ; BR-006 ; le stand existe (`validators.not_found`) et appartient au
lieu de l'événement (`validators.booth_not_in_venue` sur `booth_id`) ; à l'intérieur de l'événement (BR-007,
`event.starts_at ≤ starts_at ≤ event.ends_at` et de même pour `ends_at` ; violation sur `starts_at` :
`validators.time_slot_outside_event`) ; aucun chevauchement avec un autre créneau **du même événement et du même
stand** (`other.starts_at < ends_at AND other.ends_at > starts_at AND other.id ≠ id` ; BR-008 avec
OQ-012 résolue par stand ; violation sur `starts_at` : `validators.time_slot_overlap` + une violation sur
`ends_at` avec le message `""`). Des créneaux adjacents ne se chevauchent pas. La variante calendrier applique la même
validation (l'ancienne application n'en faisait aucune, BR-046) et stocke des heures locales (OQ-011).

---

## 5. Activités, activités programmées, participants

### 5.1 Activités (`activities.ts`)

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `list_activities` | `ListParams` — tris `name`, `max_number_of_participants`, `created_at` ; par défaut `name asc` ; recherche sur `name`, `description` | `Paginated<Activity>` (`creators` rempli comme dans `get_activity`, QUIRKS-1 Q-14 : une requête supplémentaire `SELECT c.activity_id, u.id, u.username, u.email FROM activity_creators c JOIN users u … WHERE c.activity_id IN (<page ids>) ORDER BY u.username COLLATE NOCASE, u.id`) | `invalid_params` | user (restreint à `activity_creators`) | ✅ |
| `get_activity` | `activityId` | `Activity` (avec `creators`) | `not_found`, `forbidden` | user (`activity.view`) | ✅ |
| `create_activity` | `payload: ActivityPayload` | `Activity` | `validation_failed` | user (`activity.create` ; non-administrateur ajouté aux créateurs) | ✅ |
| `update_activity` | `activityId`, `payload` | `Activity` | `not_found`, `forbidden`, `validation_failed` | user (`activity.edit`) | ✅ |
| `delete_activity` | `activityId` | `null` | `forbidden`, `not_found`, `conflict` (programmée) | admin (OQ-008) | ✅ |
| `list_my_activities` | — | `Ref[]` des activités dont les créateurs incluent l'utilisateur (BR-036), par nom | — | user | ✅ |

Validation : `name` obligatoire ; `max_number_of_participants` entier ≥ 0 ou null ;
`needed_equipment` BR-037 ; `description` texte (`""` autorisé, BR-003) ; `creator_ids`.

### 5.2 Activités programmées (`scheduled-activities.ts`)

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `list_scheduled_activities` | `ListParams` + `eventId`, `timeSlotId`, `activityId`, `state` optionnels (`invalid_params` si ce n'est pas un état) — tris `starts_at`, `state`, `activity_name`, `created_at` ; par défaut `starts_at asc` ; recherche sur les noms d'activité/d'événement/de stand et le nom d'utilisateur de l'auteur | `Paginated<ScheduledActivity>` | `invalid_params` | user (non-administrateur : proposées par moi **ou** relevant d'événements que je possède) | ✅ |
| `get_scheduled_activity` | `scheduledActivityId` | `ScheduledActivity` | `not_found`, `forbidden` | user (`scheduled_activity.view`) | ✅ |
| `create_scheduled_activity` | `payload: ScheduledActivityPayload` | `ScheduledActivity` | `validation_failed`, `forbidden` | user | ✅ |
| `accept_scheduled_activity` | `scheduledActivityId` | `ScheduledActivity` | `not_found`, `forbidden`, `conflict` | user | ✅ |
| `reject_scheduled_activity` | `scheduledActivityId` | `ScheduledActivity` | `not_found`, `forbidden`, `conflict` | user | ✅ |
| `preview_accept_scheduled_activity` | `scheduledActivityId` | `ScheduledActivity[]` : les propositions que son acceptation refuserait (QUIRKS-1 Q-24) | `not_found`, `forbidden` | user | ✅ |

`preview_accept_scheduled_activity` (lecture seule, pour la boîte de dialogue de confirmation de l'acceptation) : mêmes
contrôles `not_found` → `forbidden` (administrateur ou créateur de l'événement) que l'acceptation, sans erreur d'état. Résultat :
`[]` quand l'acceptation échouerait (cible pas dans `created`/`pending_review`, ou une autre programmation du
créneau déjà `accepted`) ; sinon toutes les **autres** programmations du même créneau en
`created`/`pending_review`, triées par `created_at`, puis `rowid` (exactement les lignes que l'acceptation passe en
`rejected`).

`ScheduledActivity` comporte `booth_label`, `can_change_state` et `attendees_count`.

Création (ADM-012), violations rassemblées dans cet ordre :
1. `activity_id`, `time_slot_id` obligatoires (`validators.required`) ;
2. activité : inconnue → `validators.not_found` sur `activity_id` ; existante mais non consultable par
   l'utilisateur (`activity.view`) → `forbidden` (levée immédiatement, OQ-004) ;
3. créneau : inconnu → `validators.not_found` sur `time_slot_id` ;
4. **règles du créneau (F-04, BR-017, OQ-026, OQ-010) pour un utilisateur qui n'est ni administrateur ni créateur de
   l'événement du créneau** (l'administrateur local de tauri/demo est administrateur, donc les cibles locales ne sont pas concernées) :
   - événement non publié (`is_published = 0`) → `validators.not_found` sur `time_slot_id`, exactement
     comme un identifiant inconnu (rien ne fuit sur l'événement, le contrôle du créneau s'arrête là) ;
   - BR-009 (ci-dessous) est vérifiée ensuite ;
   - puis le créneau n'est pas ouvert (`is_open = 0`) **ou** l'événement n'accepte pas les propositions
     (`allow_activity_registration = 0`) → `{ field: 'time_slot_id', message:
     'event.error.cannot_submit_activity_to_slot' }` ;
   ainsi un non-propriétaire ne peut utiliser que les créneaux que `list_time_slot_options` lui propose. Les administrateurs et les créateurs
   de l'événement peuvent utiliser n'importe quel créneau existant de celui-ci (BR-009 s'applique toujours) ;
5. BR-009 : un créneau qui a déjà une programmation **acceptée** → `validators.schedule_overlap` sur
   `activity_id` + `""` sur `time_slot_id` (pour un non-propriétaire, c'est signalé à la place de la
   violation « fermé » de l'étape 4, un créneau accepté étant lui aussi fermé).

Le contrôle BR-009 est répété dans la transaction d'écriture (F-30). État `created`,
`submitted_by_id` = utilisateur courant, puis BR-011 (`pending_review` si l'e-mail de cet utilisateur est confirmé
— toujours le cas pour l'administrateur local). Modification et suppression sont désactivées (comme l'ancienne application).

Acceptation / refus (ADM-013/014) : `not_found` → `forbidden` sauf administrateur ou créateur de l'événement
(OQ-001) → règles d'état :
- acceptation (BR-013 + OQ-014) : cible pas dans `created`/`pending_review` → `conflict`
  `errors.schedule_state_final` ; une autre programmation **du même créneau (comparé par identifiant)** déjà
  `accepted` → `conflict` `errors.schedule_conflict` ; sinon, en une seule transaction, toutes les autres
  programmations du créneau en `created`/`pending_review` passent en `rejected` et la cible en `accepted`
  (`updated_at` = maintenant).
- refus (BR-014) : `accepted` → `conflict` `errors.schedule_already_accepted` ; `rejected` → renvoyée
  inchangée (sans effet, comme l'ancienne application) ; sinon `rejected`.

### 5.3 Participants (`attendees.ts`)

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `list_attendees` | `ListParams` + `scheduledActivityId` optionnel — tris `name`, `number_of_attendees` ; par défaut `name asc` ; recherche sur le nom et le nom d'utilisateur de la personne inscrite | `Paginated<Attendee>` | `invalid_params` | user (non-administrateur : participants des programmations des événements que je possède) | ✅ |

D-3 OQ-009 : la liste des participants est en **lecture seule** (pas de commandes de création/modification/suppression ; les anciennes
lignes `create_attendee`/`update_attendee`/`delete_attendee` ont été retirées). Les inscriptions se font
avec `register_attendee` (§7). Supprimer une activité programmée est impossible, donc les participants ne sont jamais
orphelins.

---

## 6. Calendrier (back-office, `calendar.ts`)

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `get_calendar_data` | `eventId`, `states?: ScheduledActivityState[] \| string` (tableau, ou chaîne séparée par des virgules comme le `filter_state` de l'ancienne application ; valeurs nettoyées des espaces ; vide → les 4 états ; valeur inconnue → `invalid_params`, OQ-033) | `CalendarData` | `not_found` (y compris pour un événement non possédé, comme le « Event not found. » de l'ancienne application), `invalid_params` | user | ✅ |

`CalendarData` (types.ts), pour la vue `resourceTimelineDay` de @event-calendar (OQ-029) :
- `event` : `Event` ; `events` : `list_upcoming_events` ;
- `resources` : l'arborescence étages → salles → stands du lieu, dans l'ordre d'insertion (`rowid`) :
  `{ id, title, children?, extendedProps: { slot_type: 'floor'|'room'|'booth' } }` (les stands n'ont pas de
  `children` ; les étages/salles ont toujours un tableau) ;
- `entries` : pour chaque créneau (par `starts_at`, `rowid`), pour chacune de ses programmations (par `created_at`,
  `rowid`) dont l'état est dans `states` : `{ id: schedule id, resourceId: booth id, title: activity
  name, start, end (slot times, local wall clock `YYYY-MM-DDTHH:mm:ss`, OQ-011), color: state colour
  (BR-015: created `#343a40`, pending_review `#ffc107`, rejected `#dc3545`, accepted `#198754`),
  extendedProps: { type: 'activity', time_slot_id, description, state, can_be_validated? } }` —
  `can_be_validated: true` uniquement quand l'état peut changer et que l'utilisateur est administrateur ou créateur de l'événement
  (BR-052 ; clé absente sinon) ; pour chaque créneau **sans aucune programmation** (BR-045) :
  `{ id: slot id, resourceId, title: '', start, end, color: '#000', extendedProps: { type:
  'empty_slot', time_slot_id } }` ;
- `hours` : les `HH` distincts des heures de début des créneaux, triés ; `filter_states` : les états effectifs, dans
  l'ordre de l'énumération ; `can_create_time_slots` : administrateur ou créateur de l'événement (ADM-017, OQ-006).

---

## 7. Site public (`public.ts`)

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `list_public_events` | — | `PublicEventSummary[]` des événements à venir (BR-022), **publiés uniquement** (OQ-010), triés par `starts_at`, nom | — | public | ✅ |
| `get_public_event` | `slug` | `PublicEventView` (BR-018, BR-020/OQ-015, BR-021) | `not_found` (slug inconnu ou non publié) | public | ✅ |
| `get_public_time_slot` | `timeSlotId` | `PublicTimeSlotPage` | `not_found` (créneau inconnu ou événement non publié) | public | ✅ |
| `submit_activity_to_slot` | `timeSlotId`, `payload: ActivitySubmissionPayload`, `locale?` (`fr`\|`en`, par défaut `fr`) | `ScheduledActivity` | `not_found`, `conflict`, `validation_failed` | public | ✅ |
| `get_public_scheduled_activity` | `scheduledActivityId` | `PublicScheduledActivityPage` | `not_found` (identifiant inconnu, événement non publié, ou programmation **non `accepted`** : les propositions ne sont jamais publiques, F-18) | public | ✅ |
| `register_attendee` | `scheduledActivityId`, `payload: AttendeeRegistrationPayload`, `locale?` | `Attendee` | `not_found`, `conflict`, `validation_failed` | public | ✅ |

Les événements non publiés sont masqués sur **toutes** les cibles (OQ-010).

`PublicEventSummary.venue_address` = les valeurs non vides de `address1, address2, zip_code, city, state, country`
jointes par `", "` (OQ-030). `PublicEventView.days` : une entrée par date du calendrier, de la date de début
à la date de fin incluse (OQ-015), chacune avec les étages → salles → créneaux affichés ce jour-là :
un créneau est affiché quand il commence ce jour-là et (qu'il a une programmation acceptée, ou qu'il est ouvert et que
l'événement accepte les propositions) (BR-018). Les créneaux sont triés par `starts_at`, puis par noms de stand, de salle, d'étage,
puis par identifiant (BR-021) ; étages et salles apparaissent dans l'ordre de leur premier créneau. `PublicTimeSlot` :
`accepted_activity` (la programmation acceptée, ou `null` = carte de créneau ouvert), `can_submit_activity` =
`!closed_for_planning && event.allow_activity_registration`. `PublicScheduledActivity` :
`can_be_registered_to` (BR-019 : acceptée, et l'événement comme le stand acceptent l'inscription des participants),
`user_registered` (utilisateur courant inscrit, BR-031 ; `false` pour un anonyme), `attendees_count`.

`my_activities` de `get_public_time_slot` : anonyme → `[]` ; utilisateur web → les activités qu'il a créées
(BR-036) ; cibles locales (D-4) → toutes les activités (l'administrateur local possède tout).

**Qui agit** sur les deux formulaires : l'utilisateur du contexte s'il y en a un (web : connecté ; tauri/demo : `LOCAL_USER`,
D-4) — `payload.email` est alors ignoré ; sinon (visiteur web anonyme) `payload.email` :
vide → `validators.email_blank`, invalide (strict, BR-055) → `validators.email_invalid`,
**appartient à un compte existant (insensible à la casse) → `validators.email_requires_login`**
(D-3 OQ-018 : pas de rattachement silencieux) — avec `params: { password_not_set: 1 }` quand ce compte n'a
pas encore de mot de passe (`password_set = 0`, QUIRKS-1 Q-07 : le formulaire propose `resend_set_password_email`,
§9), sans `params` sinon ; inconnu → un compte est créé après la validation (BR-030 +
OQ-019/OQ-020) : nom d'utilisateur = partie locale de l'e-mail, rendue unique sans tenir compte de la casse avec `-1`, `-2`... ;
**pas de mot de passe : `password = ''`, `password_set = 0`** (Q-07, migration 0003) ; e-mail
**non confirmé** ; langue = paramètre `locale` ; puis, sur la cible web, l'e-mail de vérification
**de définition du mot de passe** est envoyé (`ctx.services.onUserAutoCreated`) : son lien confirme l'e-mail et
définit le mot de passe en une seule étape (`verify_email` avec `newPassword`, §9) ; une réinitialisation du mot de passe fonctionne aussi.

Ordre de `submit_activity_to_slot` (PUB-007) : `not_found` → `conflict`
`event.error.cannot_submit_activity_to_slot` quand le créneau est fermé à la programmation (BR-017) ou que
l'événement n'accepte pas les propositions (OQ-026) → validation : règles d'e-mail ; objet `new_activity` fourni
(non null) → il l'emporte (BR-034) : `new_activity.name` obligatoire, `new_activity.max_number_of_participants`
entier ≥ 0, `new_activity.description` ; sinon `activity_id` : absent → `validators.activity_required`
sur `activity_id`, ne faisant pas partie de `my_activities` → `validators.not_found`, déjà proposée par cet utilisateur
sur ce créneau (quel que soit l'état, BR-033) → `{ field: '', message: 'event.error.already_submitted_activity' }`.
Puis une seule transaction : création du compte si nécessaire, nouvelle activité avec l'auteur comme seul créateur
(BR-035), programmation `created` → BR-011 (`pending_review` quand l'e-mail de l'auteur est confirmé).

Ordre de `register_attendee` (PUB-006) : `not_found` → `conflict`
`event.error.cannot_register_to_activity` sauf si BR-019 → **l'utilisateur du contexte (connecté, ou
l'administrateur local) est déjà inscrit (BR-031) → code d'erreur `already_registered`** (HTTP 409, message
`event.error.already_registered_to_activity`, sans violations ; QUIRKS-1 Q-03 — avant : une violation
au niveau du formulaire) → validation : règles d'e-mail, `name` obligatoire (`validators.name_blank`),
`number_of_attendees` entier ≥ 1, 1 par défaut (OQ-017 : `validators.integer_min` avec `{min: 1}`).
Les capacités ne sont pas imposées. Le `user_registered` de `get_public_event` / `get_public_time_slot` /
`get_public_scheduled_activity` est calculé pour l'utilisateur du contexte sur toutes les cibles (session web,
administrateur local dans tauri/demo), afin que la page de l'événement puisse afficher « inscrit » au lieu du lien.

---

## 8. Utilisateurs (administration, web uniquement — `src/lib/server/commands/users.ts`)

| Commande | Paramètres | Résultat | Erreurs | Accès | Cibles | Statut |
|---|---|---|---|---|---|---|
| `list_users` | `ListParams` — tris `username`, `email`, `created_at` ; par défaut `username asc` ; recherche sur `id`, `username`, `email`, `roles` | `Paginated<User>` (`User.password_set`, Q-07) | `invalid_params` | admin | web | ✅ |
| `get_user` | `userId` | `User` | `not_found` | admin | web | ✅ |
| `create_user` | `payload: UserPayload` | `User` | `validation_failed` | admin | web | ✅ |
| `update_user` | `userId`, `payload: UserUpdatePayload` (`email_confirmed`, `roles`) | `User` | `not_found` | admin | web | ✅ |

Règles d'identité (partagées avec `register`) : `username` nettoyé des espaces, obligatoire (`validators.username_blank`),
≤ 180 (`validators.too_long` `{max: 180}`), unique sans tenir compte de la casse (`validators.username_taken`) ;
`email` nettoyé des espaces, obligatoire (`validators.email_blank`), valide (`validators.email_invalid`), unique
sans tenir compte de la casse (OQ-021 : `validators.email_taken`). `create_user` (BR-043) : `password` optionnel ;
s'il est fourni, il suit la **règle unique de mot de passe** (§9, Q-08) ; vide → **pas de mot de passe**
(`password = ''`, `password_set = 0`, Q-07 ; avant : un mot de passe aléatoire) ; `roles` : seul `ROLE_ADMIN` est stocké (les autres sont ignorés) ; `locale`
`fr`/`en` (par défaut `fr`, sinon `validators.locale_invalid`), `timezone` par défaut `Europe/Paris` ;
e-mail confirmé immédiatement ; un e-mail de réinitialisation du mot de passe est envoyé **uniquement si aucun mot de passe n'a été fourni**
(OQ-022), sans limitation. `update_user` : nom d'utilisateur/e-mail en lecture seule ; `email_confirmed` positionne
(en conservant la date d'origine) ou efface la confirmation ; les `roles` sont **ajoutés** à ceux stockés,
jamais retirés (BR-025). Pas de suppression. Non enregistrées dans tauri/demo (`unknown_command`, D-4).

---

## 9. Authentification (cible web uniquement — `src/lib/server/commands/auth.ts`)

L'app Tauri connectée à une **instance distante** (`docs/INSTANCES.md`) utilise ces commandes
via `remote_call` : jeton `Authorization: Bearer` et en-tête `X-Conventionist-Session` (§4 de
`docs/INSTANCES.md`) au lieu du cookie.

Toutes sont en `targets: ['web']`, enregistrées dans le **registre serveur** `src/lib/server/commands/index.ts`
(`serverCommands` = commandes partagées + authentification + utilisateurs), que seul le point d'accès HTTP utilise, afin que
le code réservé à Node (scrypt, nodemailer) n'atteigne jamais le bundle du navigateur. Rust ne les implémente pas.

**Cookies** : le point d'accès passe `ctx.services = webServices(cookies)`
(`src/lib/server/services.ts`) : `services.session = { token, set(token), clear() }` lit/écrit
le cookie `conventionist_session` de la requête/réponse (`Set-Cookie` sur la réponse JSON de
`POST /api/commands/login|logout` ; `HttpOnly; SameSite=Lax; Path=/; Max-Age=7 days` ; `Secure`
dès que l'origine publique configurée est en https — jamais déduite de la requête, F-13 ; supprimé
avec les mêmes attributs). Le renouvellement glissant d'une session (au plus une fois par heure, BR-053) renvoie aussi
le cookie avec un nouveau `Max-Age` (`hooks.server.ts`) ; les sessions expirées sont purgées à chaque
connexion. `services.origin` = l'origine publique configurée (`PUBLIC_URL`, sinon `ORIGIN` ;
`src/lib/server/config.ts`), **jamais le `Host` de la requête** (F-01) : le serveur web refuse de démarrer
sans elle sauf si `NODE_ENV` vaut `development`/`test` (alors `http://localhost:$PORT|1420`).
Sessions : `src/lib/server/auth/session.ts` (jeton opaque, SHA-256 dans `sessions`, expiration glissante de 7 jours,
BR-053). Mots de passe : scrypt N=2^17, r=8, p=1 (`src/lib/server/auth/password.ts`) ; un hash
calculé avec d'autres paramètres est mis à niveau à la connexion réussie suivante (F-14) ; un nom d'utilisateur inconnu
coûte la même vérification scrypt, contre un hash aléatoire calculé au démarrage (F-15).

**Limitation de débit** (F-05, N-01, N-02, N-04, `src/lib/server/rate-limit.ts`, point d'accès web uniquement) :
les appels à `login`, `verify_email` (clé `username`, SPEC D-5, sinon `token` en mode définition du mot de passe),
`register`, `request_password_reset`, `resend_set_password_email` (clé `email`, Q-07), `resend_verification_email` (clé `email`, QUIRKS-2 N-08),
`submit_activity_to_slot` et `register_attendee` sont limités **avec ou sans session** (un client connecté ne bénéficie d'aucune
exemption). Ils sont comptés par client + compte ciblé (`username`, `email` ou `payload.email`,
en minuscules ; `RATE_LIMIT_MAX`, 5 par défaut) et par client pour l'ensemble de ces appels
(`RATE_LIMIT_IP_MAX`, 25 par défaut), dans des fenêtres fixes de `RATE_LIMIT_WINDOW` secondes (60 par défaut).
Le client est l'adresse IPv4, ou le préfixe /64 d'une adresse IPv6 (une IPv6 mappée IPv4 compte comme
son IPv4). `RATE_LIMIT_MAX=0` désactive le limiteur ; `RATE_LIMIT_IP_MAX=0` désactive seulement la limite
par IP. Au-delà d'une limite → HTTP 429 `{ error: { code: 'too_many_requests', message:
'errors.too_many_requests' } }` + `Retry-After`, avant l'exécution de la commande. Un `login` réussi
remet à zéro le compteur de son compte. En mémoire (un processus Node par base de données), au plus 50 000 compteurs
(les fenêtres expirées, puis les plus anciennes, sont abandonnées). Le hachage des mots de passe (scrypt, 128 Mio chacun) s'exécute au plus
`PASSWORD_HASH_CONCURRENCY` (2 par défaut) fois simultanément (N-05).

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `login` | `username` (nom d'utilisateur, sinon e-mail insensible à la casse, BR-028), `password` | `CurrentUser` + cookie de session (une session précédente de la requête est supprimée) | `validation_failed` avec une unique violation `{ field: '', message: 'security.invalid_credentials' }` pour un utilisateur inconnu / un mauvais mot de passe ; `forbidden` `authentication.error.user_email_not_confirmed` (BR-029, après la vérification du mot de passe) | public | ✅ |
| `logout` | — | `null`, ligne de session supprimée, cookie effacé (POST, OQ-036) | — | public | ✅ |
| `register` | `payload: { username, email, password, locale? }` | `null` (e-mail de vérification envoyé dans la langue `locale`) | `validation_failed` (règles d'identité §8 ; mot de passe : la règle unique de mot de passe ci-dessous) | public | ✅ |
| `check_email_verification` | `token` | `EmailVerificationInfo = { needs_password: boolean, username: string }` (Q-07) : ce que la page du lien doit demander — `needs_password: true` (compte avec `password_set = 0`) → un nouveau mot de passe ; `false` → le formulaire de connexion AUTH-008. Lecture seule. | `validation_failed` `{ field: 'token', message: 'validators.token_invalid' }` (inconnu/expiré/utilisé) | public | ✅ |
| `verify_email` | `token` + soit **`newPassword`** (mode définition du mot de passe, Q-07), soit `username`, `password` (mode connexion, AUTH-008, SPEC D-5 : formulaire de connexion du lien de vérification de l'ancienne application ; `username` = nom d'utilisateur ou e-mail, BR-028). En mode connexion, un appelant connecté peut omettre `username`/`password` (`IS_AUTHENTICATED_FULLY` de l'ancienne application) ; un appel anonyme sans eux → `invalid_params`. | **`CurrentUser`** (Q-11) : e-mail confirmé, programmations `created` de l'utilisateur → `pending_review` (BR-012), jetons de vérification de l'utilisateur supprimés, et l'utilisateur est **connecté** (cookie de session posé, une session précédente de la requête supprimée) — sauf un appelant connecté qui vérifie son propre compte, dont la session est conservée. | mode définition du mot de passe (paramètre `newPassword` présent) : jeton vérifié en premier → `{ field: 'token', message: 'validators.token_invalid' }` (inconnu/expiré/utilisé, **ou le compte a déjà un mot de passe** : le lien ne remplace jamais un mot de passe) ; puis la règle de mot de passe sur le champ **`newPassword`** ; en cas de succès, le mot de passe est aussi enregistré (`password_set = 1`). Mode connexion : `validation_failed` `{ field: '', message: 'security.invalid_credentials' }` (utilisateur inconnu / mauvais mot de passe / compte sans mot de passe, vérifié en premier, même coût scrypt que `login` ; un e-mail non confirmé est accepté ici) ; puis `{ field: 'token', message: 'validators.token_invalid' }` (inconnu/expiré/utilisé, ou le jeton appartient à un autre compte) | public (limitée) | ✅ |
| `resend_set_password_email` | `email`, `locale?` (par défaut : la langue du compte) | `null` — **toujours** (Q-07). Renvoie l'e-mail de vérification de définition du mot de passe au compte de `email` (insensible à la casse) quand il a `password_set = 0` **et** qu'aucun jeton de vérification n'a été créé pour lui dans les **10 dernières minutes** (`RESEND_THROTTLE_MS` ; les jetons plus anciens restent valides jusqu'à leur expiration). E-mail inconnu / compte avec mot de passe / limitation → rien n'est envoyé. | `validation_failed` `validators.email_blank` (vide) | public (limitée, clé `email`) | ✅ |
| `resend_verification_email` | `email` (appelants anonymes ; ignoré pour un appelant connecté), `locale?` (par défaut : la langue du compte) | `null` — **toujours** (QUIRKS-2 N-08 : la page d'un lien de vérification expiré/utilisé la propose). Envoie un nouvel e-mail de vérification au compte de l'appelant connecté, sinon au compte de `email` (insensible à la casse), quand ce compte a encore quelque chose à confirmer (`email_confirmed_at` vide, ou `password_set = 0` : alors avec la formulation « définition du mot de passe » de Q-07) **et** qu'aucun jeton de vérification n'a été créé pour lui dans les **10 dernières minutes** (`RESEND_THROTTLE_MS`). E-mail inconnu / rien à confirmer / limitation → rien n'est envoyé. Cible web uniquement (absente du backend Rust). | `validation_failed` `validators.email_blank` (appelant anonyme, `email` vide) | public (limitée, clé `email`) | ✅ |
| `request_password_reset` | `email`, `locale?` | `null` — **toujours**, que l'e-mail existe ou non (BR-042) ; l'e-mail est confié au transport sans l'attendre (F-16) ; e-mail vide → `validation_failed` `validators.email_blank` | public | ✅ |
| `check_password_reset` | — (lit le cookie `conventionist_reset`, SPEC D-5) | `null` quand la session de réinitialisation contient un jeton valide | `not_found` `password_reset.no_session` (pas de cookie, session de réinitialisation inconnue ou expirée : 404 de l'ancienne application) ; `validation_failed` `{ field: 'token', message: 'validators.token_invalid' }` (jeton inconnu/expiré/utilisé) | public | ✅ |
| `reset_password` | `password` (le jeton provient de la session de réinitialisation du cookie `conventionist_reset` ; un paramètre `token` est ignoré, SPEC D-5) | `null` ; mot de passe changé (`password_set = 1`, Q-07), e-mail confirmé s'il ne l'était pas (OQ-019), jetons de réinitialisation, session de réinitialisation et **toutes les sessions** de l'utilisateur supprimés, cookie de réinitialisation effacé ; pas de connexion | `not_found` `password_reset.no_session` (pas de session de réinitialisation) ; `validation_failed` (`token` `validators.token_invalid`, vérifié avant le mot de passe ; puis la règle de mot de passe ci-dessous) | public | ✅ |

**Règle unique de mot de passe (QUIRKS-1 Q-08, décision du PO)** — `register`, `reset_password`,
`verify_email` (`newPassword`), `create_user` (quand un mot de passe est fourni) ; constante
`PASSWORD_RULES = { min_length: 12, max_length: 4096, min_strength: 2 }` dans `src/lib/types.ts` afin que
l'interface l'affiche d'emblée ; implémentation `src/lib/backend/password-rules.ts` (utilisable dans le navigateur, les
formulaires peuvent l'exécuter en direct). Violations sur le champ du mot de passe, **toutes en même temps**, dans cet ordre : `""` →
uniquement `validators.password_blank` ; sinon longueur (unités de code UTF-16) `< 12` →
`validators.password_min_length` `{limit: 12}` ; `> 4096` → `validators.password_max_length`
`{limit: 4096}` ; `PasswordStrength::estimateStrength() < 2` de Symfony (moyen) →
`validators.password_too_weak` (indépendant des contrôles de longueur : `"secret123"` donne à la fois
`min_length` et `too_weak`). `NotCompromisedPassword` non porté (pas de réseau). Avant : inscription
6..4096 sans robustesse, réinitialisation 12 + robustesse, une violation à la fois.

**Comptes sans mot de passe (QUIRKS-1 Q-07)** : `users.password_set` (migration 0003, INTEGER 0/1,
1 par défaut). `0` = le compte n'a jamais choisi de mot de passe (créé automatiquement par un formulaire public, ou créé par
un administrateur sans mot de passe) ; son `password` vaut `''`. `login` / `verify_email` (mode connexion) le traitent
comme un mauvais mot de passe (`security.invalid_credentials`) après une vérification scrypt du hash factice
(même durée que pour un utilisateur inconnu, F-15). Le mot de passe est défini par `verify_email` avec
`newPassword`, ou par `reset_password`. La migration convertit les anciens comptes créés automatiquement
(`password = '!'`, sauf l'identifiant de l'administrateur local) en `password = ''`, `password_set = 0`.
E-mail des comptes créés automatiquement : objet/corps `registration.set_password_email.title` / `.body`
(même lien `/verify-email?token=` | `/verification-email?token=` et même durée de validité qu'AUTH-007).

**Pages d'entités inconnues (QUIRKS-1 Q-04, `src/lib/server/missing-page.ts`, web uniquement)** : la
réponse rendue côté serveur d'un `GET` (statut 200, `text/html`) devient **404** (même corps : la SPA affiche toujours
son état « introuvable ») quand l'URL désigne une entité qui n'existe pas : `/event/{slug}` |
`/evenement/{slug}` (aucun événement publié avec ce slug), `/register/slot/{id}` |
`/inscription/creneau/{id}` (aucun créneau d'un événement publié), `/register/activity/{id}` |
`/inscription/activite/{id}` (aucune programmation acceptée d'un événement publié) ; et, **pour les utilisateurs connectés
uniquement**, `/{fr|en}/admin/{section}/{id}[/edit]` (sections `venues`, `floors`, `rooms`,
`booths`, `events`, `time-slots`, `activities`, `scheduled-activities`, `users` ; `new` exclu)
et `/{fr|en}/admin/calendar/{eventId}` : aucune ligne avec cet identifiant.

Jetons (`reset_password_requests`, `email_verification_requests`, `src/lib/server/auth/tokens.ts`) :
`selector` (20 caractères base64url, recherche publique) + `verifier` (40 caractères) ; le lien porte
`selector + verifier` (60 caractères), la table stocke `sha256(verifier)` en hexadécimal ; durée de validité 1 h, usage
unique. Limitation (BR-042) : `request_password_reset` ne fait silencieusement rien quand l'utilisateur a une
demande non expirée datant de moins d'1 h (les demandes expirées sont purgées).

**E-mails** (`src/lib/server/mailer.ts`, `src/lib/server/emails.ts`) : gabarits = ceux de l'ancienne application
`<h1>Conventionist</h1><h2>{subject}</h2>{body}` avec les clés i18n `registration.email.*` /
`password_reset.email.*` (`{signedUrl}`, `{expiration}` = `mail.expiration_one_hour`), objet et
corps dans la langue de l'utilisateur, plus une partie texte. Liens (routes localisées de l'ancienne application, SPEC D-5) :
`{origin}/verify-email?token=…` | `{origin}/verification-email?token=…` (la page garde le jeton en
mémoire, le retire de la barre d'adresse, F-17, et affiche le formulaire de connexion d'AUTH-008) et
`{origin}/password/reset/{token}` | `{origin}/mot-de-passe/reinitialiser/{token}`.

**Session de réinitialisation (AUTH-011, SPEC D-5, `src/lib/server/auth/reset-session.ts`)** : un `GET` d'un lien de
réinitialisation (y compris l'ancien format `/{locale}/reset-password?token=…`) est traité par `hooks.server.ts`
avant la SPA : le jeton est stocké dans `password_reset_sessions` (migration 0002) sous forme de `selector` +
`sha256(verifier)` sous `sha256(cookie value)`, valable 15 minutes (lignes expirées purgées à chaque nouveau
lien), et la réponse est un `303` vers la page sans jeton (`/password/reset` |
`/mot-de-passe/reinitialiser`) avec `Set-Cookie: conventionist_reset=<random>; HttpOnly;
SameSite=Strict; Path=/; Max-Age=900` (+ `Secure` en https) et `Cache-Control: no-store`. Le
jeton n'est pas validé à ce stade (comme l'ancienne application) : la page sans jeton appelle `check_password_reset`
(page 404 sans session ; jeton invalide → message d'erreur et retour à AUTH-009). Le jeton n'atteint jamais
le stockage du navigateur. La cible web envoie aussi
`Referrer-Policy: no-referrer`, une CSP, `X-Content-Type-Options: nosniff` et `X-Frame-Options:
DENY`. Transport :
`MAILER_DSN` = `console://` (par défaut, affiché dans la console du serveur), `null://` (abandonné), ou une
URL nodemailer (`smtp://…`) ; expéditeur `MAILER_SENDER` (par défaut `no-reply@conventionist.localhost`),
nom « Conventionist ». Les erreurs d'envoi sont journalisées, pas renvoyées.

---

## 10. Suppression par lot (ADM-023, SPEC D-5 — `src/lib/backend/commands/batch.ts`)

Commande partagée (toutes les cibles ; Rust : `src-tauri/src/commands/delete_many.rs`, règles dans
`src-tauri/src/entities/batch.rs`). Portage de l'action `batchDelete` d'EasyAdmin des listes de l'ancienne application, avec les règles D-1 des
suppressions unitaires.

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `delete_many` | `entity` : `"venue" \| "floor" \| "room" \| "booth" \| "event" \| "time_slot" \| "activity"` ; `ids` : `string[]`, 1 à 100 éléments | `DeleteManyResult = { deleted: Id[], refused: { id, code, message, blocking }[] }` | `invalid_params` (`entity` inconnue/absente — `user` et `scheduled_activity` ne sont pas supprimables par lot —, `ids` qui n'est pas un tableau de chaînes, vide, ou de plus de 100 éléments après dédoublonnage) ; `forbidden`/`unauthenticated` de la barrière d'accès | admin | ✅ |

Sémantique (Rust doit la reproduire exactement) :

1. Barrière d'accès `admin` d'abord (comme pour tout `delete_*`), puis analyse des paramètres.
2. Les `ids` sont dédoublonnés en conservant l'ordre de première apparition ; puis pour **chaque** identifiant, dans l'ordre, la
   commande unitaire de l'entité s'exécute avec le même contexte, dans **sa propre transaction** (un échec
   n'annule que cet élément et n'interrompt jamais la boucle) :
   `venue`→`delete_venue {venueId}`, `floor`→`delete_floor {floorId}`, `room`→`delete_room {roomId}`,
   `booth`→`delete_booth {boothId}`, `event`→`delete_event {eventId}`,
   `time_slot`→`delete_time_slot {timeSlotId}`, `activity`→`delete_activity {activityId}`.
3. Succès → l'identifiant est ajouté à `deleted`. Échec → `{ id, code, message, blocking }` de l'erreur de la
   commande unitaire est ajouté à `refused` (`not_found` `errors.not_found`, `conflict`
   `errors.delete_has_dependents`, `forbidden` `errors.forbidden`...) ; `blocking` = le `blocking` de
   l'erreur (§1.1, QUIRKS-1 Q-23, ex. `[{ kind: 'scheduled_activity', count: 2 }]`), `[]` quand
   l'erreur n'en a pas. Une erreur inattendue est journalisée et signalée comme `{ code: 'internal', message:
   'errors.internal', blocking: [] }`.
4. La commande elle-même réussit (`200`) même quand tous les éléments sont refusés. Clés du résultat : exactement
   `deleted` et `refused` ; clés d'un refus : exactement `id`, `code`, `message`, `blocking`.

Types : `DELETABLE_ENTITIES`, `DeletableEntity`, `DeleteManyRefusal`, `DeleteManyResult` dans
`src/lib/types.ts` (Rust `models.rs` : `DeleteManyResult { deleted: Vec<String>, refused:
Vec<DeleteManyRefusal> }`, `DeleteManyRefusal { id: String, code: String, message: String,
blocking: Vec<DeleteBlocker> }`, `DeleteBlocker { kind: String, count: i64 }`).
Contrat : `tests/contract/scenarios/batch.json` (3 scénarios, listés sous `rust` dans
`known-failures.json` jusqu'à leur implémentation). Interface : action de lot des listes SvelteAdmin
(`batchDeleteAction` de `src/lib/admin/cruds/common.ts`, lignes sélectionnées), une confirmation `crud.batch_delete_confirm`,
puis une notification de succès `crud.batch_deleted` et une notification d'erreur par élément refusé
(`crud.batch_refused`).

## 11. Changements pour Rust (QUIRKS-1)

Faits dans le backend TS (`docs/reviews/QUIRKS-1.md`), à reproduire dans `src-tauri/`. Les scénarios qui
échouent sur Rust d'ici là sont listés sous `rust` dans `tests/contract/known-failures.json` (20 entrées,
raison préfixée par `QUIRKS-1`) ; retirer chaque entrée dès qu'elle passe.

1. **Migration `0003-users-password-set.sql`** (déjà prise en compte par `build.rs`) : nouvelle colonne
   `users.password_set INTEGER NOT NULL DEFAULT 1` ; le `User` de `models.rs` reçoit `password_set: bool`
   (commandes réservées au web, mais garder le type synchronisé). La ligne de l'administrateur local garde `password_set = 1`.
2. **`search_fold` + recherche multi-mots (Q-16, Q-18)**, §1.2 : enregistrer la fonction scalaire sur chaque
   connexion (`conn.create_scalar_function("search_fold", 1, FunctionFlags::SQLITE_UTF8 |
   FunctionFlags::SQLITE_DETERMINISTIC, …)` ; crate `unicode-normalization` : `nfkd()`, retirer les
   `char::is_combining_mark`, `to_lowercase()`, puis `æ→ae œ→oe ß→ss ø→o đ→d ł→l` ; `NULL` → `NULL`,
   entiers/réels → d'abord leur texte). Toute recherche de liste (`paginate` et la liste des lieux) devient
   un `AND` sur les termes découpés selon les espaces de `(search_fold(col) LIKE ? ESCAPE '\' OR …)` avec le terme normalisé et
   échappé (portage de `searchCondition` de `src/lib/backend/search.ts`). Mêmes colonnes qu'avant,
   sauf `list_time_slots` : nom de l'événement + l'expression du libellé de stand BR-050 (`BOOTH_LABEL_SQL`).
3. **`list_user_options` (Q-22)**, §3.5 : administrateur → `[]` sous 2 caractères (`chars().count()` de la
   recherche nettoyée, donc une recherche vide donne désormais `[]`), sinon les règles de recherche sur `username`,
   `email`, `LIMIT 10` ; non-administrateur inchangé.
4. **Créateurs dans les listes (Q-14)** : `list_events` et `list_activities` remplissent `creators` (des `Ref` triés par
   nom d'utilisateur `COLLATE NOCASE`, puis par identifiant) pour les éléments de la page.
5. **`validators.datetime_blank` (Q-21)** : dates-heures obligatoires absentes / `null` / vides →
   `datetime_blank` ; impossibles à analyser → `datetime_invalid` (inchangé).
6. **Code d'erreur `already_registered` (Q-03)** : code `CommandError` `already_registered` (HTTP 409
   sur le web), levé par `register_attendee` juste après le contrôle BR-019 quand l'utilisateur du contexte est
   déjà inscrit (message `event.error.already_registered_to_activity`, sans violations).
7. **`blocking` sur les conflits de suppression (Q-23)**, §1.1 : `CommandError` reçoit un champ optionnel
   `blocking: Vec<DeleteBlocker>` (`DeleteBlocker { kind, count }`, sérialisé seulement s'il est présent)
   avec les types/nombres listés au §1.1 (nombres nuls omis) ; `DeleteManyRefusal` reçoit
   `blocking` (toujours présent, `[]` par défaut), §10.
8. **L'agencement imbriqué conserve les éléments utilisés (Q-13)**, §3.1 : `create_/update_venue|floor|room` renvoient
   l'entité + `kept: Vec<KeptLayoutItem>` (`{ kind, id, name, label, reason: "used_by_time_slots",
   time_slots_count }`) ; un enfant retiré dont la sous-arborescence est utilisée par des créneaux est conservé en entier au lieu
   de faire échouer la commande ; ordre de traitement tel que documenté (ordre de `rowid` pour les enfants existants).
   Portage de `src/lib/backend/commands/layout.ts`.
9. **`preview_accept_scheduled_activity` (Q-24)**, §5.2 : nouvelle commande en lecture seule.
10. **Tableau de bord (Q-32)** : `users` vaut toujours `null` sur les cibles locales (seul l'administrateur web obtient un
    comptage).
11. **Renommage dans les fixtures (Q-06)** : l'événement « TDC 2025 » / `tdc-2025` est désormais « TDC » / `tdc` dans
    `database/fixtures/demo.json`. Mettre à jour les tests Rust qui le nomment : `src/tests/domains.rs`
    (5 tests échouent actuellement : `calendar_data`, `events_crud_and_rules`, `public_events_and_pages`,
    `select_options_are_scoped`, `update_event_regenerates_a_unique_slug_only_when_the_name_changes`)
    et les exemples de `src/slug.rs` s'ils dépendent des fixtures.
12. Réservé au web (rien à porter, listé par souci d'exhaustivité) : règle unique de mot de passe (Q-08,
    `PASSWORD_RULES`), `check_email_verification`, `verify_email` avec `newPassword` et renvoyant
    `CurrentUser`, `resend_set_password_email`, `params.password_not_set` de `email_requires_login`
    (atteignable uniquement sur le web : les cibles locales ne créent jamais de comptes), 404 des pages d'entités inconnues
    (Q-04), pas d'administrateur local dans les initialisations web (Q-34).

## 12. Bénévoles (docs/VOLUNTEERS.md)

Gestion des bénévoles d'un événement (`docs/VOLUNTEERS.md` §C, fonctionnalités V-01..V-17, règles BR-V-01..16).
TS : `src/lib/backend/commands/volunteer-*.ts`, `volunteers.ts`, `volunteering.ts` (utilitaires dans
`volunteer-common.ts`) ; chaque commande est dans le registre **partagé** (toutes les cibles). Schéma :
`database/migrations/0004-volunteers.sql`. Contrat : `tests/contract/scenarios/volunteers.json`
(passe sur les deux backends). Rust : `src-tauri/src/commands/<name>.rs` + `src-tauri/src/entities/volunteer*.rs`.
Colonne Statut : ✅ = TS et Rust faits.

### 12.1 Conventions du module

- **Permissions** (§1.4, `permissions.ts`, matrice partagée `tests/contract/permissions.json`) : trois
  nouvelles permissions, toutes « administrateur ou utilisateur listé dans `subject.creator_ids` » (la règle de propriété par défaut) :
  - `volunteering.manage` — sujet `{ creator_ids: <event creators> }` : équipes, bénévoles
    (candidatures) et leurs statuts ;
  - `volunteer_team.manage` — sujet `{ creator_ids: <event creators> + <leads of the team> }` :
    postes, créneaux de bénévoles, affectations et présence d'une équipe ;
  - `volunteer.view` — sujet `{ creator_ids: <event creators> + <leads of every team of the
    event> }` : toute lecture du module (un responsable d'équipe voit tout l'événement : équipes, postes, créneaux,
    bénévoles, vue d'ensemble).
- **Périmètre des listes** des non-administrateurs (`list_volunteer_*`, `list_volunteers`) : les lignes dont l'événement est créé
  par l'utilisateur OU a une équipe dirigée par l'utilisateur (périmètre `volunteer.view`). Les administrateurs voient tout.
- Toutes les commandes du module ont l'accès `user`, sauf `get_volunteer_registration` et
  `register_volunteer` (`public`). Dans `tauri`/`demo`, l'administrateur local fait tout (D-4),
  y compris candidater comme bénévole (l'e-mail de son compte est utilisé).
- **Références d'identifiants dans le payload** (`event_id`, `team_id`, `post_id`) : absente/vide → `validators.required` ;
  inconnue → `validators.not_found` ; à la **création**, un parent existant que l'utilisateur ne peut pas gérer →
  `forbidden` levée immédiatement (avant les autres violations ; l'ordre « forbidden → validation » du §1.3
  vaut pour la mise à jour, où le parent est celui stocké) ; à la **mise à jour**, un parent différent →
  `validators.cannot_change` (les parents ne changent jamais).
- **Ensembles de chaînes** (BR-V-04 : `skills`, `required_skills`, `team_ids` ; `lead_ids` ne reçoit que le
  nettoyage/dédoublonnage, pas les limites de longueur/nombre) : absent/`null` →
  `[]` ; pas un tableau de chaînes → `invalid_params` ; éléments nettoyés des espaces, éléments vides écartés, doublons
  écartés en gardant la première graphie (insensible à la casse pour `skills`/`required_skills`, exacte pour les
  identifiants). Puis au plus une violation de chaque, dans cet ordre : un élément de plus de 255 caractères →
  `validators.too_long` `{max: 255}` ; plus de 50 éléments → `validators.too_many` `{max: 50}`.
  Stockés en tableaux JSON (`skills`, `required_skills`) ou en lignes de jointure (identifiants).
- **Disponibilités** (BR-V-05) : `{ starts_at, ends_at }[]` ; absent/`null` → `[]` ; pas un tableau
  d'objets → `invalid_params` ; un élément dont les dates sont absentes, ne sont pas des chaînes, sont impossibles à analyser ou avec
  `starts_at >= ends_at` → UNE violation `validators.availability_invalid` sur `availabilities`
  (éléments incorrects écartés). Stockées triées par `starts_at`, `ends_at` ; doublons exacts écartés. Liste vide
  = disponible en permanence.
- **Couleur** (`color`) : `null`/absente/vide → `null` ; `#rrggbb` (casse quelconque) stockée en minuscules ; sinon
  `validators.color_invalid`.
- **Entiers positifs ou nuls** (`min_volunteers`, `max_volunteers`) : absent → valeur par défaut ; `null` autorisé
  pour `max_volunteers` uniquement ; un nombre JSON qui n'est pas un entier ≥ 0 →
  `validators.integer_invalid` ; tout autre type JSON → `invalid_params`.
- Les textes libres (`description`, `instructions`, `message`, `notes`) sont nettoyés des espaces, `""` autorisé, stockés
  comme `''` (jamais `NULL`). Les textes optionnels (`email`, `phone`) suivent le §1.1 (`NULL`, ≤ 255,
  `email` strict BR-055).
- **Capacité / remplissage** (BR-V-02, BR-V-15) : `capacity = max_volunteers ?? min_volunteers` ;
  `fill_status` = `understaffed` quand `confirmed < min_volunteers`, sinon `full` quand
  `confirmed >= capacity`, sinon `ok` (donc `min = max = 0` donne `full`).
- **Minutes** (BR-V-14) : minutes entières entre deux dates-heures locales, arrondies à l'inférieur, jamais négatives.
  `planned_minutes` d'une affectation = durée du créneau quand elle est `confirmed`, sinon 0 ; `worked_minutes` =
  `checked_out_at − checked_in_at` quand les deux sont renseignés, sinon 0.
- **Chevauchement** (BR-V-09 règle 4) : une autre affectation **confirmée** du même bénévole dont le créneau
  vérifie `other.starts_at < shift.ends_at AND other.ends_at > shift.starts_at` (des créneaux adjacents
  ne se chevauchent pas). **Disponible** (règle 6) : aucune disponibilité déclarée, ou une disponibilité avec
  `a.starts_at <= shift.starts_at AND a.ends_at >= shift.ends_at`.
- **Promotion depuis la liste d'attente** (BR-V-11) : après la suppression d'une affectation **confirmée**, et seulement tant que
  le créneau a moins d'affectations confirmées que sa capacité, la première affectation `waitlisted` du
  créneau par `created_at`, puis identifiant, dont le bénévole n'a pas d'affectation confirmée qui chevauche, devient
  `confirmed` (une promotion par place libérée ; même transaction).
- **Libération** (BR-V-13) : quand une candidature passe en `rejected` ou `withdrawn` (par n'importe quelle commande), ses
  affectations **sans arrivée pointée** sont supprimées dans l'ordre `created_at`, identifiant, chaque affectation confirmée
  appliquant la promotion ; les affectations avec arrivée pointée restent.
- Dates-heures : §1.1 (`YYYY-MM-DDTHH:mm:ss` en sortie, `HH:mm` accepté en entrée). `check_in_volunteer` utilise
  l'horloge du contexte.

### 12.2 Équipes (`volunteer-teams.ts`, V-02)

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `list_volunteer_teams` | `ListParams` + `eventId` optionnel — tris `name`, `event_name`, `created_at` ; par défaut `name asc` ; recherche sur le nom de l'équipe et le nom de l'événement | `Paginated<VolunteerTeam>` | `invalid_params` | user (périmètre bénévoles) | ✅ |
| `get_volunteer_team` | `teamId` | `VolunteerTeam` | `not_found`, `forbidden` | user (`volunteer.view`) | ✅ |
| `create_volunteer_team` | `payload: VolunteerTeamPayload` | `VolunteerTeam` | `forbidden`, `validation_failed` | user (`volunteering.manage` sur l'événement du payload) | ✅ |
| `update_volunteer_team` | `teamId`, `payload` | `VolunteerTeam` | `not_found`, `forbidden`, `validation_failed` | user (`volunteering.manage`) | ✅ |
| `delete_volunteer_team` | `teamId` | `null` | `not_found`, `forbidden`, `conflict` (`volunteer_post`) | user (`volunteering.manage`) | ✅ |

`VolunteerTeam = { id, event_id, event_name, name, description, color, lead_ids, leads, posts_count,
created_at, updated_at }` : `lead_ids` triés par identifiant d'utilisateur ; `leads` = des `Ref` `"username (email)"`
triés par nom d'utilisateur `COLLATE NOCASE`, puis par identifiant. Payload `{ event_id, name, description?, color?,
lead_ids? }`. Violations dans cet ordre : `name` (`validators.name_blank`, `too_long`), `event_id`,
`color`, `lead_ids` (utilisateur inconnu → une seule `validators.user_not_found`). `lead_ids` omis : `[]` à la
création, **inchangé** à la mise à jour (`null` → `[]`). Supprimer une équipe supprime ses responsables (cascade).

### 12.3 Postes (`volunteer-posts.ts`, V-03)

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `list_volunteer_posts` | `ListParams` + `eventId`, `teamId` optionnels — tris `name`, `team_name`, `created_at` ; par défaut `name asc` ; recherche sur le nom du poste et le nom de l'équipe | `Paginated<VolunteerPost>` | `invalid_params` | user (périmètre bénévoles) | ✅ |
| `get_volunteer_post` | `postId` | `VolunteerPost` | `not_found`, `forbidden` | user (`volunteer.view`) | ✅ |
| `create_volunteer_post` | `payload: VolunteerPostPayload` | `VolunteerPost` | `forbidden`, `validation_failed` | user (`volunteer_team.manage` sur l'équipe du payload) | ✅ |
| `update_volunteer_post` | `postId`, `payload` | `VolunteerPost` | `not_found`, `forbidden`, `validation_failed` | user (`volunteer_team.manage`) | ✅ |
| `delete_volunteer_post` | `postId` | `null` | `not_found`, `forbidden`, `conflict` (`volunteer_shift`) | user (`volunteer_team.manage`) | ✅ |

`VolunteerPost = { id, team_id, team_name, team_color, event_id, event_name, name, instructions,
required_skills, booth_id, booth_label, shifts_count, created_at, updated_at }` (`booth_label` =
libellé BR-050 ou `null`). Payload `{ team_id, name, instructions?, required_skills?, booth_id? }`.
Violations dans cet ordre : `name`, `team_id`, `required_skills` (ensemble de chaînes, insensible à la casse),
`booth_id` (inconnu → `validators.not_found` ; hors du lieu de l'événement de l'équipe →
`validators.booth_not_in_venue`, BR-V-03).

### 12.4 Créneaux de bénévoles (`volunteer-shifts.ts`, V-04, V-05)

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `list_volunteer_shifts` | `ListParams` + `eventId`, `teamId`, `postId` optionnels — tris `starts_at`, `post_name`, `team_name` ; par défaut `starts_at asc` ; recherche sur le nom du poste et le nom de l'équipe | `Paginated<VolunteerShift>` | `invalid_params` | user (périmètre bénévoles) | ✅ |
| `get_volunteer_shift` | `shiftId` | `VolunteerShift` | `not_found`, `forbidden` | user (`volunteer.view`) | ✅ |
| `create_volunteer_shift` | `payload: VolunteerShiftPayload` | `VolunteerShift` | `forbidden`, `validation_failed`, `invalid_params` | user (`volunteer_team.manage` sur l'équipe du poste) | ✅ |
| `update_volunteer_shift` | `shiftId`, `payload` | `VolunteerShift` | `not_found`, `forbidden`, `validation_failed`, `invalid_params` | user (`volunteer_team.manage`) | ✅ |
| `delete_volunteer_shift` | `shiftId` | `null` | `not_found`, `forbidden`, `conflict` (`volunteer_assignment` : confirmées + en liste d'attente) | user (`volunteer_team.manage`) | ✅ |

`VolunteerShift = { id, post_id, post_name, team_id, team_name, team_color, event_id, event_name,
booth_label, time_slot_id, time_slot, starts_at, ends_at, min_volunteers, max_volunteers, capacity,
is_open, confirmed_count, waitlisted_count, fill_status, created_at, updated_at }` ; `booth_label` =
le stand du poste ; `time_slot` = `{ id, booth_label, starts_at, ends_at, activity_name }` (V-05 : le
nom de la première activité programmée `accepted` du créneau par `updated_at`, identifiant ; sinon `null`) ou
`null`. Payload `{ post_id, starts_at, ends_at, min_volunteers? = 1, max_volunteers? = null,
is_open? = true, time_slot_id? }` (PUT : les champs omis prennent ces valeurs par défaut). Violations dans cet
ordre : `post_id`, `starts_at`, `ends_at` (dates-heures du §1.1), BR-V-01 (`starts_at`
`validators.starts_before_ends` + `ends_at` `validators.ends_after_starts` ; les créneaux peuvent se situer en dehors
des dates de l'événement : montage/démontage), `min_volunteers`, `max_volunteers` (`integer_invalid` ; puis
`validators.max_below_min` quand `max < min` et que `min` est valide), `time_slot_id` (inconnu →
`validators.not_found` ; créneau d'un autre événement → `validators.time_slot_not_in_event`). `is_open`
non booléen → `invalid_params`.

### 12.5 Bénévoles / candidatures (`volunteers.ts`, V-07, V-08, V-17)

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `list_volunteers` | `ListParams` + `eventId`, `status` optionnels (l'un de `pending`, `accepted`, `rejected`, `withdrawn` ; `""`/`null` = tous ; sinon `invalid_params`), `teamId` (équipe préférée) — tris `name`, `status`, `created_at` ; par défaut `name asc` ; recherche sur le nom, l'e-mail, le téléphone, les compétences (texte JSON) | `Paginated<Volunteer>` | `invalid_params` | user (périmètre bénévoles) | ✅ |
| `get_volunteer` | `volunteerId` | `Volunteer` | `not_found`, `forbidden` | user (`volunteer.view`) | ✅ |
| `create_volunteer` | `payload: VolunteerPayload` | `Volunteer` | `invalid_params`, `forbidden`, `validation_failed` | user (`volunteering.manage` sur l'événement du payload) | ✅ |
| `update_volunteer` | `volunteerId`, `payload` | `Volunteer` | `not_found`, `forbidden`, `invalid_params`, `validation_failed` | user (`volunteering.manage`) | ✅ |
| `set_volunteer_status` | `volunteerId`, `status` | `Volunteer` | `invalid_params`, `not_found`, `forbidden` | user (`volunteering.manage`) | ✅ |
| `delete_volunteer` | `volunteerId` | `null` | `not_found`, `forbidden`, `conflict` (`volunteer_assignment` : celles avec arrivée pointée) | user (`volunteering.manage`) | ✅ |

`Volunteer = { id, event_id, event_name, user_id, username, name, email, phone, skills, message,
notes, status, team_ids, teams, availabilities, confirmed_count, waitlisted_count, planned_minutes,
worked_minutes, created_at, updated_at }` : `teams` (des `Ref`) et `team_ids` triés par nom d'équipe
`COLLATE NOCASE`, puis par identifiant ; `availabilities` triées ; chiffres additionnés sur les
affectations du bénévole (§12.1). `notes` est interne : jamais renvoyé par les commandes destinées aux bénévoles.
Payload `{ event_id, name, email?, phone?, skills?, team_ids?, availabilities?, message?, notes?,
status? }` : `status` ne faisant pas partie des quatre → `invalid_params` (vérifié en premier) ; `accepted` par défaut à la
création, **inchangé** s'il est omis à la mise à jour. Violations dans cet ordre : `name`, `event_id`, `email`
(`too_long`, `email_invalid`), `phone` (`too_long`), `skills`, `team_ids` (équipes de l'événement,
sinon une seule `validators.not_found`), `availabilities`.
`create_volunteer` (BR-V-08) : quand `email` correspond (sans tenir compte de la casse) à un compte qui n'a pas encore de
candidature sur cet événement (le premier par identifiant), `user_id` = ce compte ; sinon `null`. Aucun compte
n'est jamais créé par les organisateurs. `update_volunteer` : PUT sur tous les champs, `user_id` ne change jamais ;
listes remplacées ; un `status` modifié applique BR-V-13 (§12.1, après la mise à jour, même transaction).
`set_volunteer_status` : même statut → sans effet ; sinon BR-V-13. `delete_volunteer` : refusé tant
qu'une affectation a une arrivée pointée ; sinon les autres affectations sont libérées (promotion, §12.1) et la
ligne supprimée avec ses préférences et disponibilités (cascade).

### 12.6 Affectations et présence (`volunteer-assignments.ts`, V-09, V-11, V-12)

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `assign_volunteer` | `shiftId`, `volunteerId`, `force?` (booléen, `false` par défaut) | `VolunteerAssignment` (`confirmed`) | `invalid_params`, `not_found`, `forbidden`, `conflict` | user (`volunteer_team.manage` sur l'équipe du créneau) | ✅ |
| `unassign_volunteer` | `assignmentId` | `null` | `not_found`, `forbidden` | user (`volunteer_team.manage`) | ✅ |
| `check_in_volunteer` | `assignmentId` | `VolunteerAssignment` | `not_found`, `forbidden`, `conflict` | user (`volunteer_team.manage`) | ✅ |
| `check_out_volunteer` | `assignmentId`, `at?` (date-heure, maintenant par défaut) | `VolunteerAssignment` | `not_found`, `forbidden`, `validation_failed`, `conflict` | user (`volunteer_team.manage`) | ✅ |
| `mark_volunteer_no_show` | `assignmentId` | `VolunteerAssignment` | `not_found`, `forbidden`, `conflict` | user (`volunteer_team.manage`) | ✅ |
| `reset_volunteer_attendance` | `assignmentId` | `VolunteerAssignment` | `not_found`, `forbidden`, `conflict` | user (`volunteer_team.manage`) | ✅ |

`VolunteerAssignment = { id, shift_id, volunteer_id, volunteer_name, status, checked_in_at,
checked_out_at, no_show, planned_minutes, worked_minutes, created_at, updated_at }`.

Ordre de `assign_volunteer` (BR-V-09) : `not_found` (créneau, puis bénévole) → `forbidden` → conflits,
le premier qui échoue l'emporte : `errors.volunteer_wrong_event` (bénévole d'un autre événement) →
`errors.volunteer_already_assigned` (toute affectation du bénévole sur ce créneau, liste d'attente
comprise) → `errors.volunteer_not_accepted` → `errors.volunteer_overlap` →
`errors.volunteer_shift_full` (confirmées ≥ capacité) → `errors.volunteer_unavailable` (ignorée
quand `force: true` ; `force` ne contourne que les disponibilités). `is_open` ne s'applique pas aux organisateurs.
`unassign_volunteer` : supprime l'affectation quel que soit son état (arrivée pointée comprise), puis la
promotion si elle était confirmée.
Présence (BR-V-12), uniquement sur les affectations **confirmées** (sinon `conflict`
`errors.volunteer_not_confirmed`, après `forbidden`) :
- `check_in_volunteer` : `checked_in_at` = maintenant, `checked_out_at` = `NULL`, `no_show` = 0 (un
  second pointage d'arrivée recommence la présence) ;
- ordre de `check_out_volunteer` : `not_found` → `forbidden` → `at` non vide et impossible à analyser →
  `validation_failed` `[{ field: 'at', message: 'validators.datetime_invalid' }]` → non confirmée →
  arrivée non pointée (`conflict` `errors.volunteer_not_checked_in`) → `at` < `checked_in_at` →
  `validation_failed` `[{ field: 'at', message: 'validators.check_out_before_check_in' }]` ; positionne
  `checked_out_at` = `at` (l'égalité avec l'arrivée est autorisée) ;
- `mark_volunteer_no_show` : `checked_in_at` = `checked_out_at` = `NULL`, `no_show` = 1 ;
- `reset_volunteer_attendance` : `checked_in_at` = `checked_out_at` = `NULL`, `no_show` = 0.

### 12.7 Page « Bénévolat » d'un événement (`volunteering.ts`, V-13, V-14)

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `list_volunteering_events` | — | `Ref[]` des événements dont l'utilisateur peut voir le bénévolat (administrateur : tous ; sinon périmètre `volunteer.view`), triés par `starts_at desc`, nom `COLLATE NOCASE`, identifiant | — | user | ✅ |
| `get_volunteering_overview` | `eventId` | `VolunteeringOverview` | `not_found`, `forbidden` | user (`volunteer.view`) | ✅ |

`VolunteeringOverview = { event, can_manage, managed_team_ids, teams, posts, shifts, volunteers,
status_counts, unassigned_volunteer_ids, totals }` :
- `event` = `{ id, name, slug, starts_at, ends_at, is_published, allow_volunteer_registration }` ;
- `can_manage` = `volunteering.manage` sur l'événement ; `managed_team_ids` = toutes les équipes quand
  `can_manage`, sinon les équipes que l'utilisateur dirige (dans l'ordre de `teams`) — l'interface ne propose des actions d'écriture
  que sur celles-ci ;
- `teams` : `VolunteerTeamStats` `{ id, name, description, color, lead_ids, …VolunteerFillStats }`
  triées par nom `COLLATE NOCASE`, identifiant ;
- `posts` : `VolunteerPostStats` `{ id, team_id, name, instructions, required_skills, booth_id,
  booth_label, …VolunteerFillStats }` triés par nom d'équipe, identifiant d'équipe, nom de poste, identifiant de poste ;
- `shifts` : `VolunteerShiftDetail` = `VolunteerShift` + `assignments: VolunteerAssignment[]`
  (confirmées d'abord, puis en liste d'attente, chacune par `created_at`, identifiant) ; créneaux triés par `starts_at`, nom
  de poste `COLLATE NOCASE`, identifiant ;
- `volunteers` : tous les `Volunteer` de l'événement triés par nom `COLLATE NOCASE`, identifiant ;
- `status_counts` = `{ pending, accepted, rejected, withdrawn }` (les quatre clés, zéros compris) ;
- `unassigned_volunteer_ids` : bénévoles `accepted` sans affectation confirmée, dans l'ordre de `volunteers` ;
- `VolunteerFillStats = { needed, capacity, confirmed, waitlisted, shifts_count,
  understaffed_count }` (BR-V-15) : sommes, sur les créneaux de l'équipe / du poste / de l'événement, de
  `min_volunteers`, `capacity`, `confirmed_count`, `waitlisted_count`, 1, et 1 quand
  `fill_status = 'understaffed'` ; `totals` ajoute `planned_minutes` et `worked_minutes` (sommes sur
  les bénévoles).

### 12.8 Commandes destinées aux bénévoles (`volunteer-public.ts`, V-06, V-10, V-15)

| Commande | Paramètres | Résultat | Erreurs | Accès | Statut |
|---|---|---|---|---|---|
| `get_volunteer_registration` | `slug` | `VolunteerRegistrationPage` | `not_found` (slug inconnu ou non publié) | public | ✅ |
| `register_volunteer` | `eventId`, `payload: VolunteerRegistrationPayload`, `locale?` (`fr`\|`en`, par défaut `fr`) | `MyVolunteerApplication` (`pending`) | `not_found`, `conflict`, `validation_failed` | public | ✅ |
| `get_my_volunteering` | `slug` | `MyVolunteering` | `not_found` (slug inconnu ou non publié) | user | ✅ |
| `sign_up_volunteer_shift` | `shiftId` | `VolunteerAssignment` (`confirmed`, ou `waitlisted` quand le créneau est complet) | `not_found`, `conflict` | user | ✅ |
| `withdraw_volunteer_shift` | `assignmentId` | `null` | `not_found`, `forbidden`, `conflict` | user | ✅ |
| `withdraw_volunteer_application` | `volunteerId` | `MyVolunteerApplication` (`withdrawn`) | `not_found`, `forbidden`, `conflict` | user | ✅ |

`VolunteerRegistrationPage = { event: PublicEventSummary, is_open, teams: PublicVolunteerTeam[],
application_status }` : `is_open` = `allow_volunteer_registration` ; `teams` = `{ id, name,
description, color }` triées par nom `COLLATE NOCASE`, identifiant (toujours fournies, même quand les inscriptions sont fermées) ;
`application_status` = statut de la candidature de l'utilisateur du contexte sur l'événement, `null` pour un
anonyme ou en l'absence de candidature. `MyVolunteerApplication` = `Volunteer` sans `event_name`, `user_id`,
`username`, `notes` ni les chiffres : `{ id, event_id, name, email, phone, skills, message, status,
team_ids, teams, availabilities, created_at, updated_at }`.

Ordre de `register_volunteer` (BR-V-06, BR-V-07) : `not_found` (événement inconnu ou non publié) →
`conflict` `event.error.cannot_register_volunteer` (indicateur désactivé) → `conflict`
`errors.volunteer_already_registered` (l'utilisateur du contexte a déjà une candidature sur l'événement,
quel que soit son statut ; BR-V-06 : une candidature par compte et par événement) → validation, dans cet ordre : les
règles d'e-mail « qui agit » du §7 (utilisateur du contexte → `payload.email` ignoré, l'e-mail de son compte est
stocké ; anonyme → `email_blank`, `email_invalid`, `email_requires_login` (+ `params`), inconnu →
compte créé automatiquement après la validation, BR-030/Q-07), `name` (`name_blank`, `too_long`), `phone`
(`too_long`), `skills`, `team_ids` (équipes de l'événement), `availabilities` → une seule transaction :
création du compte si nécessaire, candidature `pending` avec `user_id` = l'utilisateur du contexte ou le nouveau
compte, `notes` = `''` ; puis l'e-mail de définition du mot de passe sur la cible web (comme au §7). Un
visiteur anonyme dont l'e-mail est inconnu ne peut donc candidater qu'une fois par e-mail (la seconde tentative se heurte à
`email_requires_login`).

`MyVolunteering = { event: PublicEventSummary, allow_volunteer_registration, application,
assignments, open_shifts, planned_minutes, worked_minutes }` pour l'utilisateur du contexte : `application`
vaut `null` (et tout le reste est vide/0) quand l'utilisateur n'a pas candidaté ;
`assignments` = `MyVolunteerAssignment[]` `{ id, shift_id, status, checked_in_at, checked_out_at,
no_show, starts_at, ends_at, post_name, post_instructions, team_name, booth_label, can_withdraw }`
(tous les statuts de la candidature ; triées par `starts_at` du créneau, nom du poste, identifiant ; `can_withdraw` = arrivée non
pointée) ; `open_shifts` = uniquement quand la candidature est `accepted` : tous les créneaux `is_open` de
l'événement sur lesquels le bénévole n'a pas d'affectation, triés comme dans la vue d'ensemble, sous forme de `OpenVolunteerShift` `{ id,
post_id, post_name, post_instructions, required_skills, team_id, team_name, team_color,
booth_label, starts_at, ends_at, capacity, confirmed_count, waitlisted_count, fill_status,
overlaps, available }` (`overlaps`/`available` = contrôles du §12.1 pour ce bénévole ; les créneaux complets sont
listés : s'y inscrire place le bénévole en liste d'attente) ; minutes additionnées sur les affectations.

Ordre de `sign_up_volunteer_shift` (BR-V-10) : `not_found` (créneau ; puis l'utilisateur n'a pas de candidature sur
l'événement du créneau) → conflits : `errors.volunteer_not_accepted` → `errors.volunteer_shift_closed`
(`!is_open`) → `errors.volunteer_already_assigned` → `errors.volunteer_overlap` →
`errors.volunteer_unavailable` (jamais forcé) → insertion en `confirmed`, ou en `waitlisted` quand les confirmées ≥
capacité.
`withdraw_volunteer_shift` (BR-V-11) : `not_found` → `forbidden` (pas la propre affectation de l'utilisateur,
administrateurs compris : les organisateurs utilisent `unassign_volunteer`) → `conflict`
`errors.volunteer_already_checked_in` → supprimée, promotion si elle était confirmée.
`withdraw_volunteer_application` (BR-V-13) : `not_found` → `forbidden` (pas la propre
candidature de l'utilisateur, administrateurs compris) → `conflict` `errors.volunteer_application_closed` (déjà
`rejected` ou `withdrawn`) → statut `withdrawn` + libération (§12.1).

### 12.9 Rust

Reproduit dans `src-tauri/` (tous les scénarios bénévoles passent sur Rust) : `Event.allow_volunteer_registration`,
les bloqueurs de `delete_event` (`volunteer_team`, `volunteer` après `time_slot`), `delete_booth`
(`volunteer_post` après `time_slot`) et `delete_time_slot` (`volunteer_shift` après
`scheduled_activity`), nombres nuls omis ; les trois permissions ; les 35 commandes (un fichier chacune dans
`src-tauri/src/commands/`, règles dans `src-tauri/src/entities/volunteer*.rs`). La migration 0004 est
embarquée par `build.rs`.
