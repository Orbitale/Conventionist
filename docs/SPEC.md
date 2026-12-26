# Conventionist : spécification fonctionnelle (extraite de l'application Symfony historique)

> **Archive.** Ce document décrit une version de Conventionist dont le code a été supprimé du dépôt
> (dernier état : commit `bef2e56`). Il ne décrit pas l'application actuelle : voir
> `docs/FUNCTIONAL-SPECS.md`, `docs/ARCHITECTURE.md` et `docs/API-CONTRACT.md`.

Statut : spécification de référence pour la réécriture SvelteKit + Tauri.
Source de vérité : l'application historique Symfony 7.4 / Doctrine / EasyAdmin 5 à la racine du dépôt.
Chaque `file:line` ci-dessous est relatif à la racine du dépôt. Les numéros de ligne correspondent au code historique au
commit `d3943ab`.

Règles d'utilisation de ce document :

- Les éléments ont des identifiants stables : `BR-xxx` (règles métier), `PUB-xxx` (pages et parcours publics), `ADM-xxx`
  (back-office), `AUTH-xxx` (parcours d'authentification), `OQ-xxx` (questions ouvertes / bugs historiques). Les revues
  font référence à ces identifiants. Ne jamais renuméroter ; ajouter les nouveaux identifiants à la fin d'une section.
- La spécification décrit ce que l'application historique **fait**. Lorsque le comportement historique semble erroné, il est
  décrit tel quel et signalé par un `OQ-xxx`. La réécriture ne doit pas le « corriger » silencieusement : l'orchestrateur
  ou le product owner tranche à partir de la liste des questions ouvertes (section 7).
- Cibles : `web` (application hébergée multi-utilisateur avec connexion), `tauri` (bureau/mobile, un unique administrateur
  local intégré, sans connexion), `demo` (navigateur uniquement, un unique administrateur local intégré, sans connexion,
  données de démonstration préchargées). « all » désigne les trois cibles.

---

## 1. Glossaire et modèle du domaine

### 1.1 Glossaire

| Terme (EN / libellé UI FR) | Signification |
|---|---|
| Event / Évènement | Une convention, un salon, une journée d'ateliers... Possède des dates, un lieu, des créneaux horaires, des options pour les propositions et inscriptions du public. |
| Venue / Lieu d'accueil | Un lieu physique. Trois niveaux en dessous : Floor → Room → Booth. Peut contenir une image de carte/plan. |
| Floor / Étage | Premier niveau d'un lieu (« étages ou zones d'accueil »). |
| Room / Salle | Deuxième niveau (« salles, tentes, sous-zones »). |
| Booth / Stand | Troisième niveau, l'endroit où se déroule une activité (« stands ou zones d'activité spécifiques »). |
| Time slot / Créneau horaire | Une période (début, fin) sur un stand d'un évènement, pendant laquelle une activité peut être programmée. |
| Activity / Activité | Quelque chose proposé par quelqu'un (session de jeu, concert...). Indépendante des évènements. |
| Scheduled activity / Activité programmée (« Programmation » dans le menu FR) | Une activité proposée sur un créneau horaire, avec un état de validation (`created`, `pending_review`, `rejected`, `accepted`). |
| Attendee / Participant | Une inscription d'une personne (ou d'un groupe) à une activité programmée acceptée. |
| Creators / Créateurs | Utilisateurs qui possèdent (peuvent gérer) un Event, un Venue ou une Activity. La propriété se propage vers le bas de la hiérarchie. |
| Equipment / Matériel | Dictionnaire libre `name → quantity` sur Activity (nécessaire), Booth et TimeSlot (disponible). |
| Visitor / creator | Un utilisateur connecté sans `ROLE_ADMIN`. Il peut utiliser le back-office, restreint à ce qu'il possède. |

### 1.2 Conventions communes (toutes les entités)

- **Identifiants** : UUID string(36), généré en PHP à la construction avec UUID **v7**
  (`src/Entity/Field/Id.php:11-18`, `src/Entity/ResetPasswordRequest.php:24`). Le contrat d'architecture
  impose UUID v4 pour la réécriture ; les identifiants doivent dans tous les cas rester des chaînes opaques. Les identifiants des fixtures sont des
  littéraux v4 (section 6) et doivent être conservés tels quels.
- `isSameAs(other)` : même classe et même identifiant (`src/Entity/Field/Id.php:25-32`).
- **Horodatages** (`created_at`, `updated_at`, DATETIME NOT NULL) : initialisés à « maintenant » à la construction
  (`src/Entity/Field/Timestampable.php:11-22`) et maintenus par Gedmo `TimestampableEntity`
  (`updated_at` rafraîchi à chaque mise à jour). Présents sur : Activity, Event, ScheduledActivity, TimeSlot,
  User, Venue. **Absents** de Floor, Room, Booth, Attendee, ResetPasswordRequest.
- Les **setters de nom** convertissent `null` en `''` (p. ex. `src/Entity/Event.php:221-224`) ; la contrainte `NotBlank`
  le rejette ensuite.
- **Description** (TEXT NOT NULL, défaut `''`, le setter convertit `null` en `''`) :
  `src/Entity/Field/Description.php:10-21`.
- Les colonnes **Equipment** sont JSON NOT NULL avec défaut `[]` ; en pratique un objet JSON `{ "<name>": <qty> }`
  (`src/Form/Type/AssociativeArrayType.php:16-35`). Voir BR-037.
- La base de données est MySQL/MariaDB dans l'existant (`.env` `DATABASE_URL`), schéma dans
  `migrations/Version20250319080855.php`. La réécriture utilise SQLite (voir le contrat d'architecture).

### 1.3 Entités

Les messages de contrainte sont cités ; lorsqu'aucun n'est indiqué, le message Symfony par défaut s'applique (traduit par
le catalogue du validateur Symfony, p. ex. "This value should not be blank." / "Cette valeur ne doit pas être
vide.").

#### User (table `user`) — `src/Entity/User.php`

| Champ | Colonne / type | Null | Défaut | Contraintes / notes | Preuve |
|---|---|---|---|---|---|
| id | `id` varchar(36) PK | non | uuid | | `Field/Id.php:11-13` |
| username | `username` varchar(180), UNIQUE `UNIQ_IDENTIFIER_USERNAME` | non | | `NotBlank("Please enter a username")` ; `UniqueEntity(username, "There is already an account with this username")`. C'est l'identifiant utilisateur Symfony. | `User.php:15,17,24-26,82-85` |
| email | `email` varchar(255), UNIQUE `UNIQ_IDENTIFIER_EMAIL` | non | | `NotBlank("Please enter an email")`, `Email()` (mode par défaut). **Pas de UniqueEntity sur l'e-mail** (contrainte en base uniquement, voir OQ-021). | `User.php:16,28-31` |
| roles | `roles` JSON | non | `[]` | `getRoles()` ajoute toujours `ROLE_USER` (sans doublon). Le tableau stocké contient ce qui a été ajouté (`ROLE_ADMIN` en pratique). | `User.php:34-35,100-121` |
| password | `password` varchar(255) | non | | Haché (hasher `auto` : bcrypt/argon). | `User.php:37-38`, `config/packages/security.yaml:3-4` |
| passwordConfirmationToken | `password_confirmation_token` varchar(255) | oui | null | Écrit uniquement par la création d'utilisateur en administration (BR-043) ; jamais lu. | `User.php:40-41,138-141` |
| emailConfirmed | `email_confirmed_at` datetime_immutable | oui | null | `isEmailConfirmed()` ⇔ non null ; `setEmailConfirmed(true)` met la date actuelle, `false` met null. | `User.php:43-44,148-161` |
| timezone | `timezone` varchar(255) | non | `Europe/Paris` | Utilisé par le calendrier pour afficher les heures. Aucune interface pour le modifier. | `User.php:46-47` |
| locale | `locale` varchar(255) | non | `fr` | Utilisé pour la langue de l'interface des utilisateurs connectés (AUTH-012). Aucune interface pour le modifier après l'inscription. | `User.php:49-50` |
| createdAt / updatedAt | datetime | non | maintenant | | `User.php:21-22,56-60` |
| formNewRoles, formNewPassword | non persistés | | | Aides du formulaire d'administration (ADM-020). `eraseCredentials()` met `formNewPassword` à null. | `User.php:52-54,143-146` |

Dérivé : `__toString()` = `"<username> (<email>)"` (`User.php:62-65`) ; `isOwnerOf(subject)` = les
`getCreators()` du sujet contiennent un utilisateur de même identifiant (`User.php:67-70`).

#### ResetPasswordRequest (`reset_password_request`) — `src/Entity/ResetPasswordRequest.php`

Champs issus de `ResetPasswordRequestTrait` de SymfonyCasts : `selector` varchar(20), `hashed_token`
varchar(100), `requested_at`, `expires_at` (tous NOT NULL), `user_id` FK → user NOT NULL
(`migrations/Version20250319080855.php:110-120`). Web uniquement.

#### Venue (`venue`) — `src/Entity/Venue.php`

| Champ | Colonne | Null | Défaut | Contraintes / notes | Preuve |
|---|---|---|---|---|---|
| name | varchar(255) | non | `''` | `NotBlank("Please enter a name")` | `Venue.php:24-26` |
| address1, address2, state, zipCode, city, country, latitude, longitude | varchar(255) chacun (`zip_code`) | oui | null | Aucune contrainte. Latitude/longitude sont des chaînes. | `Field/Address.php:10-32` |
| contactName, contactEmail, contactPhone | varchar(255) | oui | null | `contactEmail` : `Email(mode: strict)`. **Exposé dans aucun formulaire.** | `Field/GenericContact.php:11-19` |
| mapImage | `map_image_data` varchar(255) | oui | null | Existant : chemin public `/uploads/maps/<file>`. Réécriture : data URL TEXT (contrat d'architecture). | `Field/MapImage.php:11-12` |
| mapWidth, mapHeight | int | oui | null | Calculés à partir de l'image (BR-040). | `Field/MapImage.php:14-18` |
| mapMimeType | varchar(255) | oui | null | Calculé à partir de l'image. | `Field/MapImage.php:20-21` |
| creators | M2M → User, table de jointure `venue_user` (ON DELETE CASCADE des deux côtés) | | vide | | `Field/Creators.php:13-14`, migration `:210-216,251-252` |
| floors | O2M → Floor (`mappedBy venue`, cascade persist/refresh) | | | `Assert\Valid` | `Venue.php:28-31` |
| createdAt/updatedAt | | | | | |

Dérivé : `__toString()` = name ; `getAddress()` = simple concaténation `address1.address2.zipCode.city.state.country`
**sans séparateurs** (`Field/Address.php:34-42`, OQ-030) ; `hasMapData()` = image, largeur et hauteur toutes
non nulles (`Field/MapImage.php:63-66`) ; `getMapJson()` est du code mort/cassé (OQ-031) ; `clone()` (BR-038).

#### Floor (`floor`) — `src/Entity/Floor.php`

| Champ | Colonne | Null | Contraintes | Preuve |
|---|---|---|---|---|
| name | varchar(255) | non | `NotBlank("Please enter a name")` | `Floor.php:17-19` |
| venue | `venue_id` FK → venue | non | `NotBlank` | `Floor.php:21-24` |
| rooms | O2M → Room (cascade persist/refresh) | | `Valid` | `Floor.php:26-29` |

Dérivé : `__toString()` = `"<venue> - <name>"` ; `getCreators()` = créateurs du lieu
(`Floor.php:37-40,79-82`) ; `getCalendarResourceJson()` (ADM-016) ; `clone(venue)` (BR-038).

#### Room (`room`) — `src/Entity/Room.php`

| Champ | Colonne | Null | Contraintes | Preuve |
|---|---|---|---|---|
| name | varchar(255) | non | `NotBlank("Please enter a name")` | `Room.php:17-19` |
| floor | `floor_id` FK → floor | non | `NotBlank` | `Room.php:21-24` |
| booths | O2M → Booth (cascade persist/refresh) | | `Valid` | `Room.php:26-29` |

Dérivé : `__toString()` = `"<floor> - <name>"` (donc `"<venue> - <floor> - <room>"`) ; `getCreators()` =
créateurs de l'étage (`Room.php:37-40,78-81`).

#### Booth (`booth`) — `src/Entity/Booth.php`

| Champ | Colonne | Null | Défaut | Contraintes | Preuve |
|---|---|---|---|---|---|
| name | varchar(255) | non | `''` | `NotBlank("Please enter a name")` (trait `Name`) | `Field/Name.php:11-13` |
| maxNumberOfParticipants | int | oui | null | `Type(int)`. Purement informatif (aucune vérification de capacité nulle part, OQ-017). | `Booth.php:19-21` |
| room | `room_id` FK → room | non | | | `Booth.php:23-25` |
| availableEquipment | JSON | non | `[]` | | `Booth.php:27-28` |
| allowAttendeeRegistration | tinyint(1) | non | `1` (true) | `Type(bool)`, `NotNull` | `Booth.php:30-33` |

Dérivé : `__toString()` = `"<room> - <name>"` (`Booth.php:40-43` ; à noter que le trait `Name` déclare aussi un
`__toString` = name, celui de la classe l'emporte) ; `getCreators()` = créateurs de la salle (`Booth.php:65-68`).

#### Event (`event`) — `src/Entity/Event.php`

| Champ | Colonne | Null | Défaut | Contraintes / notes | Preuve |
|---|---|---|---|---|---|
| name | varchar(255) | non | `''` | `NotBlank("Please enter a name")` | `Event.php:28-30` |
| slug | varchar(255) | non | | Gedmo `Slug(fields: [name])` : généré à partir du nom, unique (Gedmo ajoute `-1`, `-2`... en cas de collision). Non modifiable. Régénéré quand le nom change (défaut Gedmo `updatable: true`). | `Event.php:32-34` |
| description | TEXT | non | `''` | | `Field/Description.php` |
| contactName/Email/Phone | varchar(255) | oui | null | comme Venue ; **non exposés dans les formulaires** | `Field/GenericContact.php` |
| startsAt / endsAt | `starts_at`/`ends_at` DATETIME | non | | `startsAt` `LessThan(propertyPath: endsAt)` ; `endsAt` `GreaterThan(propertyPath: startsAt)` (messages par défaut) | `Field/StartEndDates.php:11-19` |
| published | `is_published` tinyint(1) | non | `0` | `Type(bool)`, `NotNull`. **Non exposé dans le formulaire d'administration et jamais lu** (OQ-010). | `Field/Published.php:11-14` |
| isOnlineEvent | `is_online_event` tinyint(1) | non | false (pas de défaut en base) | `Type(bool)`, `NotNull`. Purement informatif. | `Event.php:36-39` |
| allowActivityRegistration | tinyint(1) | non | `1` | Le public peut proposer des activités (PUB-007). | `Event.php:41-44` |
| allowAttendeeRegistration | tinyint(1) | non | `1` | Le public peut s'inscrire comme participant (PUB-006). | `Event.php:46-49` |
| locale | varchar(255) | oui | null | `Assert\Locale`. Non exposé, non utilisé. | `Event.php:51-53` |
| url | varchar(255) | oui | null | Non exposé, non utilisé. | `Event.php:55-56` |
| image | **non mappé** (UploadedFile) | | | Docblock `Assert\Image` (jpeg/png, minWidth 1000, minRatio 1.3, paysage uniquement) — syntaxe d'annotation, inactive. Code mort. | `Event.php:58-68` |
| venue | `venue_id` FK → venue | non | | `Valid` | `Event.php:70-73` |
| creators | M2M → User, `event_user` | | | | `Field/Creators.php` |
| timeSlots | O2M → TimeSlot | | | | `Event.php:75-77` |
| createdAt/updatedAt | | | | | |

Comportements dérivés : `getDays()` (BR-020), `getFloorsForPublicView(day)`, `getRoomsForPublicView(floor, day)`,
`getRoomSlotsForPublicView(room, day)` (BR-021), `getScheduledActivityById(id)` (lève
`RuntimeException` si absent, `Event.php:144-153`), `getCalendarResourceJson()`,
`getCalendarSchedulesJson(states)` (ADM-016).

#### TimeSlot (`time_slot`) — `src/Entity/TimeSlot.php`

| Champ | Colonne | Null | Défaut | Contraintes / notes | Preuve |
|---|---|---|---|---|---|
| event | `event_id` FK → event | non | | | `TimeSlot.php:23-25` |
| booth | `booth_id` FK → booth | non | | `NotBlank` | `TimeSlot.php:27-30` |
| startsAt / endsAt | DATETIME | non | | comme Event (LessThan/GreaterThan) | `Field/StartEndDates.php` |
| open | `is_open` tinyint(1) | non | `1` | `Type(bool)`, `NotNull`. **Exposé dans aucun formulaire** (OQ-013). | `TimeSlot.php:32-35` |
| availableEquipment | JSON | non | `[]` | | `TimeSlot.php:37-38` |
| scheduledActivities | O2M → ScheduledActivity | | | | `TimeSlot.php:40-42` |
| createdAt/updatedAt | | | | | |

Contraintes de classe : `isEventDateValid` (BR-007), `NoOverlappingTimeSlot` (BR-008).
Dérivé : `__toString()` = `"<booth> (⏲ Y-m-d H:i:s ➡ Y-m-d H:i:s)"` (`TimeSlot.php:63-66`) ;
`isDay(day)` (même `Y-m-d` que `startsAt`, `:93-96`) ; `hasAcceptedActivity()`, `getAcceptedActivity()`
(lève une exception s'il n'y en a pas, `:98-112`) ; `canBeShownToPublic(day)` (BR-018) ; `isClosedForPlanning()` (BR-017) ;
`getCreators()` = créateurs de l'évènement (`:144-147`). Inutilisés : `isInHour`, `getAcceptedScheduledActivities`,
`getDurationInHours` (bogué : renvoie des minutes, `Field/StartEndDates.php:44-47`).

#### Activity (`activities`) — `src/Entity/Activity.php`

| Champ | Colonne | Null | Défaut | Contraintes | Preuve |
|---|---|---|---|---|---|
| name | varchar(255) | non | `''` | `NotBlank("Please enter a name")` | `Activity.php:23-25` |
| maxNumberOfParticipants | int | oui | null | aucune (informatif) | `Activity.php:27-28` |
| neededEquipment | JSON | non | `[]` | | `Activity.php:30-31` |
| description | TEXT | non | `''` | | `Field/Description.php` |
| creators | M2M → User, `activity_user` | | | | |
| scheduledActivities | O2M → ScheduledActivity | | | `Valid` | `Activity.php:33-36` |
| createdAt/updatedAt | | | | | |

`__toString()` = name.

#### ScheduledActivity (`scheduled_activities`) — `src/Entity/ScheduledActivity.php`

| Champ | Colonne | Null | Défaut | Contraintes / notes | Preuve |
|---|---|---|---|---|---|
| state | `state` varchar(255), enum `ScheduleActivityState` | non | `created` | `NotBlank` | `ScheduledActivity.php:22-24` |
| activity | `activity_id` FK → activities (cascade persist) | non | | `NotBlank` | `:26-29` |
| timeSlot | `time_slot_id` FK → time_slot | non | | `NotBlank` | `:31-34` |
| submittedBy | `submitted_by` FK → user | **oui** | | null lorsque créée depuis le back-office | `:36-38` |
| createdAt/updatedAt | | | | | |
| selectedActivity, newActivity, email | non persistés | | | Aides du formulaire public : `Type(Activity)` ; `email` : `Email(strict)` + `NotBlank` dans le groupe `submit_activity` ; callback `hasFormActivity` dans le groupe `submit_activity` (BR-034) | `:40-51,64-70` |

Contrainte de classe : `NoOverlappingSchedules` (BR-009).
Dérivé : `__toString()` = `"<activity> (⏲ start ➡ end)"` (`:59-62`), `canBeRegisteredTo()` (BR-019),
`accept()`/`reject()`/`canChangeState()` (BR-010), `getEvent()` = timeSlot.event, `getStartsAt()/getEndsAt()`
= ceux du créneau, `getStateColor()`, `stateCssClass()` (BR-015).

#### Attendee (`attendee`) — `src/Entity/Attendee.php`

| Champ | Colonne | Null | Défaut | Contraintes | Preuve |
|---|---|---|---|---|---|
| name | varchar(255) | non | `''` | `NotBlank` (message par défaut) | `Attendee.php:15-17` |
| numberOfAttendees | int | non | 1 | `NotNull`, `Type(int)` ; le setter convertit null/0 en 0 | `:19-22,57-60` |
| scheduledActivity | FK → scheduled_activities | non | | | `:24-26` |
| registeredBy | `registered_by_id` FK → user (cascade persist) | non | | `setRegisteredBy` remplit aussi `name` (username) et `email` si le nom est vide (BR-032) | `:28-30,77-84` |
| email | non persisté | | | `Email(strict)`, `NotBlank` | `:32-35` |

Pas d'horodatages. Pas de génération d'identifiant dans un constructeur propre (pas de `__construct`) : **le constructeur du trait `Id` est utilisé
directement** (`Attendee.php:13`), ce qui convient.

#### Enum `ScheduleActivityState` — `src/Enum/ScheduleActivityState.php`

| Valeur | Couleur (`getColor`) | Classe CSS (`getCssClass`) | Clé de libellé `scheduled_activity.state.<value>` EN / FR | Clé courte (majuscules) EN / FR |
|---|---|---|---|---|
| `created` | `#343a40` | `secondary` | "Freshly created, not yet submitted for review" / "Fraîchement créé, pas encore soumis à validation" | `CREATED` Created / Créée |
| `pending_review` | `#ffc107` | `warning text-white` | "Pending review" / "En attente de validation" | `PENDING_REVIEW` |
| `rejected` | `#dc3545` | `danger` | "Rejected" / "Rejetée" | `REJECTED` |
| `accepted` | `#198754` | `success` | "Accepted and scheduled" / "Accepté et programmé" | `ACCEPTED` |

Preuve : `src/Enum/ScheduleActivityState.php:7-35`, `translations/messages.*.yaml`.

#### Autres tables

`messenger_messages` (file d'attente asynchrone des e-mails, infrastructure historique uniquement — à ne pas porter). Tables de jointure `activity_user`,
`event_user`, `venue_user` (clé primaire composée, FK ON DELETE CASCADE). Toutes les autres FK n'ont pas d'action ON DELETE
(supprimer un parent ayant des enfants échoue avec une erreur de base de données, OQ-016).

### 1.4 Diagramme entité-association

```mermaid
erDiagram
    USER ||--o{ RESET_PASSWORD_REQUEST : "requests"
    USER }o--o{ VENUE : "creators (venue_user)"
    USER }o--o{ EVENT : "creators (event_user)"
    USER }o--o{ ACTIVITY : "creators (activity_user)"
    VENUE ||--o{ FLOOR : has
    FLOOR ||--o{ ROOM : has
    ROOM ||--o{ BOOTH : has
    VENUE ||--o{ EVENT : hosts
    EVENT ||--o{ TIME_SLOT : has
    BOOTH ||--o{ TIME_SLOT : "located at"
    TIME_SLOT ||--o{ SCHEDULED_ACTIVITY : "proposals"
    ACTIVITY ||--o{ SCHEDULED_ACTIVITY : "scheduled as"
    USER |o--o{ SCHEDULED_ACTIVITY : "submitted_by (nullable)"
    SCHEDULED_ACTIVITY ||--o{ ATTENDEE : registrations
    USER ||--o{ ATTENDEE : "registered_by"
```

---

## 2. Rôles et permissions

### 2.1 Acteurs

| Acteur | Définition | Cibles |
|---|---|---|
| Anonyme | Non connecté. | web (en tauri/demo, il n'y a jamais d'utilisateur anonyme) |
| Visiteur / créateur (« user ») | Connecté, rôles = `[ROLE_USER]`. Peut accéder au back-office mais ne voit/crée que ce qui lui appartient (voir 2.2–2.6). Utilisateurs de fixtures `ash`, `visitor`. | web |
| Admin | `ROLE_ADMIN` (hiérarchie `ROLE_ADMIN: ROLE_USER`, `config/packages/security.yaml:44-45`). Voit et gère tout. Utilisateur de fixtures `admin`. | web ; **tauri/demo : l'administrateur local intégré, toujours connecté** |

Chaque voter calcule « est admin » comme `ROLE_ADMIN ∈ reachableRoles(token roles ∪ user roles)`
(p. ex. `src/Security/Voter/EventVoter.php:37-39`). Chaque voter renvoie **false pour un anonyme**
(`!$user instanceof User`).

### 2.2 Règle de propriété (« creators ») — BR-023

`user.isOwnerOf(x)` ⇔ `x.getCreators()` contient l'utilisateur (`src/Entity/User.php:67-70`), où :

| Entité | getCreators() | Preuve |
|---|---|---|
| Event | ses propres `creators` | `Field/Creators.php:24-27` |
| Venue | ses propres `creators` | idem |
| Activity | ses propres `creators` | idem |
| Floor | `venue.creators` | `Floor.php:79-82` |
| Room | `floor.venue.creators` | `Room.php:78-81` |
| Booth | `room.floor.venue.creators` | `Booth.php:65-68` |
| TimeSlot | `event.creators` | `TimeSlot.php:144-147` |
| ScheduledActivity | (pas de `getCreators`) le voter utilise `event.creators` | `ScheduledActivityVoter.php:51` |

### 2.3 Voters (conditions exactes)

| Voter | Attribut | Admin | Non-admin | Anonyme | Utilisation | Preuve |
|---|---|---|---|---|---|---|
| EventVoter | `CAN_DELETE_EVENT` | true | **false** | false | Action de suppression du CRUD Event | `src/Security/Voter/EventVoter.php:29-46`, `EventCrudController.php:39` |
| VenueVoter | `CAN_DELETE_VENUE` | true | **false** | false | Action de suppression des CRUD Venue, Floor, Room, Booth | `VenueVoter.php:34-61` ; `VenueCrudController.php:55`, `FloorCrudController.php:64`, `RoomCrudController.php:38`, `BoothCrudController.php:37` |
| VenueVoter | `CAN_VIEW_VENUES` | true | le sujet est Venue/Floor/Room/Booth et `isOwnerOf(subject)` | false | **jamais utilisé** | `VenueVoter.php:48-58` |
| ActivityVoter | `CAN_EDIT_ACTIVITY` | true | sujet Activity et propriétaire | false | **jamais utilisé** | `ActivityVoter.php:31-48` |
| ActivityVoter | `CAN_DELETE_ACTIVITY` | true | false | false | **jamais utilisé** (OQ-008) | idem |
| TimeSlotVoter | `CAN_CREATE_TIME_SLOTS_FOR_EVENT` | true | sujet TimeSlot et propriétaire | false | `allowSelection` du calendrier, mais appelé avec le sujet `{event: event}` (un tableau) → **toujours false pour les non-admins** | `TimeSlotVoter.php:31-48`, `templates/admin/calendar/calendar_event.html.twig:54` (OQ-006) |
| TimeSlotVoter | `CAN_DELETE_TIMESLOT` | true | false | false | **jamais utilisé** | idem |
| ScheduledActivityVoter | `CAN_VALIDATE_SCHEDULE` | true (même si l'état ne peut pas changer) | sujet ScheduledActivity, `canChangeState()` et propriétaire de `subject.event` | false | Uniquement l'indicateur `can_be_validated` du calendrier (**non** appliqué sur les endpoints accept/reject, OQ-001) | `ScheduledActivityVoter.php:34-55`, `CalendarController.php:85-92` |
| ScheduledActivityVoter | `CAN_DELETE_SCHEDULED_ACTIVITY` | true | false | false | jamais utilisé (la suppression est de toute façon désactivée) | idem |

### 2.4 UserChecker — `src/Security/UserChecker.php:16-25`

Après une vérification de mot de passe réussie, si l'e-mail de l'utilisateur n'est pas confirmé, l'authentification échoue avec
la clé de message `authentication.error.user_email_not_confirmed` (domaine `security`) : EN "Your e-mail address is
not validated", FR "Votre adresse e-mail n'a pas été validée. ". Pré-authentification : rien.

### 2.5 Contrôle d'accès par URL (web)

- `^/(en|fr)/admin` exige `ROLE_USER` (`config/packages/security.yaml:40-41`). Les utilisateurs anonymes sont
  redirigés vers la page de connexion (AUTH-001).
- **Non couverts** (aucune authentification requise dans l'application historique !) : `POST /admin/scheduled-activity/accept/{id}`,
  `POST /admin/scheduled-activity/reject/{id}`, `POST /admin/timeslot/create-from-calendar` — leurs chemins
  n'ont pas de préfixe de locale (`ScheduledActivityCrudController.php:46,79`, `TimeSlotCrudController.php:37`). Voir
  OQ-001.
- CRUD Users : `setEntityPermission('ROLE_ADMIN')` (`UsersCrudController.php:49`) et éléments de menu
  `setPermission('ROLE_ADMIN')` (`DashboardController.php:70-71`).

### 2.6 Matrice des permissions (comportement historique tel qu'implémenté)

Légende : ✔ autorisé ; ✘ interdit/masqué ; « own » = limité aux entités dont l'utilisateur est propriétaire (2.2) dans le **listing
de l'index** ; « any* » = action accessible sur n'importe quelle entité par URL directe, car les actions edit/detail/delete d'EasyAdmin ne
réappliquent pas la restriction de l'index et aucun voter ne les protège (OQ-002).

| Entité / fonctionnalité | Action | Admin | Visiteur-créateur | Anonyme | Preuve |
|---|---|---|---|---|---|
| Event | liste | toutes | own (`event.creators`) | ✘ | `EventCrudController.php:44-59` |
| Event | création | ✔ | ✔ (ajouté automatiquement comme créateur) | ✘ | `:64-73` |
| Event | détail / édition | ✔ | any* | ✘ | |
| Event | suppression | ✔ | ✘ | ✘ | `:39` |
| Venue | liste | toutes | own (`venue.creators`) | ✘ | `VenueCrudController.php:88-108` |
| Venue | création | ✔ | ✔ mais **pas** ajouté comme créateur (OQ-003) | ✘ | pas de surcharge de `persistEntity` |
| Venue | détail / édition / copie | ✔ | any* | ✘ | `:67-86` |
| Venue | suppression | ✔ | ✘ | ✘ | `:55` |
| Floor | liste | toutes | own (`venue.creators`) | ✘ | `FloorCrudController.php:69-93` |
| Floor | création / édition / détail | ✔ | ✔ / any* (liste de choix des lieux non restreinte, OQ-004) | ✘ | |
| Floor | suppression | ✔ | ✘ | ✘ | `:64` |
| Room | liste | toutes | own (`floor.venue.creators`) | ✘ | `RoomCrudController.php:43-59` |
| Room | création / édition / détail | ✔ | ✔ / any* | ✘ | |
| Room | suppression | ✔ | ✘ | ✘ | `:38` |
| Booth | liste | toutes | own (`room.floor.venue.creators`) | ✘ | `BoothCrudController.php:42-59` |
| Booth | création / édition / détail | ✔ | ✔ / any* | ✘ | |
| Booth | suppression | ✔ | ✘ | ✘ | `:37` |
| Activity | liste | toutes | own (`activity.creators`) | ✘ | `ActivityCrudController.php:30-45` |
| Activity | création | ✔ | ✔ (ajouté automatiquement comme créateur) | ✘ | `:50-59` |
| Activity | édition / détail | ✔ | any* | ✘ | |
| Activity | suppression | ✔ | ✔ (aucune permission définie, OQ-008) | ✘ | trait `GenericCrudMethods.php:29-36` |
| TimeSlot | liste | toutes | **toutes** (aucune restriction, OQ-005) | ✘ | `TimeSlotCrudController.php` (pas de surcharge) |
| TimeSlot | création / édition / détail / suppression | ✔ | ✔ sur tous | ✘ | |
| TimeSlot | création depuis le calendrier | ✔ | UI : ✘ (sélection désactivée, OQ-006) ; endpoint : ✔ | endpoint ✔ (OQ-001) | |
| ScheduledActivity | liste | toutes | uniquement `submittedBy = me` | ✘ | `ScheduledActivityCrudController.php:151-164` |
| ScheduledActivity | création | ✔ | ✔ (toute activité / tout créneau dans les listes de choix) | ✘ | |
| ScheduledActivity | édition / suppression | ✘ (désactivé) | ✘ | ✘ | `:144-149` |
| ScheduledActivity | accepter / refuser (boutons affichés dans le calendrier) | ✔ si l'état peut changer | propriétaire de l'événement et état modifiable | ✘ | `CalendarController.php:83-93` |
| ScheduledActivity | accepter / refuser (endpoint) | ✔ | ✔ sur toutes | ✔ (OQ-001) | |
| Calendrier | sélecteur d'événement | événements à venir (tous) | événements à venir dont il est propriétaire | ✘ | `CalendarController.php:27-36` |
| Calendrier | afficher un événement | n'importe quel événement | uniquement ses événements, sinon flash d'avertissement "Event not found." + redirection | ✘ | `:38-54` |
| Attendee (back-office) | liste/création/édition/détail/suppression | ✔ | ✔ sur tous (absent du menu, OQ-009) | ✘ | `AttendeeCrudController.php` |
| User | liste / création / édition / détail | ✔ | ✘ | ✘ | `UsersCrudController.php:46-61` |
| User | suppression | ✘ (désactivé) | ✘ | ✘ | `:58` |
| Pages publiques | consultation | ✔ | ✔ | ✔ | section 4.1 |
| Proposition publique d'activité / inscription de participant | | ✔ | ✔ | ✔ (par e-mail) | PUB-006, PUB-007 |

Les listes de choix des formulaires du back-office (`AssociationField` creators, venue, floor, room, booth, event, activity,
timeSlot) ne sont **pas** filtrées par propriété pour les non-admins (OQ-004). La liste de choix `creators` liste tous
les utilisateurs de la plateforme (énumération des utilisateurs, OQ-004).

### 2.7 Applicabilité du modèle de permissions selon la cible

- `web` : la matrice complète ci-dessus, appliquée **côté serveur** dans chaque commande (contrat d'architecture). La
  réécriture doit au minimum reproduire les restrictions de l'index et les permissions de suppression ; la manière de corriger
  les trous « any* » relève d'OQ-002.
- `tauri` / `demo` : l'utilisateur du contexte est l'administrateur local intégré → chaque vérification se comporte comme
  « Admin ». Les colonnes creators sont toujours stockées (les fixtures les renseignent) mais n'ont aucun effet visible.

---

## 3. Règles métier

Chaque règle : identifiant, énoncé, preuve dans l'application historique, cibles.

| Id | Règle | Preuve | Cibles |
|---|---|---|---|
| BR-001 | Les identifiants sont des chaînes UUID opaques (36 caractères) générées par l'application à la création. | `src/Entity/Field/Id.php:11-18` | all |
| BR-002 | Les noms (Event, Venue, Floor, Room, Booth, Activity) sont obligatoires : `null` est converti en `''` puis rejeté avec "Please enter a name" (FR "Veuillez entrer un nom"). Le nom d'un Attendee est obligatoire avec le message NotBlank par défaut. | `Activity.php:24`, `Event.php:29`, `Floor.php:18`, `Room.php:18`, `Venue.php:25`, `Field/Name.php:12`, `Attendee.php:16`, `translations/validators.*.yaml` | all |
| BR-003 | La description est facultative, stockée comme `''` lorsqu'elle est vide. | `Field/Description.php:10-21` | all |
| BR-004 | `created_at`/`updated_at` sont définis à la création ; `updated_at` est rafraîchi à chaque mise à jour (entités listées en 1.2). | `Field/Timestampable.php:11-22` | all |
| BR-005 | Le slug de l'Event est dérivé du nom (slug Gedmo : ASCII en minuscules, tirets, unique avec suffixe numérique) et n'est pas modifiable ; il est utilisé dans les URL publiques. Il est régénéré quand le nom change (`updatable` de Gedmo, conservé par D-5). | `Event.php:32-34` | all |
| BR-006 | Pour Event et TimeSlot, `startsAt < endsAt` (validé des deux côtés : "This value should be less than {{ compared_value }}." sur startsAt et "...greater than..." sur endsAt). | `Field/StartEndDates.php:11-19` | all |
| BR-007 | Un TimeSlot doit être entièrement inclus dans son événement : `event.startsAt ≤ startsAt ≤ event.endsAt`, et de même pour `endsAt`. Message : "Time slot start and end date must be included in start and end date from the associated Event." / FR "Les dates de début et de fin du créneau horaire doivent être incluses dans les dates de l'événement." (violation sur la propriété `eventDateValid`). | `TimeSlot.php:68-76`, `translations/validators.*.yaml` | all |
| BR-008 | Un TimeSlot ne doit pas chevaucher un autre TimeSlot **du même événement** (`other.startsAt < end AND other.endsAt > start AND other.id ≠ id`). **Le stand ne fait pas partie de la vérification**, bien que le message dise « même moment et même endroit » (OQ-012). Message sur `startsAt` : "This time slot overlaps with another at the same time and place." / FR "Ce créneau horaire fait double emploi avec un autre créneau au même moment et au même endroit." ; une violation au message vide est ajoutée sur `endsAt`. S'applique uniquement à la validation de formulaire (CRUD du back-office) ; **pas** à la création depuis le calendrier (BR-046) ni aux fixtures. | `src/Validator/NoOverlappingTimeSlot*.php`, `TimeSlotRepository.php:20-38` | all |
| BR-009 | Une ScheduledActivity est invalide si **une autre** activité programmée du même créneau est dans l'état `accepted`. Message sur `activity` : "This schedule overlaps with another activity at the same time and place." / FR "Ce programme se chevauche avec une autre activity au même moment et au même endroit." ; violation vide sur `timeSlot`. S'applique à la proposition publique et à la création dans le back-office. | `src/Validator/NoOverlappingSchedules*.php`, `ScheduledActivityRepository.php:23-37` | all |
| BR-010 | Machine à états de ScheduledActivity. État initial `created`. `accept()` → `accepted` et `reject()` → `rejected` **uniquement** depuis `created` ou `pending_review` (`canChangeState()`) ; sinon, aucun effet, silencieusement. `accepted` et `rejected` sont des états finaux. | `ScheduledActivity.php:24,77-93,120-124` | all |
| BR-011 | Lorsqu'un auteur de proposition est défini sur une activité programmée à l'état `created` et que l'e-mail de cet utilisateur est confirmé, l'état devient `pending_review`. | `ScheduledActivity.php:177-185` | all (l'admin local est « confirmé ») |
| BR-012 | Lorsqu'un utilisateur confirme son e-mail, toutes ses activités programmées à l'état `created` passent à `pending_review`. | `src/Mailer/RegistrationEmailVerifier.php:59-85` | web |
| BR-013 | Accepter une activité programmée S : charger toutes les activités programmées du créneau de S dont **l'activité diffère** de celle de S (`findAtSameTimeSlot`). Si l'une d'elles est `accepted` → flash `error` "Cannot accept schedule: it conflicts with another schedule at the same time and booth." et rien ne change. Sinon, chacune d'elles est `reject()`ée (sans effet pour les états finaux) et S est `accept()`ée (sans effet si S est dans un état final, OQ-014), puis enregistrées ; redirection vers le calendrier de l'événement. | `ScheduledActivityCrudController.php:46-77`, `ScheduledActivityRepository.php:39-51` | all |
| BR-014 | Refuser une activité programmée : si elle est `accepted` → flash `error` "Cannot reject schedule: it was already accepted earlier." et rien ne change ; sinon `reject()` et enregistrement ; redirection vers le calendrier de l'événement. | `ScheduledActivityCrudController.php:79-103` | all |
| BR-015 | Couleurs / classes CSS des états selon la table de l'enum (1.3). Le calendrier utilise la couleur ; les filtres utilisent la classe CSS (`badge text-bg-<class>`). | `ScheduleActivityState.php:12-35` | all |
| BR-016 | Règle de propriété (2.2). | `User.php:67-70` | web (local : toujours admin) |
| BR-017 | Un créneau est **fermé à la programmation** s'il n'est pas `open` ou s'il a déjà une activité programmée acceptée. Les créneaux fermés refusent les propositions publiques. | `TimeSlot.php:119-126` | all |
| BR-018 | Un créneau est **affiché publiquement** pour un jour donné s'il commence ce jour-là (`Y-m-d` de startsAt) et (s'il a une activité acceptée, ou (s'il est `open` et que l'événement autorise l'inscription d'activités)). | `TimeSlot.php:93-96,114-117` | all |
| BR-019 | Une activité programmée **accepte des inscriptions** (participants) si et seulement si elle est `accepted`, que son événement a `allowAttendeeRegistration` et que son stand a `allowAttendeeRegistration`. | `ScheduledActivity.php:72-75` | all |
| BR-020 | Jours de l'événement : première entrée = date de début ; puis pour `i = 1..N` où `N = floor((endsAt - startsAt) / 24h)` (PHP `DateInterval::days`), `startsAt + i days`. Les clés sont au format `Y-m-d`. Conséquence : un événement de 20:00 le jour J à 08:00 le jour J+1 ne liste que le jour J (OQ-015). | `Event.php:92-104` | all |
| BR-021 | Regroupement de la vue publique pour un jour : créneaux affichés ce jour-là (BR-018) triés par `startsAt` (tri stable sur l'ordre de la base `booth.name, room.name, floor.name ASC`) ; étages = étages distincts de ces créneaux dans cet ordre ; salles d'un étage = salles distinctes des créneaux de l'étage dans cet ordre ; créneaux d'une salle = créneaux de cette salle. | `Event.php:106-142,306-313`, `EventRepository.php:62-89` | all |
| BR-022 | « Événements à venir » = `startsAt ≥ yesterday 00:00` (heure du serveur). Filtre facultatif : l'utilisateur fait partie des créateurs. Aucune clause de tri (ordre de la base). **`published` est ignoré** (OQ-010). | `EventRepository.php:20-35` | all |
| BR-023 | Voir 2.2 (propagation de la propriété). | | web |
| BR-024 | Un non-admin qui crée un Event ou une Activity dans le back-office est automatiquement ajouté à ses créateurs (pas les admins). Le texte d'aide affirme « vous serez toujours inclus dans cette liste, même si vous vous en retirez », mais ce n'est vrai qu'à la création (OQ-007). | `EventCrudController.php:64-73`, `ActivityCrudController.php:50-59`, clés `admin.field.creators.help` | web |
| BR-025 | Chaque utilisateur a `ROLE_USER` ; `ROLE_ADMIN` inclut `ROLE_USER`. Le seul rôle supplémentaire attribuable est `ROLE_ADMIN` ; les rôles peuvent être ajoutés mais jamais retirés depuis l'UI. Libellés des rôles : `ROLE_ADMIN` → "Admin"/"Administrateur", `ROLE_USER` → "User"/"Utilisateur". | `User.php:100-121`, `security.yaml:44-45`, `src/Form/Type/RoleType.php:13-21`, `UsersCrudController.php:66-73` | web |
| BR-026 | Le nom d'utilisateur est unique ("There is already an account with this username") ; l'e-mail n'est unique qu'au niveau de la base (doublon → erreur serveur, OQ-021). | `User.php:15-17` | web |
| BR-027 | Les nouveaux utilisateurs ont par défaut le fuseau horaire `Europe/Paris` et la locale `fr` ; l'inscription autonome définit la locale = locale de la requête courante ; les utilisateurs créés automatiquement par les formulaires publics ne reçoivent la locale de la requête que via le flux de proposition d'activité (OQ-020). | `User.php:46-50`, `RegistrationController.php:46`, `SubmitActivityToSlotController.php:74` | web |
| BR-028 | L'identifiant de connexion est le nom d'utilisateur **ou** l'e-mail (première correspondance). Identifiant inconnu → `UserNotFoundException('Username or password invalid.')` (affiché sous la forme du message générique "Invalid credentials."). | `src/Repository/UserRepository.php:49-64` | web |
| BR-029 | Un utilisateur dont l'e-mail n'est pas confirmé ne peut pas se connecter (2.4). | `UserChecker.php:22-24` | web |
| BR-030 | Les formulaires publics créent automatiquement le compte d'un e-mail inconnu : nom d'utilisateur = e-mail sans la partie `@domain` (regex `~@.*$~`), mot de passe = 96 caractères hexadécimaux aléatoires (chaîne aléatoire non hachée stockée comme « hash », OQ-019), e-mail, e-mail non confirmé ; aucun e-mail n'est envoyé. Si un compte avec cet e-mail existe, l'action lui est rattachée **sans authentification** (OQ-018). Les collisions de noms d'utilisateur ne sont pas gérées (OQ-019). | `ActivityAttendeeRegisterController.php:74-86`, `SubmitActivityToSlotController.php:65-84` | web |
| BR-031 | Une inscription par (utilisateur, activité programmée) : un utilisateur connecté déjà inscrit est redirigé avec un flash `danger` `event.error.already_registered_to_activity` ; une soumission anonyme dont l'e-mail appartient à un utilisateur déjà inscrit reçoit une erreur de formulaire avec la même clé. EN "You have already registered for this activity!" / FR "Vous avez déjà fait votre inscription pour cette activité !". | `ActivityAttendeeRegisterController.php:48-60`, `RegisterAsActivityAttendeeType.php:50-65` | all |
| BR-032 | Valeurs par défaut d'un Attendee : lorsque l'utilisateur qui s'inscrit est connu avant l'affichage du formulaire, `name` vaut par défaut le nom d'utilisateur (et le champ e-mail l'e-mail de l'utilisateur). `numberOfAttendees` vaut 1 par défaut. | `Attendee.php:19-22,77-84` | all |
| BR-033 | Une proposition par (auteur, activité, créneau) : si l'utilisateur (connecté ou identifié par son e-mail) a déjà proposé la même activité sur le même créneau → erreur de formulaire `event.error.already_submitted_activity` EN "You have already submitted this activity for this time slot." / FR "Vous avez déjà proposé cette activité à ce créneau." (quel que soit l'état). | `SubmitActivityToSlotType.php:71-92`, `ScheduledActivityRepository.php:53-67` | all |
| BR-034 | Une proposition publique nécessite soit une activité existante sélectionnée, soit une nouvelle activité ; si les deux sont fournies, **la nouvelle activité l'emporte**. Aucune des deux → violation avec le message brut `scheduled_activity` (non traduit, OQ-024). | `ScheduledActivity.php:64-70`, `SubmitActivityToSlotType.php:75-81` | all |
| BR-035 | Une nouvelle activité créée via une proposition publique a l'auteur de la proposition comme créateur. | `SubmitActivityToSlotController.php:77-80` | all |
| BR-036 | La liste de choix « Mes activités » d'une proposition publique = activités dont les créateurs contiennent l'utilisateur connecté ; elle n'est affichée qu'aux utilisateurs connectés et seulement si elle n'est pas vide. | `SubmitActivityToSlotType.php:38-53`, `templates/event/submit_activity_to_slot.html.twig:59-90` | all |
| BR-037 | Le matériel est une liste ordonnée de (nom : texte libre, quantité : nombre ≥ 0 via le `min=0` HTML) stockée sous forme d'objet JSON `{name: quantity}` ; les noms en double fusionnent (le dernier l'emporte). Libellés `equipment.name` (Equipment/Matériel), `equipment.quantity` (Quantity/Quantité). Aide du formulaire Activity : `activity.form.equipment.help`. | `src/Admin/Field/EquipmentField.php:16-37`, `AssociativeArrayType.php:14-36` | all |
| BR-038 | Copie d'un lieu : clonage profond avec de **nouveaux identifiants** du lieu, de tous ses étages, salles et stands (champs de stand copiés : nom, nombre maximum de participants, matériel, allowAttendeeRegistration) ; créateurs copiés ; `createdAt`/`updatedAt` copiés (puis Gedmo met à jour `updatedAt`) ; champs de plan copiés ; nom suffixé par `venue.copy.suffix` (EN " - Copy", FR " - Copie"). Les événements et créneaux ne sont pas copiés. | `Venue.php:46-59`, `Floor.php:42-51`, `Room.php:42-51`, `Booth.php:45-52`, `VenueCrudController.php:67-86` | all |
| BR-039 | L'édition imbriquée (lieu → étages → salles → stands) définit le parent de chaque enfant imbriqué à la soumission (`refreshNestedRelations`). Les nouveaux enfants sont persistés en cascade. Retirer un enfant d'une collection imbriquée ne le supprime **pas** (pas d'orphanRemoval, OQ-016). | `GenericCrudMethods.php:68-97`, `Venue.php:61-67`, `Floor.php:53-59`, `Room.php:53-58`, `Activity.php:90-95` | all |
| BR-040 | Image du plan du lieu : JPEG, PNG ou GIF, ≤ 5 Mo (message "Please upload a valid image (JPEG, PNG, GIF, SVG)." — le SVG est en réalité refusé). À l'enregistrement, la largeur, la hauteur et le type MIME sont lus depuis l'image et stockés ; un échec de lecture provoque une erreur serveur. | `src/Admin/Field/MapImageField.php:17-37`, `src/EventListener/MapImagePersistListener.php:26-54` | all |
| BR-041 | Règles de mot de passe. Inscription : obligatoire ("registration.password.error.blank"), 6 à 4096 caractères ("registration.password.error.min_chars"). Réinitialisation : obligatoire ("Please enter a password"), 12 à 4096 caractères ("Your password should be at least {{ limit }} characters"), `PasswordStrength` de Symfony (minimum par défaut : medium), `NotCompromisedPassword` (HaveIBeenPwned), répété ("The password fields must match."). Création par un admin : aucune règle. | `RegistrationFormType.php:26-43`, `ChangePasswordFormType.php:20-50` | web |
| BR-042 | Jetons de réinitialisation de mot de passe : durée de vie 3600 s, une demande par utilisateur toutes les 3600 s (valeurs par défaut du bundle ; les demandes supplémentaires affichent silencieusement la même page de confirmation), usage unique, stockés hachés avec un sélecteur ; les réponses ne révèlent jamais si l'e-mail existe. Liens signés de vérification d'e-mail : durée de vie 3600 s (valeur par défaut du bundle). | `config/packages/reset_password.yaml`, `vendor/symfonycasts/reset-password-bundle/.../Configuration.php:32-38`, `ResetPasswordController.php:117-150` | web |
| BR-043 | Création d'utilisateur par un admin : si aucun mot de passe n'est saisi, un mot de passe aléatoire est généré et un jeton de confirmation stocké ; l'e-mail est immédiatement marqué comme confirmé ; les rôles sélectionnés sont ajoutés ; puis un e-mail de réinitialisation du mot de passe est envoyé (toujours, même quand un mot de passe a été saisi, OQ-022). | `UsersCrudController.php:78-100` | web |
| BR-044 | Filtre d'état du calendrier : paramètre de requête `filter_state` (tableau `filter_state[]=` ou chaîne séparée par des virgules) ; valeurs nettoyées des espaces et analysées comme valeurs de l'enum (valeur inconnue → erreur serveur) ; par défaut = les 4 états. | `CalendarController.php:56-69` | all |
| BR-045 | Données du calendrier : uniquement les activités programmées dont l'état figure dans le filtre ; un créneau **sans aucune** activité programmée est affiché comme « créneau vide » (noir) ; un créneau dont toutes les activités sont filtrées n'est pas affiché. | `Event.php:177-214` | all |
| BR-046 | Création de créneau depuis le calendrier : exige `start`, `end`, `booth_id`, `event_id` (sinon 400 "Missing required parameters."), dates analysées et converties en **UTC** avant stockage, le stand et l'événement doivent exister (sinon 400). **Aucune validation** (ni BR-006/007/008, ni vérification que le stand appartient au lieu de l'événement). Flash `success` "Successfully created new time slot!" ; redirection vers le Referer ou le calendrier de l'événement. | `TimeSlotCrudController.php:37-78` | all |
| BR-047 | Fuseaux horaires (historique) : les dates des TimeSlot du back-office sont saisies/affichées en **UTC** ; le calendrier convertit les dates des créneaux dans le **fuseau de l'utilisateur** (par défaut Europe/Paris), modifiable pour l'affichage par `?tz=` ; les dates des Event et les pages publiques utilisent le fuseau par défaut du serveur. La réécriture stocke des heures locales « murales » (contrat d'architecture) — voir OQ-011. | `TimeSlotCrudController.php:89-90`, `CalendarController.php:79-82`, `calendar_event.html.twig:53` | all |
| BR-048 | Ordre de résolution de la locale : attribut de route `_locale` (routes localisées et `/{_locale}/...`) > paramètre de requête `?lang=xx` > `locale` de l'utilisateur connecté > `Accept-Language` (limité à en/fr) > `fr` par défaut. Regex de locale `^(?:en\|fr)(?:[_-][a-z]{2})?$`. | `src/EventListener/LocaleListener.php:20-62`, `config/packages/translation.yaml:2-6`, `config/services.yaml:7-9`, `src/Locales.php:7-12` | all (cibles locales : pas de locale utilisateur issue de la connexion, utiliser le réglage stocké) |
| BR-049 | Retour après enregistrement dans le back-office : après création → flash `success` `Successfully created "<entity toString>"!` ; après édition → `Successfully updated "<toString>"!` (en anglais, non traduit). Un flash de suppression est codé mais jamais déclenché. | `GenericCrudMethods.php:38-66` | all |
| BR-050 | Les libellés d'entités dans les listes/choix utilisent `__toString` (1.3) : Booth "Venue - Floor - Room - Booth", TimeSlot "<booth> (⏲ start ➡ end)", ScheduledActivity "<activity> (⏲ start ➡ end)", User "username (email)". | entités | all |
| BR-051 | Valeurs par défaut à la création : Event `allowActivityRegistration=true`, `allowAttendeeRegistration=true`, `isOnlineEvent=false`, `published=false` ; Booth `allowAttendeeRegistration=true` ; TimeSlot `open=true` ; ScheduledActivity `state=created` ; Attendee `numberOfAttendees=1`. | entités | all |
| BR-052 | Indicateur `canBeValidated` pour le calendrier : uniquement pour les activités dont l'état peut changer et pour lesquelles `CAN_VALIDATE_SCHEDULE` est accordé (admin, ou propriétaire de l'événement). | `CalendarController.php:83-93` | all |
| BR-053 | « Se souvenir de moi » est toujours actif (7 jours, chemin `/`). | `security.yaml:26-30` | web |
| BR-054 | La suppression d'un parent qui a encore des enfants (lieu avec des étages/événements, stand avec des créneaux, créneau avec des activités programmées, activité programmée avec des participants, utilisateur référencé quelque part...) échoue au niveau de la base (pas de cascade). Les lignes de jointure des créateurs sont supprimées en cascade. | migration `:235-252` | all (OQ-016) |
| BR-055 | Les champs e-mail publics utilisent une validation stricte (`Email(mode: strict)`) ; l'e-mail utilisateur utilise le mode par défaut. | `Attendee.php:33-35`, `ScheduledActivity.php:49-51`, `User.php:30` | all |

---

## 4. Pages et parcours

Notation des URL : `fr | en`. Les routes localisées n'ont **pas de préfixe de locale** dans leur chemin (les routes
localisées de Symfony définissent `_locale` d'après la variante trouvée), sauf la page d'accueil et le back-office qui utilisent
`/{_locale}/...`. Les messages flash sont rendus avec le template de flash d'EasyAdmin (`alert alert-<type>`).

### 4.1 Site public (`PUB`)

Gabarit commun (`templates/base.html.twig`) : barre de navigation avec la marque "Conventionist" → accueil ; "Events"
(`Events`) → accueil ; à droite : anonyme → "Create an account" (`register`) et "Log in" (`login`) ;
connecté → "Administration" (`nav.link.admin`, **uniquement pour ROLE_ADMIN**, OQ-025) et "Sign out"
(`user.sign_out` d'EasyAdmin) ; menu déroulant de locale (`settings.locale`) listant `locale.en` "English",
`locale.fr` "Français", la locale courante affichée comme active, les autres pointant vers la même route avec `_locale`
remplacé. `<html lang>` = locale de l'utilisateur ou locale de la requête. Messages flash au-dessus du corps. Bootstrap 5 +
Font Awesome 6.

| Id | Page / parcours | URL | Comportement | Cibles |
|---|---|---|---|---|
| PUB-001 | Redirection racine | `GET /` | Redirige (302) vers `/{locale}` où locale = locale de l'utilisateur connecté en l'absence de `_locale`, sinon la meilleure `Accept-Language` parmi en/fr (la première = `en` s'il n'y en a aucune). Tests : sans en-tête → `/en` ; `Accept-Language: fr` → `/fr`. `IndexController.php:19-31` | all (local : page de démarrage de l'application) |
| PUB-002 | Accueil | `GET /fr`, `GET /en` | H1 "Conventionist", accroche `index.jumbotron.message` (EN "The perfect organiser of conventions and events", FR "L'organisateur de conventions et d'évènements aux petits oignons 🧅"). Connecté : bouton `index.jumbotron.links.authenticated_cta` → back-office ; anonyme : boutons d'inscription + de connexion. S'il existe des événements à venir (BR-022) : titre `index.events.upcoming`, liste de liens vers PUB-004, chacun avec le nom, la description débarrassée de ses balises et tronquée à 150 caractères + "(…)", les dates de début – fin (format de date medium, selon la locale), l'adresse du lieu (concaténation brute BR) si elle n'est pas vide. `IndexController.php:33-41`, `templates/index/index.html.twig` | all (local : pas de boutons d'inscription/connexion ; CTA vers le back-office) |
| PUB-003 | Changement de locale | menu déroulant (gabarit PUB) ou `?lang=fr|en` sur n'importe quelle URL | Voir BR-048. | all |
| PUB-004 | Page d'un événement | `GET /evenement/{slug} | /event/{slug}` | 404 s'il n'existe aucun événement avec ce slug (publié ou non, OQ-010). Affiche : H1 nom de l'événement ; description (retours à la ligne → `<br>`) ; plan du lieu s'il existe (PUB-005) ; titre `event.schedule` ("Schedule"/"Programme") ; une colonne par jour (BR-020) avec la date (medium) ; à l'intérieur, par étage (h4), par salle (h5), les créneaux (BR-021) : carte de **créneau accepté** (`section.activity.card.border-success`, titre `.activity-title` = "<activity name> HH:mm - HH:mm" (format d'heure court), description de l'activité ; lien "Register to this activity" (`event.activity.register_as_attendee`) → PUB-006 si `event.allowAttendeeRegistration` et (anonyme ou pas encore inscrit) ; "You are registered!" (`event.activity.you_are_registered`) si l'utilisateur connecté est inscrit (BR-031)) ; carte de **créneau ouvert** (titre vide, horaires, `event.activity.open_slot` "Open time slot", lien "Propose an animation" (`event.activity.register_as_animator`) → PUB-007 si `event.allowActivityRegistration`). À noter : le lien d'inscription des participants ignore `booth.allowAttendeeRegistration` (vérifié uniquement sur PUB-006). Test : la fixture `tdc-2025` affiche 8 cartes `.activity` ; la 4e = "Visitor activity 04:00 - 05:00", la 6e = "Concert 03:00 - 07:00". `EventController.php:22-33`, `templates/event/event.html.twig` | all |
| PUB-005 | Plan du lieu sur la page d'un événement | dans PUB-004 | Si `venue.mapImage` n'est pas vide : titre "Venue Map" (codé en dur en anglais, OQ-024) et une div de `mapWidth`×`mapHeight` px (max 100 % / 800px) avec l'image en arrière-plan. `templates/maps/map.html.twig` | all |
| PUB-006 | Inscription comme participant | `GET|POST /inscription/activite/{id} | /register/activity/{id}` ({id} = id de l'activité programmée) | 404 si l'id est inconnu. Si l'inscription est impossible (BR-019) : flash `danger` `event.error.cannot_register_to_activity` (**clé de traduction manquante**, OQ-024) + redirection vers PUB-004. Si connecté et déjà inscrit : flash `danger` `event.error.already_registered_to_activity` + redirection. Page : lien de retour `link.back_to_event` ; H1 `event.activity_registration` ("Register to activity") ; tableau récapitulatif (Event, Activity, Floor, Room, Booth, Starts At, Ends At (heures courtes)) ; formulaire `register_as_activity_attendee` (disposition horizontale) : `email` (libellé "Email" ; désactivé et prérempli si connecté ; anonyme : aide `event.activity.register_as_attendee.form.email.help` avec un lien vers la connexion `?target=<current path>`), `name` (`...form.name`, obligatoire, prérempli avec le nom d'utilisateur si connecté), `numberOfAttendees` (`...form.numberOfAttendees`, nombre, obligatoire, 1 par défaut) ; bouton de soumission `event.activity.register_as_attendee.submit`. Sur soumission valide : résolution de l'utilisateur (connecté, sinon par e-mail, sinon création automatique BR-030), enregistrement du participant, flash `success` `event.activity.register_as_attendee.success` ("Registration complete!"/"Inscription terminée !"), redirection vers PUB-004. Les erreurs réaffichent le formulaire (200) avec des alertes. Aucune vérification de capacité (OQ-017). `ActivityAttendeeRegisterController.php`, `RegisterAsActivityAttendeeType.php`, `templates/event/register_to_activity.html.twig` | all (local : l'admin local est l'utilisateur « connecté ») |
| PUB-007 | Proposer une activité sur un créneau | `GET|POST /inscription/creneau/{id} | /register/slot/{id}` ({id} = id du créneau) | 404 si inconnu. Si fermé à la programmation (BR-017) : flash `danger` `event.error.cannot_submit_activity_to_slot` ("This slot is not open for planning."/"Ce créneau n'est pas ouvert aux inscriptions.") + redirection vers PUB-004. **`event.allowActivityRegistration` n'est pas vérifié ici** (OQ-026). Page : lien de retour ; H1 `event.submit_activity` ("Submit activity"/"Proposer une activité") ; tableau récapitulatif (Event, Floor, Room, Booth, Starts At, Ends At) ; formulaire `submit_activity_to_slot` : erreurs globales ; `email` (désactivé + prérempli si connecté, sinon aide avec lien de connexion) ; si connecté et propriétaire d'activités : accordéon avec `event.activity.submit_activity.select_existing_activity` → `selectedActivity` (select "My activities", facultatif) et `event.activity.submit_activity.create_new_activity` → sous-formulaire de nouvelle activité ; sinon directement le sous-formulaire de nouvelle activité. Sous-formulaire de nouvelle activité (`ActivityType`, sans matériel) : `name` (obligatoire quand le sous-formulaire est utilisé), `maxNumberOfParticipants` (nombre), `description` (textarea). Bouton de soumission `event.activity.submit_activity.submit_button`. Validation : BR-009, BR-033, BR-034, BR-055. En cas de succès : résolution/création automatique de l'utilisateur (BR-030, avec la locale de la requête), la nouvelle activité reçoit son créateur (BR-035), activité programmée créée à l'état `created` puis BR-011 (utilisateur confirmé → `pending_review`), flash `success` `event.activity.submit_activity.success` ("Your activity was submitted to the team!"), redirection vers PUB-004. `SubmitActivityToSlotController.php`, `SubmitActivityToSlotType.php`, `templates/event/submit_activity_to_slot.html.twig` | all (local : en tant qu'admin local) |

### 4.2 Back-office (`ADM`)

URL de base `/{fr|en}/admin` (tableau de bord EasyAdmin 5, `DashboardController.php:13-20`), titre "Conventionist",
locales en/fr sélectionnables dans le menu utilisateur d'EasyAdmin. Les URL des CRUD utilisent les « pretty URLs » d'EasyAdmin :
`/{locale}/admin/<crud>` (index), `/<crud>/new`, `/<crud>/{entityId}`, `/<crud>/{entityId}/edit`, suppression via
POST ; `<crud>` ∈ `event`, `venue`, `floor`, `room`, `booth`, `activity`, `time-slot`, `scheduled-activity`,
`users`, `attendee` (des noms de route comme `admin_event_new`, `admin_venue_edit`, `admin_time_slot_index`,
`admin_scheduled_activity_new` sont utilisés dans le code). Le comportement CRUD commun (ADM-023) s'applique à chaque CRUD
sauf mention contraire.

| Id | Fonctionnalité | Détails | Cibles |
|---|---|---|---|
| ADM-001 | Coquille et menu du back-office | Connexion requise (web). Menu (`DashboardController.php:50-72`), libellés traduits : "Back to website" (→ accueil), "Dashboard" ; section "Convention organisation" : "Events" (fa-calendar-days), "Calendar" (fa-timeline) ; section "Venue configurations" : "Event Venues" (FR "Lieux d'accueil"), "Floors", "Rooms", "Booths" ; section "Activities" : "Activities", "Time Slots", "Scheduled Activities" (FR "Programmation") ; section "Administration" + "Users" (FR "Utilisateurs/utilisatrices") **réservée aux admins**. Le test `DashboardControllerTest` vérifie la liste FR exacte. Le menu utilisateur affiche "username (email)". | all (local : pas d'entrée Users, pas de déconnexion — OQ-027) |
| ADM-002 | Accueil du tableau de bord | Admin : H1 "Dashboard" et 3 cartes (`templates/admin/dashboard/admin_view.html.twig`) : "Events" + `dashboard.view.create_events.text` → bouton `dashboard.view.create_events` (→ nouvel événement) ; "Venues" + `dashboard.view.manage_venues.text` → `dashboard.view.manage_venues` (**pointe vers l'index des créneaux**, OQ-028) ; "Time Slots" + `dashboard.view.manage_time_slot.text` → `dashboard.view.manage_time_slot` (→ index des créneaux). Les textes contiennent des `<br>` (HTML brut). Non-admin : **page vide** (`user_view.html.twig` est vide, OQ-028). | all |
| ADM-003 | CRUD Event | Colonnes de l'index : name, venue, creators (liste, 5 au maximum puis `admin.field.association.too_many`), isOnlineEvent, startsAt, endsAt, allowActivityRegistration, allowAttendeeRegistration (booléens sous forme de badges statiques, pas de bascule en ligne). Formulaire (2 colonnes de 6) : fieldset `fieldset.general` (name, description (éditeur de texte riche, facultatif), venue (select obligatoire), creators (sélection multiple, aide `admin.field.creators.help`), isOnlineEvent (case à cocher)) ; fieldset `fieldset.dates` (startsAt, endsAt datetime) ; fieldset `fieldset.registration` (allowActivityRegistration avec l'aide `admin.field.allow_activity_registration.help`, allowAttendeeRegistration avec l'aide `admin.field.allow_attendee_registration.help`). Non modifiables : slug, published, locale, url, contacts (OQ-010). Actions : index + detail + new + edit ; suppression réservée aux admins. Restriction du listing et créateur automatique : 2.6, BR-024. Validation BR-002, BR-006. `EventCrudController.php` | all |
| ADM-004 | CRUD Venue avec étages/salles/stands imbriqués | Tri par défaut `createdAt DESC`. Colonnes de l'index : name, floors (liste de noms, chacun lié à la page d'édition du Floor), adresse (concaténée), createdAt, image du plan (miniature). Formulaire, colonne 1 "Basic information" : name, floors (collection imbriquée : chaque étage = nom ("Floor name") + collection de salles ; chaque salle = nom ("Room name") + collection de stands ; chaque stand = nom ("Booth name"), maxNumberOfParticipants (entier), availableEquipment (BR-037)) ; address1, address2, state, zipCode, city, country, latitude, longitude. Colonne 2 : image du plan (ADM-006). Détail : également mapWidth, mapHeight. Ajout/suppression imbriqués pris en charge par le widget de collection (BR-039). Pas de champ creators (OQ-003). Suppression réservée aux admins. `VenueCrudController.php:110-129`, `NestedControllers/*` | all |
| ADM-005 | Copie d'un lieu | Action "copy" sur la page de **détail** du lieu avec confirmation JS `venue.copy.confirm` ("Do you really want to copy this venue?"). Route `/{locale}/admin/venue/copy/{entityId}` (GET/POST). Crée le clone (BR-038) et redirige vers la page d'édition du nouveau lieu. 404 si l'entité n'existe pas. `VenueCrudController.php:57-86` | all |
| ADM-006 | Image du plan du lieu | Champ "Map or plan" (`'Map or plan'` → "Map / plan" / "Image / plan") : téléversement de fichier (BR-040) ; sous le widget, si une image existe, titre `map.current_image` et l'image (max 100 % × 800px). L'application historique stocke le fichier sous `public/uploads/maps/<originalbasename><uniqid>.<ext>` et le chemin en base ; la réécriture stocke une data URL en base (architecture). Les clés de traduction `map.shapes.*`, `map.edit_drawing.*`, `map.suggest_default_pointers` existent pour une fonctionnalité de dessin non implémentée (OQ-031). `MapImageField.php`, `templates/admin/form/map_image_form.html.twig` | all |
| ADM-007 | CRUD Floor | Colonnes de l'index : name, venue, rooms. Filtre : "venue" (filtre d'entité ; choix = tous les lieux pour un admin, ses propres lieux pour les autres). Formulaire : name ("Floor name"), venue (select ; **désactivé en édition**), rooms (collection imbriquée de salles avec leurs stands ; la liste pointe vers l'édition des Room). Suppression réservée aux admins. `FloorCrudController.php` | all |
| ADM-008 | CRUD Room | Colonnes de l'index : name, floor, booths. Formulaire : name ("Room name"), floor (désactivé en édition), booths (stands imbriqués ; la liste pointe vers l'édition des Booth). Suppression réservée aux admins. `RoomCrudController.php` | all |
| ADM-009 | CRUD Booth | Colonnes de l'index : name ("Booth name or number"), room, maxNumberOfParticipants, availableEquipment, allowAttendeeRegistration (badge statique). Formulaire : mêmes champs ; aide de allowAttendeeRegistration `admin.field.allow_attendee_registration.help`. Suppression réservée aux admins. `BoothCrudController.php` | all |
| ADM-010 | CRUD Activity | Colonnes de l'index : name, creators, neededEquipment. Formulaire : name, maxNumberOfParticipants (facultatif), description (texte riche, facultatif), creators (aide : phrase anglaise codée en dur "The users that are allowed to manage this activity. Note: you will always be included...", OQ-024), neededEquipment (BR-037). Suppression autorisée à quiconque y accède (OQ-008). `ActivityCrudController.php` | all |
| ADM-011 | CRUD des créneaux | Index/formulaire : event (obligatoire), booth (obligatoire), startsAt, endsAt (UTC, BR-047), availableEquipment. `open` non modifiable (OQ-013). Validation BR-006, BR-007, BR-008. Aucune restriction de propriété (OQ-005). `TimeSlotCrudController.php:80-94` | all |
| ADM-012 | CRUD des activités programmées | Colonnes de l'index : state (enum, choix désactivé), activity, timeSlot. Index non-admin : uniquement `submittedBy = me`. **Ni édition, ni suppression** (aucune action de ligne). Formulaire de création : activity (select obligatoire), timeSlot (select obligatoire). Si l'URL contient `?slot_id=<time slot id>` : le créneau est prédéfini et le champ désactivé, et après l'enregistrement la redirection mène au calendrier de l'événement (ADM-016) au lieu de l'index. État masqué à la création (démarre à `created`, `submittedBy` null → reste `created` jusqu'à acceptation/refus). Validation BR-009. Flash BR-049. `ScheduledActivityCrudController.php:105-173` | all |
| ADM-013 | Accepter une activité programmée | `POST /admin/scheduled-activity/accept/{id}` avec le champ de formulaire `_csrf`. 404 "Scheduled activity not found with this ID." si inconnue ; 400 "Invalid CSRF token." si `_csrf` est absent (la vérification de validité est cassée, OQ-001). Règle BR-013. Redirige toujours vers `admin_calendar_event` de l'événement de l'activité. | all |
| ADM-014 | Refuser une activité programmée | `POST /admin/scheduled-activity/reject/{id}`, mêmes vérifications ; règle BR-014 ; redirection vers le calendrier de l'événement. | all |
| ADM-015 | Calendrier : sélecteur d'événement | `GET /{locale}/admin/calendar`. "Choose an event:" puis un groupe de boutons : un bouton par événement à venir (BR-022 ; admin : tous ; autres : les leurs), le courant mis en évidence (`btn-primary`, les autres `btn-secondary`), ou un bouton rouge désactivé `calendar.modal.no_upcoming_event` s'il n'y en a aucun ; plus "Create new" (`button.create_new`) → nouvel événement. En dessous : alerte d'information `calendar.modal.choose_an_event`. Test : l'admin voit ["TDC 2025","Custom event"], ash ["TDC 2025"], visitor ["Custom event"]. `CalendarController.php:27-36`, `templates/admin/calendar/*.twig` | all |
| ADM-016 | Calendrier : vue d'un événement | `GET /{locale}/admin/calendar/{event_id}[?filter_state[]=...][&tz=...]`. Événement inconnu ou non-admin non propriétaire → flash `warning` "Event not found." + redirection vers ADM-015. Page : sélecteur d'événement (ADM-015), H4 "Event: <name>", carte de filtres (ADM-016a), calendrier, modale. **Configuration du calendrier** (`assets/admin/displayCalendar.js:77-191`, bibliothèque `@event-calendar` 4.6 chargée depuis un CDN) : vue `resourceTimelineDay` (frise horizontale par ressource, OQ-029), `height: auto`, locale = locale de l'utilisateur (`_` → `-`), heures formatées en `timeStyle: short` dans le fuseau d'affichage (paramètre `tz` ou fuseau de l'utilisateur), `nowIndicator: false`, ni modifiable, ni déplaçable, ni redimensionnable, `selectable` = `allowSelection` (ADM-017), `date` = début de l'événement, `validRange` = [début de l'événement, fin de l'événement], `highlightedDates` = début et fin, en-tête : titre à gauche, précédent/suivant à droite. **Ressources** (`Event::getCalendarResourceJson`, `Floor.php:61-77`, `Room.php:60-76`, `Booth.php:54-63`) : arbre des étages → salles → stands du lieu : `{id, title: name, children: [...], extendedProps: {slot_type: 'floor'|'room'|'booth'}}` (les stands n'ont pas de `children`). **Événements** (`Event::getCalendarSchedulesJson`, `Event.php:177-214` + `CalendarController.php:79-94`) : pour chaque créneau, pour chaque activité programmée dont l'état figure dans le filtre : `{id: scheduledActivity.id, title: activity.name, start, end (slot dates, RFC3339 in the user's timezone), resourceId: booth.id, extendedProps: {type: 'activity', description: activity.description, can_be_validated?: true (BR-052)}, color: state colour}` ; pour chaque créneau sans activité programmée : `{id: slot.id, title: '', start, end, resourceId: booth.id, extendedProps: {type: 'empty_slot'}, color: '#000'}`. **Interactions** : clic sur une activité → modale intitulée "Activity" avec le titre, "Starts at:"/"Ends at:" (`event.startsAt.colon`, `event.endsAt.colon` ; date medium + heure courte dans le fuseau d'affichage) et, si `can_be_validated`, les boutons Accept/Reject (ADM-019). Clic sur un créneau vide → ADM-018. Le redimensionnement de la fenêtre recalcule la largeur du calendrier. | all |
| ADM-016a | Calendrier : filtres d'état | Carte "Filters:" avec un formulaire GET : 4 cases à cocher bascules `filter_state[]` (icônes hourglass-half/clock/xmark/check, badge `text-bg-<css class>`, libellé `scheduled_activity.state.<value>`), cochées = filtre courant (BR-044), bouton `apply_filters` ("Apply filters"). `templates/admin/calendar/event/filters.html.twig` | all |
| ADM-017 | Calendrier : créer un créneau par sélection | Uniquement si `allowSelection` (historique : admins seulement, OQ-006). Sélectionner une plage horaire sur une ligne de **stand** (les lignes qui ne sont pas des stands et les sélections « journée entière » sont ignorées) ajoute un événement temporaire intitulé "⚠ " + `calendar.modal.unconfigured_timeslot` ("Time slot is not yet saved!") de type `empty_slot` avec un id généré `{generated-...}`. Un clic dessus ouvre la modale "Time Slot" avec : **Save** (confirmation `calendar.modal.add_timeslot.confirm` "Save this time slot?") → `POST /admin/timeslot/create-from-calendar` avec `_csrf`, `event_id`, `start`, `end` (ISO UTC depuis le navigateur), `booth_id` → BR-046 → rechargement de la page ; **Remove** (confirmation `calendar.modal.delete_timeslot.confirm`) → retire l'événement temporaire côté client uniquement. | all |
| ADM-018 | Calendrier : programmer une activité dans un créneau vide | Un clic sur un créneau vide enregistré ouvre la modale "Time Slot" avec le texte `calendar.modal.empty_slot_add` et un bouton `calendar.modal.add_schedule_to_timeslot` ("Schedule an activity") → `/{locale}/admin/scheduled-activity/new?slot_id=<slot id>` (ADM-012), qui redirige vers le calendrier après l'enregistrement. | all |
| ADM-019 | Calendrier : accepter / refuser depuis la modale | La modale d'activité affiche (si `can_be_validated`) un formulaire POST avec un `_csrf` caché et deux boutons de soumission : "Accept" (`schedule.list.confirm_accept_short`, confirmation `schedule.list.confirm_accept` "Accept this schedule?") → ADM-013 ; "Reject" (`schedule.list.confirm_reject_short`, confirmation `schedule.list.confirm_reject`) → ADM-014. Les confirmations utilisent le gestionnaire générique `[data-confirm]` (`assets/admin.js`). | all |
| ADM-020 | CRUD Users (admin uniquement) | Champs de recherche : id, username, email, roles. Index : username, email, roles (badges avec les noms de rôles traduits), emailConfirmed (interrupteur de bascule en ligne, comportement par défaut d'EasyAdmin), createdAt. Détail : id, username, email, roles, emailConfirmed, createdAt, updatedAt. Création : username, email, password (`formNewPassword`, aide `admin.entities.users.password_help` "Leave empty to generate a random password (recommended)"), "Add new roles" (`admin.roles.new`, collection de cases à cocher avec l'unique choix `ROLE_ADMIN`). Édition : username et email désactivés, emailConfirmed, ajout de rôles. Pas de suppression. Règles d'enregistrement BR-043, BR-025. `UsersCrudController.php` | web uniquement |
| ADM-021 | CRUD Attendee (masqué) | Existe avec les champs auto-générés par EasyAdmin (name, numberOfAttendees, scheduledActivity, registeredBy...), absent du menu, sans restriction (OQ-009). `AttendeeCrudController.php` | à décider (OQ-009) |
| ADM-022 | Widget d'édition du matériel | Collection de lignes (nom en texte, quantité numérique min 0) avec ajout/suppression ; affichage dans l'index/le détail sous forme de liste `name = value` (5 au maximum puis "(… n more items)"). BR-037. | all |
| ADM-023 | Comportement CRUD générique | Actions de ligne affichées en ligne ; action "detail" ajoutée à chaque index (sauf ScheduledActivity ; Users l'ajoute explicitement) ; messages flash BR-049 ; rafraîchissement des relations imbriquées BR-039 ; sinon, comportements par défaut d'EasyAdmin (pagination à 20 par page, recherche textuelle globale, colonnes triables, modale de confirmation de suppression, suppression par lot pour les CRUD où la suppression est autorisée). Les listes d'associations dans l'index/le détail sont rendues sous forme de `<ul>` (5 éléments au maximum puis `admin.field.association.too_many`), avec un lien vers la page d'édition de la cible lorsqu'un contrôleur d'édition est configuré (Venue→Floor, Floor→Room, Room→Booth). | all |

### 4.3 Parcours d'authentification (`AUTH`)

Tous les éléments AUTH sont **web uniquement**, sauf les remarques d'AUTH-012/AUTH-013. Les pages de connexion/inscription/réinitialisation utilisent le
gabarit minimal « login » d'EasyAdmin (`templates/admin/admin_minimal.html.twig`, `templates/login.html.twig`),
sauf la page du formulaire de réinitialisation qui utilise le gabarit public.

| Id | Parcours | URL | Comportement | Cibles |
|---|---|---|---|---|
| AUTH-001 | Page et soumission de connexion | `GET|POST /connexion | /login` | Formulaire (template de connexion d'EasyAdmin) : H1 "Log in" (`login`), champ `username` (libellé `login.username_or_email`), `password` (`login.password`), CSRF caché (intention `authenticate`), case "Remember me" (`login.remember_me`, cochée ; le « se souvenir de moi » est de toute façon forcé, BR-053), lien "Forgot your password?" (`forgot_password_text`) → AUTH-009, texte `no_account_register` avec un lien vers AUTH-006. Identifiants vérifiés par nom d'utilisateur ou e-mail (BR-028), puis UserChecker (BR-029). Succès → redirection vers le chemin cible enregistré (AUTH-002) ou `/{locale}/admin`. Échec → retour à la page de connexion avec l'erreur affichée dans `.alert.alert-danger` ("Invalid credentials." traduit dans le domaine `security`, ou le message du UserChecker). Le dernier nom d'utilisateur est prérempli. `AuthController.php:32-46`, `AppFormAuthenticator.php:28-56`, `UserCheckerTest` | web |
| AUTH-002 | Connexion avec cible | `GET /login?target=<path>` | Le chemin `target` est enregistré comme cible après connexion (utilisé par les liens « se connecter » de PUB-006/PUB-007, qui transmettent le chemin courant). Test : `?target=/event/{slug}` → redirection vers celui-ci après connexion. N'importe quelle valeur est acceptée (redirection ouverte, OQ-023). Un accès non authentifié à `/xx/admin...` enregistre aussi l'URL demandée comme cible (comportement par défaut de Symfony). | web |
| AUTH-003 | Déconnexion | `GET /deconnexion | /logout` | Déconnecte et redirige vers `/` (puis PUB-001). `config/routes.php:9`, `security.yaml:21-24`. GET sans CSRF. | web |
| AUTH-004 | Compte non confirmé | connexion | BR-029 ; message `authentication.error.user_email_not_confirmed`. | web |
| AUTH-005 | Se souvenir de moi | cookie | BR-053. | web |
| AUTH-006 | Inscription | `GET|POST /inscription | /register` | Page H1 "Create an account" (`register`) ; formulaire `registration_form` : username (`registration.username`), email (`email_address`), plainPassword (`registration.password`, autocomplete new-password) ; bouton `register` ; texte `have_account_login` avec un lien vers la connexion. Validation : BR-026, BR-041, contraintes de l'utilisateur. Succès : utilisateur créé avec locale = locale de la requête, mot de passe haché, e-mail **non** confirmé, e-mail de vérification envoyé (AUTH-007, dans la locale de la route), flash `success` "Registered!" (non traduit), redirection vers `/{locale}` (accueil). Affiche aussi les flashes de type `verify_email_error` (jamais définis). `RegistrationController.php:42-67` | web |
| AUTH-007 | E-mail de vérification | mail | Expéditeur : variable d'environnement `EMAIL_SENDER` avec le nom "Conventionist", destinataire : l'utilisateur ; objet `registration.email.title` (traduit dans la locale de la **requête**) ; corps HTML : H1 "Conventionist", H2 objet (dans la locale donnée), `registration.email.body` avec `%signedUrl%` (URL signée absolue vers AUTH-008, chemin localisé) et `%expiration%` (p. ex. "1 hour"). Envoyé de manière asynchrone via Messenger dans l'application historique. `RegistrationEmailVerifier.php:31-57`, `templates/registration/confirmation_email.html.twig` | web |
| AUTH-008 | Lien de vérification d'e-mail | `GET|POST /verification-email | /verify-email?<signature params>` | Si le visiteur n'est pas pleinement authentifié : en GET, stocker l'URI en session, flash `info` "Please login in to validate your email address." et afficher le formulaire de connexion (sans « se souvenir de moi », sans lien de mot de passe oublié) qui renvoie vers la même URL signée ; en POST, vérifier manuellement le nom d'utilisateur, le mot de passe et le CSRF — échec → flash `error` "Invalid credentials." + redirection vers la connexion. Puis valider la signature pour cet utilisateur : échec → flash `danger` (raison fournie par VerifyEmailBundle, traduite) + redirection vers AUTH-006 ; succès → e-mail confirmé (maintenant), BR-012, flash `success` "Your email address has been verified." + redirection vers la connexion (l'utilisateur n'est **pas** connecté). `RegistrationController.php:69-120`, `RegistrationControllerTest` | web |
| AUTH-009 | Demande de réinitialisation du mot de passe | `GET|POST /mot-de-passe/demande-reinitialisation | /password/request-reset` | Page "Reset your password" (`forgot_password.request.title`), champ email (`email_address`, NotBlank `forgot_password.request.email`), aide `forgot_password.request.help`, bouton `password_reset.submit` ("Send reset password request"). Soumission (toujours le même résultat, BR-042) : si un utilisateur a cet e-mail et n'est pas limité, générer un jeton et envoyer AUTH-010 ; afficher (200, même URL) la page de confirmation `password_reset.success` (avec `%expires_in%` et un lien « réessayer ») + lien `link.back_home`. Affiche les flashes `danger`. `ResetPasswordController.php:44-60,117-150` | web |
| AUTH-010 | E-mail de réinitialisation du mot de passe | mail | Expéditeur "Conventionist" ; objet `password_reset.email.title` ; corps H1 "Conventionist", H2 objet, `password_reset.email.body` avec `%signedUrl%` = URL absolue `/mot-de-passe/reinitialiser/{token} | /password/reset/{token}` (locale de la route) et `%expiration%`. `src/Mailer/PasswordResetMailer.php` | web |
| AUTH-011 | Formulaire de réinitialisation du mot de passe | `GET /password/reset/{token}` puis `GET|POST /password/reset` (idem en fr) | Avec le jeton dans l'URL : le stocker en session et rediriger vers la même route sans jeton (réécriture : session de réinitialisation côté serveur + cookie HttpOnly, D-5). Sans jeton en session : 404. Jeton invalide/expiré : flash `danger` "<problem validating> - <reason>" (traductions de ResetPasswordBundle) + redirection vers AUTH-009. Valide : page `password_reset.form.title` avec mot de passe répété ("New password", "Repeat Password") BR-041, bouton `password_reset.form.submit`. Succès : jeton supprimé, mot de passe haché et enregistré, session nettoyée, redirection vers `/{locale}` (pas de flash, non connecté). Ne confirme pas l'e-mail. `ResetPasswordController.php:62-115` | web |
| AUTH-012 | Locale des utilisateurs authentifiés | chaque requête | BR-048 : en l'absence d'attribut `_locale`, la locale de l'utilisateur connecté est appliquée (au traducteur également). Après connexion, la redirection utilise la locale de la requête courante. | web ; tauri/demo : locale stockée comme réglage local |
| AUTH-013 | Administrateur local (exigence de la réécriture) | n/a | En `tauri` et `demo`, il n'existe aucune page de connexion/inscription/réinitialisation/vérification ; l'utilisateur du contexte est un admin intégré (e-mail confirmé, `ROLE_ADMIN`). Les pages publiques se comportent comme pour un admin connecté. La barre de navigation n'affiche ni inscription, ni connexion, ni déconnexion. | tauri, demo |

---

## 5. Synthèse de l'applicabilité par cible

| Éléments | web | tauri | demo | Notes |
|---|---|---|---|---|
| BR-001..BR-011, BR-013..BR-015, BR-017..BR-022, BR-031..BR-040, BR-044..BR-052, BR-054, BR-055 | ✔ | ✔ | ✔ | Règles du domaine : implémentées dans les commandes TS et en Rust. |
| BR-012, BR-025..BR-030, BR-041..BR-043, BR-053 | ✔ | ✘ | ✘ | Comptes, mots de passe, e-mails, sessions. La création automatique de BR-030 est réservée au web (l'utilisateur local est l'administrateur). |
| BR-016, BR-023, BR-024 (propriété) | ✔ appliquée | données conservées, contournement admin | données conservées, contournement admin | |
| PUB-001..PUB-007 | ✔ | ✔ (en tant qu'admin local) | ✔ (en tant qu'admin local) | Les pages publiques servent aussi d'« aperçu » dans les cibles locales (OQ-027). |
| ADM-001..ADM-019, ADM-022, ADM-023 | ✔ | ✔ | ✔ | |
| ADM-020 (utilisateurs) | ✔ | ✘ | ✘ | |
| ADM-021 (participants) | OQ-009 | OQ-009 | OQ-009 | |
| AUTH-001..AUTH-012 | ✔ | ✘ | ✘ | |
| AUTH-013 | ✘ | ✔ | ✔ | |
| E-mails (AUTH-007, AUTH-010, BR-043) | ✔ (nodemailer / console) | ✘ | ✘ | |

---

## 6. Synthèse des fixtures (`src/DataFixtures/`)

À porter dans `database/fixtures/*.json` en conservant les ids. Les dates sont relatives à « aujourd'hui » au moment
du chargement (`+N days`, heure fixe). Les fixtures contournent la validation (plusieurs violent BR-007/BR-008, voir OQ-032).

**Utilisateurs** (`UserFixture.php`) : tous en fuseau Europe/Paris, locale fr ; mot de passe = nom d'utilisateur.

| id | nom d'utilisateur | e-mail | rôles | e-mail confirmé |
|---|---|---|---|---|
| 41f63479-09b0-41a6-b411-2ec5a5f98895 | admin | admin@test.localhost | ROLE_ADMIN | oui |
| 071cca41-faf6-4e7a-bc0f-a9d07d9bdb0e | ash | ash@test.localhost | — | oui |
| 1042e551-2d75-4ff4-bdfa-4f3046041d36 | visitor | visitor@test.localhost | — | oui |
| c96ec3dc-00e1-4410-b8ac-acecf7ee02e7 | unvalidated | unvalidated@test.localhost | — | **non** |

**Lieux** (`VenueFixture.php`) : `CPC` (ae58fc80-…, ville Le Puy, aucun créateur) ; `Custom`
(5bf81d94-…, ville Paris, créateurs [visitor]). Pas d'image de plan.

**Étages** : CPC → RDC (2012505d), Entresol (1625a324), 1e étage (9a395ed1), 2e étage (e441630e) ; Custom →
Ground floor (8b4822a8), Exterior tent (50fc8f3c), 1st floor (cf1b753c), 2nd floor (4f5d7818).

**Salles** : RDC → Hall principal (66d67ca4), Hall jeux (3bb3cb09), Salle musique (1613d07d) ; Entresol →
Salle entresol (2b5ec274), Scène (c7e59b12) ; Ground floor → Custom Entry hall (4c1b1ef2), Custom Hall 1
(8fbdb6b0), Custom Hall 2 (d15540a4) ; Exterior tent → Custom Tent (d0de1415) ; 1st floor → Custom Room 10
(45ea8b7f), 11 (8f9277a3), 12 (dbe9de9e).

**Stands** (nombre max. de participants) : Hall principal → Table face pôle JdR 1 (89bda66f, 5, équipement
{table: 2, chairs: 6}), Table face pôle JdR 2 (c38cf5f3, 5) ; Salle entresol → Table proto 1 (c63002e0, 4),
Table proto 2 (8f78c289, 4) ; Salle musique → Salle musique (fdba95d8, 250) ; Scène → Public (51c6cc9c, 280),
Participants scène (8270020d, 6) ; Hall jeux → Hall jeux 01..05 (957ce373, 87a53b82, 16770e01, aef45ceb,
71737597 ; 6 chacun), Stand désactivé (88ff29c7, 6) ; Custom Entry hall → Custom Main hall table 1 (c04a5f37, 6,
**allowAttendeeRegistration = false**). Tous les autres : allowAttendeeRegistration = true.

**Évènements** (`EventFixture.php`) :

| id | nom / slug | dates | lieu | créateurs | indicateurs |
|---|---|---|---|---|---|
| 322c94a8-ab40-41c6-b272-d605d03e068f | TDC 2025 / `tdc-2025` | +100 j 08:00 → +101 j 20:00 | CPC | [ash] | publié, les deux types d'inscription autorisés |
| 36b1b285-ec34-49e4-b462-93a313995cc9 | Custom event / `custom-event` | +200 j 08:00 → +201 j 20:00 | Custom | [visitor] | publié, allowActivityRegistration = false, allowAttendeeRegistration = false |

Descriptions : textes lorem ipsum sur plusieurs paragraphes (à copier tels quels).

**Activités** : Activité de jeu (5b555f8d, max. 5, créateurs [visitor]) ; Visitor activity (6d443a40, max. 5,
[visitor]) ; Concert (d5ca41b2, max. 180, aucun créateur). Descriptions « Lorem ipsum ».

**Créneaux horaires** (tous sur l'évènement TDC 2025 ; jour = +100 ou +101 jours) :

| id | jour | horaire | stand | ouvert |
|---|---|---|---|---|
| 28b98eb2-4fef-4587-9749-25af666c25e0 | +100 | 01:00–02:00 | Table face pôle JdR 1 | oui |
| 11cca5a1-57f5-408c-bb2d-27cd0631fc5c | +100 | 02:00–03:00 | Table face pôle JdR 1 | oui |
| 4ae5a1ed-8c39-4c4e-9f0a-2b4169ecabf1 | +100 | 03:00–04:00 | Table face pôle JdR 1 | oui |
| 1d508edc-2963-4014-b822-32bb771d2245 | +100 | 04:00–05:00 | Table face pôle JdR 1 | oui |
| ed52861f-3cfd-47df-ac1d-ffaedf6910e8 | +100 | 06:00–07:30 | Hall jeux 01 | oui |
| e466073c-d660-48bb-bff3-61bd2a957a2c | +101 | 03:00–07:00 | Public | oui |
| 29f08a4f-4c31-4735-9280-3eb103df1b9a | +101 | 03:00–07:00 | Public | oui |
| 58a6fd03-9767-4828-a068-eaed48545b92 | +101 | 07:00–08:00 | Table proto 1 | oui |
| 1646ae7d-5414-44e8-89a2-c56a12808172 | +101 | 07:00–09:00 | Hall jeux 01 | non |
| cf377cb5-31b4-421f-85b6-31c44086aef3 | +101 | 10:00–11:00 | Hall jeux 01 | non |
| 8291aaea-7ea5-42f3-89f8-2a85257bac02 | +101 | 11:00–12:00 | Stand désactivé | non |

**Activités programmées** :

| id | activité | créneau | état | soumise par |
|---|---|---|---|---|
| 5d079782-f013-4a81-9223-45670d4e102b | Activité de jeu | 28b98eb2 | created | admin |
| 449c8f33-1dc8-44d6-a9f3-d90aa2e06740 | Activité de jeu | 28b98eb2 | pending_review | admin |
| 6a6ab381-d2ab-4d54-9c70-c4beb58b5dce | Visitor activity | 28b98eb2 | pending_review | visitor |
| 27b0dc33-d685-45db-aad6-4162f8bccc94 | Visitor activity | 4ae5a1ed | rejected | visitor |
| f166e2cf-0f87-4aff-90d8-1a7466480238 | Visitor activity | 1d508edc | accepted | visitor |
| e0c60354-7a9f-4a5a-93b2-66f6892008e9 | Concert | 29f08a4f | accepted | visitor |
| f3aeb57e-ea18-46f8-8221-8972c627cf49 | Visitor activity | cf377cb5 | created | unvalidated |
| 377f90c8-6ad3-4110-9c3a-595c8ea5e7a3 | Visitor activity | 8291aaea | created | unvalidated |

**Participants** : 7f10eb24-e82d-4f0d-890a-c9cda56b0905 « Alex Doe », 1 participant, sur f166e2cf, inscrit par
visitor.

Vue publique attendue de `tdc-2025` à partir de ces fixtures : jour +100 → étage RDC → Hall principal (4 créneaux de
JdR 1, le 4e accepté « Visitor activity 04:00 - 05:00 ») et Hall jeux (1 créneau ouvert) ; jour +101 → étage
Entresol → Scène (2 créneaux : un ouvert, un accepté « Concert 03:00 - 07:00 ») et Salle entresol (1 créneau ouvert).
Total : 8 cartes (EventControllerTest).

---

## 7. Questions ouvertes et bugs de l'application historique

Chaque élément : description, preuve, décision suggérée (à confirmer par l'orchestrateur).
Indication de sévérité : **S** = sécurité, **B** = bug fonctionnel, **G** = manque/fonctionnalité incomplète, **I** = i18n/UX.

| Id | Sév. | Problème | Preuve | Suggestion |
|---|---|---|---|---|
| OQ-001 | S | Les points d'accès d'acceptation/refus/création depuis le calendrier sont hors de `/{locale}/admin` → **aucune authentification** ; aucune vérification par voter (`CAN_VALIDATE_SCHEDULE`, `CAN_CREATE_TIME_SLOTS_FOR_EVENT`) ; la vérification CSRF est sans effet (`getToken($csrfToken)` utilise la valeur soumise comme identifiant de jeton, elle est donc toujours valide). Même schéma CSRF défaillant dans AUTH-008 (`RegistrationController.php:87`). | `ScheduledActivityCrudController.php:46-57,79-90`, `TimeSlotCrudController.php:37-43` | Réécriture : exiger côté serveur l'authentification + `CAN_VALIDATE_SCHEDULE` (accepter/refuser) et la propriété de l'évènement ou le rôle admin (création de créneau). |
| OQ-002 | S | Les non-admins peuvent consulter/modifier n'importe quel Event, Venue, Floor, Room, Booth, Activity, TimeSlot par URL directe (EasyAdmin n'applique pas la restriction de la requête d'index au détail/à l'édition ; aucune permission par entité). | 2.6 | Réécriture : appliquer la propriété à la lecture/mise à jour d'une entité (portage de la branche « owner » des voters). |
| OQ-003 | G | La création d'un lieu par un non-admin ne l'ajoute pas comme créateur, et le formulaire Venue n'a pas de champ créateurs → le créateur perd immédiatement l'accès (index restreint aux lieux possédés). | `VenueCrudController.php` (pas de `persistEntity`, pas de champ créateurs) | Ajouter automatiquement le créateur comme pour Event/Activity ; ajouter un champ créateurs comme pour Event. |
| OQ-004 | S | Les listes de choix du back-office (créateurs = tous les utilisateurs, lieux, étages, salles, stands, évènements, activités, créneaux) ne sont pas filtrées par propriété pour les non-admins → fuite de données et rattachements entre locataires. | `EventCrudController.php:82-84`, `FloorCrudController.php:98`, etc. | Filtrer les choix par propriété côté serveur ; sélecteur de créateurs : recherche par nom d'utilisateur/e-mail exact ? À décider. |
| OQ-005 | S | Le CRUD TimeSlot n'a aucune restriction de propriété : les non-admins listent/modifient/suppriment tous les créneaux. | `TimeSlotCrudController.php` | Restreindre aux créneaux des évènements possédés (sémantique de `TimeSlotVoter`). |
| OQ-006 | B | La sélection dans le calendrier utilise `is_granted('CAN_CREATE_TIME_SLOTS_FOR_EVENT', {event: event})` : le sujet est un tableau, donc seuls les admins peuvent créer des créneaux depuis le calendrier, alors que le voter vise les propriétaires. | `calendar_event.html.twig:54`, `TimeSlotVoter.php:43-45` | Autoriser l'admin ou le propriétaire de l'évènement. |
| OQ-007 | B | Le texte d'aide indique que l'utilisateur est toujours conservé parmi les créateurs, mais en édition il peut se retirer et perdre l'accès. | `admin.field.creators.help`, `EventCrudController.php:64-73` | Ré-ajouter aussi l'utilisateur non-admin courant lors de la mise à jour, ou modifier le texte. |
| OQ-008 | G | Les voters `CAN_DELETE_ACTIVITY` / `CAN_DELETE_TIMESLOT` / `CAN_EDIT_ACTIVITY` / `CAN_VIEW_VENUES` existent mais ne sont pas utilisés ; la suppression d'Activity et de TimeSlot est ouverte à toute personne ayant accès au back-office. | `ActivityVoter.php`, `TimeSlotVoter.php` | Appliquer les voters : suppression d'activité/créneau réservée à l'admin (comme le disent les voters), modification d'activité par le propriétaire. |
| OQ-009 | G/S | Le CRUD Attendee caché liste tous les participants (noms, utilisateurs) à tout utilisateur connecté. | `AttendeeCrudController.php` | Soit le supprimer, soit le réserver à l'admin/au propriétaire de l'évènement (une liste en lecture seule par activité programmée serait utile). |
| OQ-010 | G | `published` existe (les fixtures le renseignent) mais n'est pas modifiable dans l'admin et est ignoré par la page d'accueil et la page d'évènement : les évènements non publiés sont publics. `locale`, `url`, les champs de contact et `image` sont aussi inutilisés. | `Field/Published.php`, `EventRepository.php:20-35,62-89` | Décider : ajouter « published » au formulaire et masquer publiquement les évènements non publiés (intention probable), ou supprimer le champ. |
| OQ-011 | B | La gestion des fuseaux horaires est incohérente : champs admin de TimeSlot en UTC, le calendrier convertit dans le fuseau de l'utilisateur, la création de créneau depuis le calendrier convertit en UTC, les dates d'Event et les pages publiques utilisent le fuseau du serveur, les fixtures utilisent l'heure locale du serveur. Le contrat d'architecture impose des heures locales « murales » sans fuseau. | BR-047 | Stocker et afficher partout des heures murales (aucune conversion) ; supprimer `?tz=` ; conserver la colonne `user.timezone` pour un usage futur. |
| OQ-012 | B | La vérification de chevauchement des créneaux ignore le stand : deux créneaux du même évènement à la même heure sur des stands différents sont refusés par le formulaire CRUD (mais le point d'accès du calendrier et les fixtures les créent). | `TimeSlotRepository.php:20-38` | Vérifier le chevauchement par **stand** (conforme au message « même heure et même lieu »). |
| OQ-013 | G | `TimeSlot.open` n'est modifiable nulle part (seules les fixtures le mettent à `false`). | `TimeSlotCrudController.php:85-94` | Ajouter une case à cocher « ouvert » au formulaire de créneau. |
| OQ-014 | B | Accepter une activité programmée déjà `rejected`/`accepted` refuse quand même les autres propositions du créneau, puis ne fait silencieusement rien pour la cible. `findAtSameTimeSlot` ignore aussi les autres propositions de la même activité sur le créneau. | `ScheduledActivityCrudController.php:59-76`, `ScheduledActivityRepository.php:39-51` | Refuser l'acceptation quand `!canChangeState()` ; comparer par id d'activité programmée plutôt que par id d'activité. |
| OQ-015 | B | `getDays()` compte des périodes complètes de 24 h : un évènement qui passe minuit avec une durée < 24 h (ou dont l'heure de fin est antérieure à l'heure de début le dernier jour, p. ex. 20:00 → +1 jour 08:00) perd son dernier jour. | `Event.php:92-104` | Itérer sur les dates calendaires de la date de début à la date de fin incluses. |
| OQ-016 | B | Aucune suppression en cascade/des orphelins : retirer un étage/une salle/un stand imbriqué dans le formulaire de lieu ne le supprime pas ; supprimer des entités ayant des enfants provoque une erreur de base de données (500). | migration `:235-252`, entités | Décider d'un comportement explicite : interdire la suppression avec une erreur `conflict` claire, et faire en sorte que le retrait d'un élément imbriqué le supprime réellement (si aucun créneau ne le référence). |
| OQ-017 | G | `maxNumberOfParticipants` (Activity, Booth) n'est jamais appliqué ; `numberOfAttendees` d'un participant n'a pas de minimum (0 ou négatif acceptés via des clients non HTML). | | Rester informatif ou appliquer la capacité ? Minimum de 1 suggéré. |
| OQ-018 | S | Les formulaires publics acceptent n'importe quel e-mail : un visiteur anonyme peut inscrire des participants / soumettre des activités **au nom d'un utilisateur existant** (y compris des admins) simplement en tapant son e-mail ; pour les utilisateurs confirmés, la proposition passe même directement en `pending_review`. | BR-030, `SubmitActivityToSlotType.php:83-85` | Web : pour un e-mail existant, exiger la connexion (ou un lien de confirmation par e-mail) au lieu d'un rattachement silencieux. |
| OQ-019 | B | Utilisateurs créés automatiquement : la colonne mot de passe reçoit une chaîne aléatoire brute (pas un hash) — sans danger mais étrange ; le nom d'utilisateur = partie locale de l'e-mail peut entrer en collision avec un nom existant → erreur d'unicité en base (500) ; aucun e-mail de vérification n'est envoyé, ces utilisateurs ne peuvent donc jamais confirmer leur e-mail (la réinitialisation du mot de passe ne le confirme pas) ni jamais se connecter. | `ActivityAttendeeRegisterController.php:78-83`, `SubmitActivityToSlotController.php:69-75` | Générer un nom d'utilisateur unique, envoyer l'e-mail de vérification, laisser le parcours de réinitialisation confirmer l'e-mail. |
| OQ-020 | I | Les utilisateurs créés automatiquement par le parcours participant ne reçoivent pas la locale de la requête (`fr` par défaut), contrairement au parcours de soumission. | `ActivityAttendeeRegisterController.php:78-83` | Utiliser la locale de la requête dans les deux cas. |
| OQ-021 | B | L'unicité de l'e-mail n'est garantie que par la base (inscription avec un e-mail existant → 500). | `User.php:15-17` | Ajouter une erreur de validation (« There is already an account with this e-mail », nouvelle clé i18n). |
| OQ-022 | B | La création d'utilisateur par l'admin envoie toujours l'e-mail de réinitialisation du mot de passe, même quand un mot de passe a été saisi (`eraseCredentials()` met `formNewPassword` à null avant la vérification). Peut aussi lever une exception en cas de limitation de débit. | `UsersCrudController.php:84-99` | N'envoyer que lorsqu'aucun mot de passe n'a été saisi (intention du commentaire). |
| OQ-023 | S | `/login?target=` accepte n'importe quelle URL (redirection ouverte). | `AuthController.php:38-40` | N'accepter que des chemins relatifs de même origine. |
| OQ-024 | I | Chaînes non traduites / manquantes : clé `event.error.cannot_register_to_activity` absente des deux catalogues ; message de violation `scheduled_activity` (brut) ; messages flash "Registered!", "Your email address has been verified.", "Please login in to validate your email address.", "Invalid credentials.", "Event not found.", "Successfully created new time slot!", "Cannot accept schedule: ...", "Cannot reject schedule: ...", `Successfully created/updated "%s"!` ; titre "Venue Map" ; titres de page "Reset your password", "Password Reset Email Sent" ; aide des créateurs d'Activity (phrase codée en dur) ; les valeurs EN de `event.activity.submit_activity.create_new_activity` / `select_existing_activity` sont des valeurs provisoires (`__event...`) ; `admin.entities.users.password_help` FR contient "(recommended)" ; sujets des e-mails traduits dans la locale de la requête mais corps dans la locale donnée. Type de flash `error` (pas une classe Bootstrap) au lieu de `danger`. | traductions, contrôleurs | Réécriture : toutes les chaînes passent par l'i18n en/fr ; créer les clés manquantes avec des textes pertinents. |
| OQ-025 | B | Le lien « Administration » de la barre de navigation n'apparaît que pour `ROLE_ADMIN` alors que les visiteurs peuvent utiliser le back-office (l'appel à l'action de l'accueil l'affiche à tout utilisateur connecté). | `base.html.twig:72-79` vs `index/index.html.twig:11-14` | L'afficher à tout utilisateur connecté. |
| OQ-026 | B | PUB-007 ne vérifie pas `event.allowActivityRegistration` (seule la page d'évènement masque le lien) ; l'URL directe fonctionne. Pour PUB-006, c'est correct (vérifié via BR-019). | `SubmitActivityToSlotController.php:41-45` | Refuser aussi quand l'évènement n'autorise pas l'inscription d'activités (même flash). |
| OQ-027 | G | Cibles locales (tauri/demo) : que montrer pour les pages publiques, l'interface liée à l'authentification, les champs créateurs, le menu Utilisateurs, « Retour au site » ? | contrat d'architecture | Suggestion : conserver les pages publiques comme aperçu, masquer l'interface d'authentification et le CRUD des utilisateurs, garder les champs créateurs masqués. |
| OQ-028 | B | La carte « Venues » du tableau de bord pointe vers l'index des créneaux ; le tableau de bord non-admin est vide. | `admin_view.html.twig:36-42`, `user_view.html.twig` (vide) | Pointer vers l'index des lieux ; afficher les mêmes cartes aux non-admins. |
| OQ-029 | G | Le calendrier historique utilise la vue `resourceTimelineDay` (plugin resource-timeline de `@event-calendar`) alors que le contrat d'architecture mentionne `@event-calendar/resource-time-grid`. | `displayCalendar.js:77-79` | Utiliser `@event-calendar/resource-timeline` (pour correspondre à l'historique) ou accepter resource-time-grid comme changement délibéré. |
| OQ-030 | I | `Venue.getAddress()` concatène les parties sans séparateur (« 1 rue X75000Paris »). | `Field/Address.php:34-42` | Joindre les parties non vides avec « , ». |
| OQ-031 | G | La prise en charge des plans est partielle : `getMapJson()` référence `$this->rooms`/`Room::getMapJson()` qui n'existent pas sur Venue (code mort) ; des traductions pour un éditeur de dessin/pointeurs de plan (`map.shapes.*`, `map.edit_drawing.*`, `map.suggest_default_pointers`) existent sans implémentation ; `devtools/generate-pointers.bash` existe. | `Field/MapImage.php:68-83` | Hors périmètre de la parité : porter uniquement l'envoi + l'affichage ; garder les clés pour plus tard. |
| OQ-032 | B | Les fixtures violent la validation : créneaux TDC à 01:00–07:30 alors que l'évènement commence à 08:00 (BR-007) ; les créneaux e466073c et 29f08a4f se chevauchent sur le même stand (BR-008). | `TimeSlotFixture.php` | Les garder telles quelles pour la parité des tests de la vue publique, ou décaler les horaires dans la plage de l'évènement (puis mettre à jour les textes attendus). À décider. |
| OQ-033 | B | `filter_state` du calendrier avec une valeur inconnue → `ValueError` (500). | `CalendarController.php:61` | Ignorer les valeurs inconnues. |
| OQ-034 | G | Aucune interface pour modifier sa propre locale/son fuseau/son mot de passe une fois connecté ; pas de page de profil. | | Hors périmètre sauf demande. |
| OQ-035 | B | `AppFormAuthenticator` ignore le champ `_target_path` (`target_path` dans les templates) ; `RegistrationController::renderVerifiedLogin` repose sur le fait que le formulaire est posté vers l'URL courante. | `login.html.twig:4`, `AppFormAuthenticator.php:44-51` | Réécriture : paramètre explicite `redirectTo` à la connexion, validé (OQ-023). |
| OQ-036 | S | Déconnexion via GET sans CSRF. | `config/routes.php:9` | Web : commande de déconnexion en POST. |

---

## 7bis. Décisions (product owner, 2026-12-14)

Ces décisions s'imposent à la réécriture et priment sur la « parité » lorsqu'elles entrent en conflit avec le comportement historique.

- **D-1 Les bugs de sécurité sont corrigés** (OQ-001, 002, 004, 005, 009, 018, 023, 036) : chaque commande applique l'authentification et la propriété côté serveur (web) et via `permissions` (toutes les cibles) ; API JSON protégée contre le CSRF ; aucune redirection ouverte ; la déconnexion est une commande POST.
- **D-2 Les bugs fonctionnels sont corrigés** en suivant la suggestion « Réécriture : » de chaque question ouverte (OQ-003, 006, 007, 008, 010, 011, 012, 013, 014, 015, 016, 019, 020, 021, 022, 024, 025, 026, 028, 030, 033, 035). Chaque écart par rapport à l'historique est marqué de son id OQ dans les commentaires du code et dans `COMMANDS.md`.
- **D-3 Choix spécifiques :**
  - OQ-004 : le sélecteur de créateurs recherche les utilisateurs par nom d'utilisateur ou e-mail exact (pas de liste complète des utilisateurs pour les non-admins).
  - OQ-009 : la liste des participants est en lecture seule, visible par les admins et par les propriétaires de l'évènement, par activité programmée.
  - OQ-010 : `published` devient modifiable sur les évènements ; les évènements non publiés sont masqués des pages publiques (visibles dans le back-office).
  - OQ-016 : supprimer une entité qui a encore des enfants renvoie une erreur `conflict` ; retirer un élément imbriqué dans un formulaire le supprime réellement si rien ne le référence, sinon `conflict`.
  - OQ-017 : `number_of_attendees` minimum 1 ; les capacités restent informatives (affichées, non appliquées).
  - OQ-018 : sur la cible web, utiliser un e-mail appartenant à un compte existant exige d'être connecté avec ce compte.
  - OQ-029 : utiliser `@event-calendar/resource-timeline` (`resourceTimelineDay`), comme l'historique.
  - OQ-031 : plans : envoi + affichage uniquement ; garder les clés i18n des plans pour plus tard.
  - OQ-032 : décaler les horaires des fixtures pour qu'ils respectent BR-007/BR-008, et mettre à jour en conséquence les textes attendus de la vue publique.
  - OQ-034 : pas de page de profil (hors périmètre).
- **D-4 Cibles locales (OQ-027) : site public complet.** Tauri et demo affichent les pages publiques ; la soumission d'activités et l'inscription de participants se font en tant qu'admin local (les champs nom/e-mail restent demandés là où le formulaire en a besoin). Les liens de connexion, d'inscription, de réinitialisation du mot de passe et le CRUD des utilisateurs sont masqués ; les champs créateurs sont masqués.

### 7ter. Écarts consignés après REVIEW-1 — tous **rejetés et résolus par D-5** (7quater)

Trace historique : ces choix d'implémentation ont été rejetés par le product owner le 2026-12-15
et la réécriture suit désormais le comportement historique (voir 7quater, « Implémentation »). Aucun d'entre eux
ne correspond plus au comportement actuel.

- (résolu par D-5) **BR-005 (F-19)** : le slug d'un évènement est généré uniquement à la création et **n'est pas régénéré
  lors d'un renommage**, afin que les URL publiques restent stables (le `updatable` de Gedmo dans l'historique le régénérait).
- (résolu par D-5) **PUB-004 (F-28)** : la page d'évènement affiche **un onglet par jour** (onglets ARIA, touches fléchées) au lieu
  d'une colonne par jour, pour les petits écrans ; tous les panneaux de jour restent dans le DOM.
- (résolu par D-5) **ADM-001 (F-25)** : les URL du back-office sont `/admin/...` sans le préfixe `/{locale}` ; la locale
  de ces pages est `?lang=`, puis la locale de l'utilisateur connecté (AUTH-012, web), puis le
  choix mémorisé du menu des langues.
- (résolu par D-5) **ADM-023 (F-25)** : pas de suppression par lot dans les listes CRUD (suppression réservée à l'admin, un élément à la fois
  avec confirmation).
- (résolu par D-5) **AUTH-008** : le lien de vérification suffit à confirmer l'e-mail (sans demande d'identifiants) ; l'utilisateur
  n'est pas connecté.
- (résolu par D-5) **AUTH-011 (F-17)** : au lieu de déplacer le jeton de réinitialisation dans la session serveur, la page le retire
  de la barre d'adresse une fois lu et le conserve dans le `sessionStorage` de l'onglet.
- (résolu par D-5) **BR-048** : `?lang=` ne s'applique qu'aux pages sans locale dans leur URL (back-office, `/`) ;
  `/?lang=en` redirige vers `/en`.

## 7quater. Décision D-5 (product owner, 2026-12-15)

Les sept écarts de 7ter sont **rejetés** : la réécriture doit reproduire le comportement historique pour BR-005,
PUB-004, ADM-001, ADM-023, AUTH-008, AUTH-011 et BR-048, tout en conservant chaque correctif de sécurité de D-1
(autorisation côté serveur, API protégée contre le CSRF, suppressions réservées à l'admin, conflit en présence d'enfants, limitation de débit) :

- BR-005 : le slug de l'évènement est régénéré quand le nom change (comportement Gedmo, unicité conservée).
- PUB-004 : onglets par jour sur petits écrans ; une colonne par jour, comme l'historique, à partir du point de rupture Bootstrap `lg`.
- ADM-001 : les URL du back-office sont `/{locale}/admin/...` comme dans l'historique (les anciennes URL `/admin/...` redirigent vers la
  locale de l'utilisateur / la locale par défaut).
- ADM-023 : suppression par lot dans les listes d'administration (sélection multiple, une seule confirmation), chaque élément passant par
  les mêmes règles de permission et de `conflict` que la suppression unitaire ; le résultat indique les éléments supprimés et refusés.
- AUTH-008 : le lien de vérification exige que l'utilisateur se connecte (mot de passe) avant que l'e-mail soit
  confirmé, comme dans l'historique, avec une protection CSRF fonctionnelle.
- AUTH-011 : le jeton de réinitialisation est stocké côté serveur (sémantique de session de l'historique) : l'URL du jeton est
  échangée contre une session de réinitialisation côté serveur de courte durée et le navigateur est redirigé vers une URL
  sans le jeton.
- BR-048 : `?lang=` se comporte comme dans l'historique sur chaque page où l'historique le prenait en compte.

**Implémentation (2026-12-15)** — chaque élément de 7ter est résolu :

- BR-005 : `update_event` régénère le slug quand le nom (après suppression des espaces superflus) change (même slugger, unique
  avec `-1`, `-2`…, le slug de l'évènement lui-même n'étant pas compté comme pris) ; nom inchangé → même slug.
  COMMANDS §4.1. Miroir Rust en attente (`tests/contract/known-failures.json`).
- PUB-004 : `EventPage.svelte` affiche chaque jour une seule fois avec `EventDay.svelte` : en dessous de `lg`, une liste d'onglets
  (`d-lg-none`) affiche un panneau de jour à la fois (panneaux inactifs `d-none d-lg-block`) ; à partir de `lg`, chaque
  panneau est une colonne de grille (`col-lg`) avec son titre de date, comme dans l'historique.
- ADM-001 : back-office sous `/{locale}/admin/...` (`src/routes/[locale=locale]/admin/`), la locale de l'URL
  prime et le menu des langues change l'URL. Les anciennes URL `/admin/...` redirigent vers
  `/{locale}/admin/...` (chemin et query conservés, `lang` retiré) avec BR-048 : `?lang=`, puis la
  locale de l'utilisateur connecté (web), puis la préférence du navigateur / le choix mémorisé. Après connexion, la
  destination par défaut est `/{current locale}/admin` (AUTH-001).
- ADM-023 : `delete_many { entity, ids }` (COMMANDS §10), réservé à l'admin, chaque id passant par le
  `delete_*` de l'entité dans sa propre transaction, résultat `{ deleted, refused[] }` ; les listes ont des cases à cocher par ligne
  (page courante) et une seule confirmation pour la sélection.
- AUTH-008 : la page du lien de vérification affiche le formulaire de connexion (message d'information "Please log in to validate
  your email address.") ; `verify_email` exige le `username` + `password` du compte du jeton
  (un appelant connecté peut les omettre), avec la même limitation de débit que `login` ; CSRF = l'API exclusivement JSON (la vérification
  du jeton de formulaire de l'historique était sans effet, OQ-001). Succès → page de connexion, non connecté. La page garde
  l'utilisateur sur le formulaire après des identifiants erronés (l'historique redirigeait vers la page de connexion et perdait le lien).
- AUTH-011 : lien de l'e-mail `/password/reset/{token}` | `/mot-de-passe/reinitialiser/{token}` (routes
  de l'historique) ; le serveur web stocke le jeton (haché) dans une session de réinitialisation côté serveur de 15 minutes, liée
  à un cookie HttpOnly `SameSite=Strict`, et redirige (303) vers l'URL sans jeton ; la page vérifie
  la session (`check_password_reset` : aucune → 404, jeton invalide → message danger + page de demande) ;
  `reset_password { password }` lit la session ; succès → `/{locale}` (historique), non connecté.
  L'approche par `sessionStorage` est supprimée. Migration `0002-password-reset-sessions.sql`.
- BR-048 (le `LocaleListener` de l'historique n'applique `?lang=` qu'aux routes sans attribut `_locale`) :
  les pages avec une locale dans l'URL (routes publiques localisées, `/{locale}`, `/{locale}/admin`) ignorent `?lang=`
  et la locale de l'utilisateur ; les pages sans locale prennent en compte `?lang=` (anciennes URL `/admin/...`, page introuvable
  d'une URL inconnue). `/` reproduit exactement `IndexController::root` (`IndexController.php:19-31`) :
  sans `?lang=` → la locale de l'utilisateur connecté (web), sinon la préférence du navigateur ; **avec**
  `?lang=` (qui définit `_locale`) → la préférence du navigateur, c.-à-d. que `?lang=` n'est pas la cible de redirection
  (bizarrerie de l'historique conservée volontairement ; à revoir si le product owner préfère `/?lang=en` → `/en`).

## 7quinquies. Décision D-6 (product owner, 2026-12-15)

Le paramètre de requête `?lang=` **n'est pas pris en charge** (il n'est pas nécessaire ; l'historique l'utilisait surtout pour le
panneau d'administration). Cela remplace les parties concernant `?lang=` de BR-048, PUB-003 et de l'élément BR-048 de D-5 : la locale
vient de l'URL (`/{locale}/...`, site public et back-office) ; les pages qui n'en ont pas (`/`, anciennes
URL `/admin/...`, page introuvable) utilisent la locale de l'utilisateur connecté (web, AUTH-012), puis la
préférence du navigateur / le choix mémorisé. Un `?lang=` présent dans une URL est ignoré (et conservé tel quel dans les
query strings redirigées).

## 8. Tests PHPUnit de l'application historique (pour un portage ultérieur)

Base de test = fixtures (section 6). « les deux locales » = data provider sur `fr` et `en`.

| Test (fichier) | Ce qu'il vérifie | Ids liés |
|---|---|---|
| `tests/SmokeTest.php` | Chaque route GET statique renvoie une réponse réussie (connexion ignorée ; routes `/admin` connecté en admin). | toutes les pages |
| `Controller/Admin/DashboardControllerTest::testAdminPermissions` | En tant qu'admin, visitor, ash : `/fr/admin` répond 200 et les liens du menu sont exactement : Retour au site, Tableau de bord, Évènements, Calendrier, Lieux d'accueil, Étages, Salles, Stands, Activités, Créneaux horaires, Programmation (+ Utilisateurs/utilisatrices pour l'admin uniquement). | ADM-001 |
| `Controller/Admin/CalendarControllerTest::testCalendarEventsList` | Boutons d'évènement de `/en/admin/calendar` : admin [TDC 2025, Custom event], ash [TDC 2025], visitor [Custom event]. | ADM-015, BR-022 |
| `Controller/Admin/ActivityCrudControllerTest` | Index en admin = les 3 activités (colonne name) ; en visitor = les activités qu'il a créées ; nouvelle activité en admin et en visitor (redirection + flash `Successfully created "New Activity"!` + la ligne existe) ; modification de « Activité de jeu » (flash `Successfully updated ...`). | ADM-010, BR-024, BR-049 |
| `Controller/Admin/EventCrudControllerTest` | Index admin = 2 évènements ; visitor = [Custom event] ; création en admin et en visitor (name, description, dates, lieu CPC) ; modification de TDC 2025. | ADM-003 |
| `Controller/Admin/VenueCrudControllerTest` | Index admin = 2 ; visitor = [Custom] ; création (name, address1) ; modification de CPC (name, city, address1). | ADM-004 |
| `Controller/Admin/FloorCrudControllerTest` | Index admin = 8 étages (name, venue) ; visitor = les 4 étages de Custom ; nouvel étage dans CPC ; modification de RDC. | ADM-007 |
| `Controller/Admin/RoomCrudControllerTest` | Index admin = 12 salles ; visitor = les 7 salles « Custom ... » ; nouvelle salle sur RDC ; modification de Hall principal. | ADM-008 |
| `Controller/Admin/BoothCrudControllerTest` | Index admin = 14 stands (name, max participants) ; visitor = stands de Custom Entry hall = stands nommés « Custom ... » (1) ; nouveau stand dans Hall jeux ; modification de « Table face pôle JdR 1 ». | ADM-009 |
| `Controller/Admin/ScheduledActivityCrudControllerTest` | Index admin = 8 (activity, timeSlot) ; visitor = celles soumises par visitor (4) ; création en admin (Activité de jeu sur ed52861f) et en visitor (Visitor activity sur ed52861f) : redirection + `Successfully created "..."!` + la ligne existe. | ADM-012 |
| `Controller/Public/IndexControllerTest` | `/` → `/en` sans Accept-Language ; avec Accept-Language fr/en → `/fr` / `/en` ; `/fr` et `/en` affichent le H1 « Conventionist » en anonyme et connecté. | PUB-001, PUB-002 |
| `Controller/Public/EventControllerTest` | Slug inconnu → 404 (les deux locales) ; `/evenement/tdc-2025` affiche 8 `.activity`, 4e titre "Visitor activity 04:00 - 05:00", 6e "Concert 03:00 - 07:00". | PUB-004, BR-018, BR-021 |
| `Controller/Public/ActivityAttendeeRegisterControllerTest` | Id inconnu → 404 ; activité non acceptée → redirection vers l'évènement + flash `danger` `event.error.cannot_register_to_activity` (2 tests identiques) ; visitor déjà inscrit → redirection + flash `already_registered_to_activity` ; GET anonyme → 200 ; le lien de connexion dans l'aide du champ e-mail → page de connexion ; s'y connecter redirige vers la page d'inscription (ash, admin, visitor) ; GET connecté 200 ; soumission connectée (nom, nombre 5) → redirection + flash de succès + participant enregistré avec ces valeurs ; soumission anonyme avec un e-mail inconnu → utilisateur créé automatiquement + participant ; soumission anonyme avec l'e-mail d'un utilisateur existant → participant rattaché à cet utilisateur ; soumission anonyme avec l'e-mail de visitor sur une activité où visitor est inscrit → 200 avec `.alert.alert-danger` = `already_registered_to_activity` traduit. | PUB-006, BR-019, BR-030, BR-031, AUTH-002 |
| `Controller/Public/SubmitActivityToSlotControllerTest` | Id inconnu → 404 ; créneau fermé → redirection + flash `danger` `cannot_submit_activity_to_slot` ; créneau avec une activité acceptée → idem ; visitor sélectionnant « Visitor activity » sur le créneau 28b98eb2 (déjà soumise) → 200 + alerte `already_submitted_activity` et champ e-mail prérempli avec l'e-mail de l'utilisateur ; anonyme avec un nouvel e-mail + une nouvelle activité sur ed52861f → redirection vers l'évènement, utilisateur créé (non confirmé, username = partie locale, locale = locale de la requête), activité créée avec l'utilisateur comme créateur, activité programmée soumise par l'utilisateur dans l'état `created`. | PUB-007, BR-017, BR-030, BR-033, BR-035 |
| `Controller/Public/AuthControllerTest` | Connexion admin/admin → redirection `/{locale}/admin` affichant l'en-tête « Conventionist » ; connexion avec `?target=/event/{slug}` → redirection vers la cible ; échec de connexion → redirection vers la connexion + `.alert.alert-danger` = "Invalid credentials." traduit ; déconnexion → redirection `/`, puis `/xx/admin` redirige vers la page de connexion de cette locale. | AUTH-001..AUTH-003, BR-028 |
| `Controller/Public/RegistrationControllerTest::testRegister` | Les deux locales : H1 de la page d'inscription = « register » traduit ; soumission → 302, exactement un nouvel utilisateur avec le username/l'e-mail donnés ; un e-mail mis en file d'attente pour cette adresse avec le texte localisé "Please confirm your e-mail address..." et un lien vers le chemin de vérification localisé ; ouvrir le lien affiche le formulaire de connexion ; soumettre les identifiants confirme l'e-mail. | AUTH-006..AUTH-008 |
| `Controller/Public/ResetPasswordControllerTest::testRequest` | Les deux locales : page de demande 200 ; soumettre l'e-mail d'admin reste sur l'URL de demande ; un e-mail à admin avec un texte localisé et un lien de réinitialisation localisé ; l'ouvrir redirige vers l'URL de réinitialisation sans jeton ; soumettre deux fois un mot de passe fort redirige vers `/{locale}` ; la connexion avec le nouveau mot de passe fonctionne. | AUTH-009..AUTH-011 |
| `Security/UserCheckerTest` | Utilisateur non confirmé → exception avec la clé `authentication.error.user_email_not_confirmed` ; confirmé → aucune exception ; fonctionnel : la connexion d'un nouvel utilisateur non confirmé → redirection `/login` avec l'alerte "Your e-mail address is not validated". | AUTH-004, BR-029 |
| `Mailer/RegistrationEmailVerifierTest` | Envoi : sujet = `registration.email.title`, expéditeur `"Conventionist" <sender>`, destinataire l'utilisateur ; confirmer un utilisateur inexistant lève `LogicException("Could not find user with id ...")` ; confirmer `unvalidated` avec une URL signée valide marque l'e-mail comme confirmé et fait passer ses 2 activités programmées `created` (377f90c8, f3aeb57e) en `pending_review`. | AUTH-007, AUTH-008, BR-012 |
| `Entity/EventTest::testGetScheduledActivityById` | Une activité programmée rattachée via lieu/étage/salle/stand/créneau est retrouvée par son id depuis l'évènement. | 1.3 Event |
| `Enum/ScheduleActivityStateTest` | Couleurs et classes CSS par état (tableau 1.3). | BR-015 |
| `Twig/ActivityExtensionTest` | `is_user_registered_to_activity` : vrai pour visitor sur f166e2cf (participant des fixtures) ; faux pour ash et admin sur chaque activité programmée. | PUB-004, BR-031 |
| `Twig/TypesExtensionTest` | Test Twig `numeric` (= `is_numeric` de PHP) : 1, "1", "0" vrai ; "0abc", "abc", [], objet faux. Simple helper de template de l'historique (affichage de l'équipement). | ADM-022 |
| `tests/http/edit_in_place.http` | Extrait HTTP manuel (édition en place EasyAdmin d'un champ de stand), pas un test automatisé. | — |
