# Conventionist — contrat d'API (v1)

Statut : **v1 — implémenté (mis à jour le 2026-12-26)**. Complète `docs/ARCHITECTURE.md` (§3.2 à §3.4),
`docs/FUNCTIONAL-SPECS.md` (FS) et `docs/SECURITY.md`. La source de vérité exécutable est le code de
`backend/src/ApiResource/**` et l'OpenAPI qui en est exporté ; ce document en est le tableau de
lecture. Toute modification d'un schéma ou d'une opération met à jour ce document (ARCHITECTURE
§6.2).

Les opérations de comptes, sessions, second facteur, invitations, instance et journaux sont listées
au §6, sans le détail de leurs schémas (voir l'OpenAPI).

## 1. Conventions

- **Déclaration** : une classe par ressource dans `backend/src/ApiResource/<Domaine>/`. La classe
  qui porte `#[ApiResource]` **est** la classe de sortie de ses opérations (une opération = une
  audience = une classe de sortie au schéma statique, SEC-05) ; une opération qui renvoie autre chose
  le dit par `output:`. Chaque opération d'écriture a un DTO d'entrée (`input:`), en
  `final readonly class` à constructeur promu.
- **Champs obligatoires** : un paramètre de constructeur non nullable et sans valeur par défaut est
  `required` dans l'OpenAPI (`App\Metadata\ConstructorRequiredPropertyMetadataFactory`). Un champ de
  sortie nullable est **omis** quand il est nul. Pas de `#[ApiProperty(required: true)]` à écrire.
- **`operationId`** : nom de la fonction du client généré ; unique, stable, en `camelCase`
  (`listEventSessions`, `placeProposal`). `tags` = domaine : orval range les fonctions par domaine.
- **Méthodes** : `GET` (lecture, jamais d'effet), `POST` (création → 201 ; opération métier → 200,
  ou 204 / 202 sans corps), `PUT` (remplacement par un DTO complet), `DELETE` (204). Pas de `PATCH`.
- **Identifiants** : UUID v7. La variable d'URI `{id}` désigne toujours l'objet sur lequel porte la
  règle d'accès (§2) ; les chemins sont donc à plat (`/sessions/{id}/cancel`, jamais
  `/events/{eventId}/sessions/{id}`). Un identifiant mal formé répond 404.
- **Instants** : ISO 8601 avec décalage ; stockés en `TIMESTAMP WITH TIME ZONE` (l'instant est
  conservé quel que soit le décalage reçu) ; rendus avec le décalage du fuseau de l'évènement
  (`timezone` est fourni par les ressources d'évènement). Les jours sont des chaînes `AAAA-MM-JJ`
  dans le fuseau de l'évènement, les heures de série des chaînes `HH:MM` locales.
- **Collections** : paginées (`page`, `itemsPerPage` : 30 par défaut, 100 au plus), sauf celles
  marquées « non paginé » (arbres, plannings d'un jour, légendes : bornées par nature ou par
  l'annexe A). Les filtres sont les paramètres de requête listés ; tout autre paramètre répond 400
  (`strictQueryParameterValidation`). Aucun tri n'est paramétrable en v1 : chaque collection a un
  ordre fixe, documenté par son résumé (chronologique, ou ordre d'agencement).
- **Aperçu** : les opérations à paramètre `dryRun=true` (`renumberMap`, `rescheduleEvent`,
  `createTimeSlotBatch`, `createVolunteerShiftBatch`) calculent et renvoient le résultat sans rien
  écrire (`applied: false`).
- **Verrou optimiste** : toute ressource modifiable expose `version` ; tout DTO de modification la
  renvoie (obligatoire). Version périmée → 409 `stale_object` avec la version courante (RT-04).
- **Entrées strictes** : champ inconnu → 400 `unknown_field` (`Strict::INPUT`) ; violations → 422
  avec chemin et code. Les contraintes de longueur sont celles de SECURITY annexe A (noms 120,
  textes 2 000, texte mis en forme 10 000, e-mail 254). Les noms refusent caractères de contrôle,
  caractères de direction et URL (`Rules::NAME_FORBIDDEN`).
- **Conflits métier** : 409 `application/problem+json` avec `code` (colonne « Conflits 409 » et
  §5) et des données (`has_dependents` : liste de ce qui bloque, bornée à ce que le demandeur peut
  lire, le reste compté — SEC-21).
- **Fichiers** : envoi en `multipart/form-data` (champ `file`) par `uploadVenueFile` /
  `uploadEventFile`, qui renvoient un `StoredFileInfo` ; l'identifiant est ensuite référencé par
  `imageId`, `coverId`, `logoId` (vérifié : même lieu ou même évènement, SEC-07). Lecture par
  `getFile` (flux image). PDF et CSV sont des flux binaires renvoyés par l'opération elle-même.
- **Cache hors ligne** : les opérations dont la sortie contient des coordonnées ou notes de tiers,
  et les exports, portent `X-Offline-Cache: deny` (`Strict::NO_OFFLINE_CACHE`, SEC-15). Les lectures
  par lien signé sont des `POST` (jeton dans le corps, SEC-13) : jamais mises en cache.
- **Nouvelle opération** : tant qu'elle est branchée sur `App\State\NotImplemented\*`, elle répond
  **501** en `problem+json`, et la matrice de droits ne l'exige pas encore. Aucune opération
  n'est dans ce cas aujourd'hui.

## 2. Règles d'accès

### 2.1 Convention

Chaque opération déclare `security: Access::<ATTRIBUT>` (`App\ApiResource\Common\Access`), soit
`is_granted('<ATTRIBUT>', request.attributes.get('id'))` : **le sujet passé au voter est
l'identifiant de la variable d'URI `{id}`**. Le voter (une classe par
domaine, dérivée d'`App\Security\Voter\ObjectVoter`) charge l'objet réel et remonte la
chaîne de propriété côté serveur (SEC-02) ; il accepte aussi l'entité déjà chargée, pour un appel
depuis un provider ou un processor. `Access::SUBJECTS` donne l'entité attendue pour chaque attribut.

- Les attributs sans sujet (`PUBLIC`, `USER`, `VENUE_CREATE`, `EVENT_CREATE`) ne reçoivent rien :
  la règle fine (lieu autorisé, collection filtrée sur le compte) est appliquée par le provider ou
  le processor.
- **403 ou 404** : toute opération à sujet porte `extraProperties: Deny::AS_NOT_FOUND` — un refus
  y répond **404**, que l'objet existe ou non (SEC-03 : l'existence d'un objet d'un lieu ou d'un
  évènement non géré est confidentielle). Les opérations sans sujet répondent 401 / 403.
- **Ré-authentification** (SEC-24) : les attributs marqués ci-dessous ajoutent
  `and is_granted('RECENT_AUTH')` ; le refus porte le code `reauthentication_required`.
- **Conditions d'état** (évènement publié, programme publié, séance visible, ouvertures, évènement
  archivé en lecture seule) : elles ne sont pas dans l'expression. Le voter ou le provider les
  applique : 404 pour une lecture publique (SEC-25), 409 avec code pour une écriture.
- **Mode démonstration** (DEMO-03) : les verrous propres aux comptes de démonstration sont posés
  par l'attribut `NOT_DEMO_LOCKED` (`AccountVoter`).
- **Audience** : `manager` (GL, GE, SA) est la seule audience dont les classes de sortie peuvent
  contenir `email`, `phone`, `internalNotes` (`Access::MANAGER`). Le test de contrat le vérifie sur
  l'OpenAPI, à toute profondeur. Hors de cette audience, seuls existent : `contactEmail` (e-mail de
  contact **public** d'un évènement), `ownEmail` / `ownPhone` (la personne elle-même, annexe B
  « soi »), et l'opération `getVolunteerContact` (RE sous les conditions de BENO-09, journalisée).

### 2.2 Attributs de voter

| Attribut | Sujet (`{id}`) | Audience | Accordé à |
|---|---|---|---|
| `PUBLIC` | — | public | Tout le monde, sans session (`PUBLIC_ACCESS`). Les conditions d'état (évènement publié, programme publié, séance visible : SEC-25) sont vérifiées par le provider, qui répond 404. |
| `USER` | — | account | Tout compte connecté à l'e-mail vérifié (`ROLE_USER`). La collection est filtrée à la source sur le compte (SEC-03). |
| `FILE_READ` | StoredFile | public | Fichier public (SEC-10 : logo d'instance, couverture d'un évènement publié, fond d'un plan publié affiché par un évènement publié) : tout le monde ; sinon les habilités de l'objet qui le référence. |
| `VENUE_CREATE` | — | manager | AD, SA (LIEU-02). |
| `VENUE_MANAGE` | Venue | manager | GL du lieu, SA. |
| `VENUE_DUPLICATE` | Venue | manager | Compte à la fois GL du lieu et AD ; SA (LIEU-08). |
| `VENUE_READ` | Venue | organizer | GL, organisateur autorisé du lieu, GE d'un évènement du lieu, SA — lecture bornée (SEC-21). |
| `VENUE_MANAGER_REMOVE` | VenueManager | manager | GL du lieu, SA ; ancienneté et dernier gestionnaire (ROL-04) vérifiés par le processor. **Ré-authentification** (`RECENT_AUTH`, SEC-24). |
| `VENUE_ORGANIZER_REMOVE` | VenueAuthorizedOrganizer | manager | GL du lieu, SA. |
| `LOCATION_MANAGE` | Location | manager | GL du lieu de l'emplacement, SA. |
| `MAP_MANAGE` | VenueMap | manager | GL du lieu du plan, SA. |
| `MAP_READ` | VenueMap | organizer | GL du lieu, SA ; si le plan est publié : organisateur autorisé et GE d'un évènement du lieu (SEC-21). |
| `MAP_ELEMENT_MANAGE` | MapElement | manager | GL du lieu du plan, SA. |
| `EVENT_CREATE` | — | manager | AD, SA. Le lieu cible est vérifié par le processor : l'auteur doit en être GL ou organisateur autorisé, ou SA ; sinon 404 (ROL-03, SEC-07). |
| `EVENT_MANAGE` | Event | manager | GE de l'évènement, SA — écriture ; refusée sur un évènement archivé (lecture seule, EVT-11), sauf `unarchiveEvent`. |
| `EVENT_READ` | Event | manager | GE de l'évènement, SA — lecture, y compris archivé. |
| `EVENT_ACCESS` | Event | account | Compte ayant un lien avec l'évènement : GE, RE, animateur d'une séance ou auteur d'une proposition, bénévole, inscrit ; SA. |
| `EVENT_MANAGER_REMOVE` | EventManager | manager | GE de l'évènement, SA ; ancienneté et dernier gestionnaire (ROL-04) vérifiés par le processor. **Ré-authentification** (`RECENT_AUTH`, SEC-24). |
| `EVENT_ANONYMIZE` | Event | manager | GE de l'évènement, SA ; évènement terminé (EVT-13). **Ré-authentification** (`RECENT_AUTH`, SEC-24). |
| `TIME_SLOT_MANAGE` | TimeSlot | manager | GE de l'évènement du créneau, SA. |
| `SESSION_MANAGE` | Session | manager | GE de l'évènement de la séance, SA. |
| `SESSION_HOST` | Session | host | Animateur validé de la séance (`SessionHost`), GE de son évènement, SA. |
| `SESSION_ATTENDEES_MANAGE` | Session | host | GE, SA ; animateur validé de la séance si le réglage « les animateurs gèrent les inscriptions » est actif (EVT-05, PROP-10). |
| `ORGANIZATION_ACTIVITY_MANAGE` | Activity | manager | GE de l'évènement propriétaire de l'activité de l'organisation, SA. |
| `EVENT_PROPOSE` | Event | account | Tout compte vérifié, sur un évènement publié (sinon 404) ; l'ouverture aux propositions et les plafonds sont vérifiés par le processor (PROP-04, SEC-25). |
| `ACTIVITY_HOST` | Activity | account | Animateur de l'activité (`ActivityHost`). |
| `ACTIVITY_HOST_REMOVE` | ActivityHost | account | Animateur de la même activité (y compris soi-même) ; le dernier animateur ne peut pas être retiré. |
| `ACTIVITY_UPDATE_DECIDE` | ActivityUpdateRequest | manager | GE de l'évènement de la demande, SA. |
| `PROPOSAL_OWN` | Proposal | account | Animateur de l'activité proposée. |
| `PROPOSAL_DECIDE` | Proposal | manager | GE de l'évènement de la proposition, SA. |
| `CANCELLATION_REQUEST_DECIDE` | SessionCancellationRequest | manager | GE de l'évènement de la séance, SA. |
| `REGISTRATION_OWN` | Registration | account | Compte titulaire de l'inscription, quel que soit l'état de l'évènement (SEC-25). |
| `REGISTRATION_MANAGE` | Registration | manager | GE de l'évènement de la séance, SA. |
| `ATTENDEE_MANAGE` | Registration | host | GE, SA ; animateur validé de la séance si le réglage EVT-05 est actif. |
| `REGISTRATION_BLOCK_MANAGE` | RegistrationBlock | manager | GE de l'évènement, SA. |
| `EVENT_VOLUNTEERS_READ` | Event | lead | GE de l'évènement, SA ; RE d'une équipe de l'évènement — la collection est alors restreinte à ce qu'il peut lire (son équipe pour postes, créneaux, souhaits ; bénévoles acceptés). |
| `VOLUNTEER_TEAM_MANAGE` | VolunteerTeam | manager | GE de l'évènement de l'équipe, SA. |
| `TEAM_LEAD_REMOVE` | TeamLead | manager | GE de l'évènement de l'équipe, SA. |
| `VOLUNTEER_POST_CREATE` | Event | lead | GE, SA ; RE seulement pour un poste de son équipe (vérifié par le processor, BENO-01). |
| `VOLUNTEER_POST_MANAGE` | VolunteerPost | lead | GE, SA ; RE de l'équipe du poste (sans pouvoir en changer l'équipe). |
| `VOLUNTEER_SHIFT_MANAGE` | VolunteerShift | lead | GE, SA ; RE de l'équipe du poste du créneau. |
| `VOLUNTEER_MANAGE` | Volunteer | manager | GE de l'évènement de la candidature, SA. |
| `VOLUNTEER_CONTACT_READ` | Volunteer | lead | GE, SA ; RE seulement si le bénévole a, sur un poste de son équipe, un souhait, une affectation en libre-service ou une affectation pointée (BENO-09) ; consultation journalisée. |
| `SHIFT_WISH_DECIDE` | ShiftWish | lead | GE, SA ; RE de l'équipe du poste du souhait. |
| `SHIFT_ASSIGNMENT_MANAGE` | ShiftAssignment | lead | GE, SA ; RE de l'équipe du poste de l'affectation. |
| `SHIFT_ASSIGNMENT_HOST_CHECK` | ShiftAssignment | host | Animateur validé de la séance liée au créneau, à ± 2 h du créneau (PROP-11) ; GE, RE de l'équipe, SA. |
| `VOLUNTEER_REQUEST_DECIDE` | VolunteerRequest | manager | GE de l'évènement de la séance, SA. |
| `VOLUNTEER_OWN` | Volunteer | account | Compte titulaire de la candidature, quel que soit l'état de l'évènement. |
| `SHIFT_WISH_OWN` | ShiftWish | account | Compte titulaire de la candidature du souhait. |
| `SHIFT_ASSIGNMENT_OWN` | ShiftAssignment | account | Compte titulaire de la candidature de l'affectation. |
| `BADGE_TYPE_MANAGE` | BadgeType | manager | GE de l'évènement du type de badge, SA. |
| `BADGE_ENTRY_MANAGE` | BadgeEntry | manager | GE de l'évènement de l'entrée, SA. |


## 3. Opérations

| Domaine | Opérations |
|---|---|
| Common | 3 |
| Venue | 40 |
| Event | 26 |
| Schedule | 28 |
| Activity | 10 |
| Proposal | 19 |
| Registration | 24 |
| Volunteer | 72 |
| Badge | 15 |
| Comptes, invitations, instance, journaux (§6) | 52 |
| **Total** | **289** |

`placeProposal` crée une séance par le service de placement du programme (copie figée, PROG-R6).
`listMySchedule` agrège inscriptions, séances animées et créneaux bénévoles.

Lectures réservées à un usage précis :

- `listMyEvents` ne rend que les évènements **gérés** ; un responsable d'équipe retrouve les siens
  par `listMyVolunteerTeams` (hors évènements archivés).
- `listVolunteerLocations` et `listVolunteerSessions` donnent à un responsable d'équipe de quoi
  situer un poste et lier un créneau à une séance : nom et horaires, sans animateur ni jauge ni
  inscrit ; une séance masquée ne lui est pas rendue.
- `activeManagerCount` (`VenueForManager`, `EventSummaryForManager`) n'est rempli qu'avec
  `all=true` (supervision du SA, INST-06).
- `acceptVolunteer` accepte un `message` facultatif, rendu dans `decisionMessage`. Il n'est joint à
  l'e-mail que si la fiche est rattachée à un compte (SEC-29).

### Common — Fichiers envoyés et types partagés

| operationId | Méthode | Chemin (`*` = paramètre obligatoire) | Accès | Entrée | Sortie | Conflits 409 | FS |
|---|---|---|---|---|---|---|---|
| `getFile` | GET | `/api/files/{id}` | `FILE_READ` | — | flux `image/jpeg / image/png / image/webp` | — | SEC-10, PLAN-02, EVT-04, HL-05 |
| `uploadVenueFile` | POST | `/api/venues/{id}/files` | `VENUE_MANAGE` | `multipart` (`file`) | `StoredFileInfo` | quota_exceeded | PLAN-02, SEC-10 |
| `uploadEventFile` | POST | `/api/events/{id}/files ?purpose*` | `EVENT_MANAGE` | `multipart` (`file`) | `StoredFileInfo` | quota_exceeded | EVT-04, BADGE-04, SEC-10 |

### Venue — Lieux, agencement et plans

| operationId | Méthode | Chemin (`*` = paramètre obligatoire) | Accès | Entrée | Sortie | Conflits 409 | FS |
|---|---|---|---|---|---|---|---|
| `listMyVenues` | GET | `/api/venues ?all` | `USER` | — | `VenueForManager`[] | — | LIEU-01, INST-06 |
| `createVenue` | POST | `/api/venues` | `VENUE_CREATE` | `CreateVenueInput` | `VenueForManager` | — | LIEU-02, ROL-02 |
| `getVenue` | GET | `/api/venues/{id}` | `VENUE_MANAGE` | — | `VenueForManager` | — | LIEU-03 |
| `updateVenue` | PUT | `/api/venues/{id}` | `VENUE_MANAGE` | `UpdateVenueInput` | `VenueForManager` | stale_object | LIEU-03 |
| `deleteVenue` | DELETE | `/api/venues/{id}` | `VENUE_MANAGE` | — | `VenueForManager` | has_dependents | LIEU-09, RT-03 |
| `duplicateVenue` | POST | `/api/venues/{id}/duplicate` | `VENUE_DUPLICATE` | `DuplicateInput` | `VenueForManager` | quota_exceeded | LIEU-08 |
| `listOrganizableVenues` | GET | `/api/organizable-venues` | `USER` | — | `VenueForOrganizer`[] | — | EVT-02, ROL-03, LIEU-11 |
| `getVenueOverview` | GET | `/api/venues/{id}/overview` | `VENUE_READ` | — | `VenueForOrganizer` | — | SEC-21, EVT-04 |
| `listVenueHostedEvents` | GET | `/api/venues/{id}/hosted-events` | `VENUE_MANAGE` | — | `HostedEvent`[] | — | LIEU-01, SEC-21 |
| `listVenueManagers` | GET | `/api/venues/{id}/managers` | `VENUE_MANAGE` | — | `VenueMember`[] | — | LIEU-07 |
| `removeVenueManager` | DELETE | `/api/venue-managers/{id}` | `VENUE_MANAGER_REMOVE` | — | `VenueMember` | last_manager, manager_too_recent | LIEU-07, ROL-04, SEC-24 |
| `listVenueAuthorizedOrganizers` | GET | `/api/venues/{id}/authorized-organizers` | `VENUE_MANAGE` | — | `VenueOrganizer`[] | — | LIEU-11 |
| `removeVenueAuthorizedOrganizer` | DELETE | `/api/venue-authorized-organizers/{id}` | `VENUE_ORGANIZER_REMOVE` | — | `VenueOrganizer` | — | LIEU-11 |
| `listVenueLocations` | GET | `/api/venues/{id}/locations` | `VENUE_READ` | — | `LocationNode`[] | — | LIEU-04, LIEU-05, SEC-21, HL-05 |
| `createLocation` | POST | `/api/venues/{id}/locations` | `VENUE_MANAGE` | `CreateLocationInput` | `LocationNode` | — | LIEU-04 |
| `updateLocation` | PUT | `/api/locations/{id}` | `LOCATION_MANAGE` | `UpdateLocationInput` | `LocationNode` | stale_object | LIEU-04, LIEU-05, PLAN-13 |
| `moveLocation` | POST | `/api/locations/{id}/move` | `LOCATION_MANAGE` | `MoveLocationInput` | `LocationNode` | slot_overlap, stale_object | LIEU-04, PROG-R2 |
| `deactivateLocation` | POST | `/api/locations/{id}/deactivate` | `LOCATION_MANAGE` | `VersionInput` | `LocationNode` | stale_object | LIEU-10 |
| `activateLocation` | POST | `/api/locations/{id}/activate` | `LOCATION_MANAGE` | `VersionInput` | `LocationNode` | stale_object | LIEU-10 |
| `deleteLocation` | DELETE | `/api/locations/{id}` | `LOCATION_MANAGE` | — | `LocationNode` | has_dependents | LIEU-06, RT-03, PLAN-13 |
| `listVenueMaps` | GET | `/api/venues/{id}/maps` | `VENUE_MANAGE` | — | `MapForManager`[] | — | PLAN-01 |
| `createMap` | POST | `/api/venues/{id}/maps` | `VENUE_MANAGE` | `CreateMapInput` | `MapForManager` | — | PLAN-01, PLAN-02, SEC-07 |
| `getMap` | GET | `/api/maps/{id}` | `MAP_MANAGE` | — | `MapForManager` | — | PLAN-03 |
| `updateMap` | PUT | `/api/maps/{id}` | `MAP_MANAGE` | `UpdateMapInput` | `MapForManager` | stale_object | PLAN-01, PLAN-13 |
| `moveMap` | POST | `/api/maps/{id}/move` | `MAP_MANAGE` | `MovePositionInput` | `MapForManager` | stale_object | PLAN-01 |
| `duplicateMap` | POST | `/api/maps/{id}/duplicate` | `MAP_MANAGE` | `DuplicateInput` | `MapForManager` | quota_exceeded | PLAN-01, SEC-10 |
| `publishMap` | POST | `/api/maps/{id}/publish` | `MAP_MANAGE` | `VersionInput` | `MapForManager` | stale_object | PLAN-11 |
| `unpublishMap` | POST | `/api/maps/{id}/unpublish` | `MAP_MANAGE` | `VersionInput` | `MapForManager` | has_dependents, stale_object | PLAN-11 |
| `deleteMap` | DELETE | `/api/maps/{id}` | `MAP_MANAGE` | — | `MapForManager` | has_dependents | PLAN-01, PLAN-11 |
| `listMapElements` | GET | `/api/maps/{id}/elements` | `MAP_MANAGE` | — | `MapElementForManager`[] | — | PLAN-03, PLAN-09 |
| `createMapElement` | POST | `/api/maps/{id}/elements` | `MAP_MANAGE` | `CreateMapElementInput` | `MapElementForManager` | element_limit, location_already_placed | PLAN-03, PLAN-06, SEC-07 |
| `updateMapElement` | PUT | `/api/map-elements/{id}` | `MAP_ELEMENT_MANAGE` | `UpdateMapElementInput` | `MapElementForManager` | stale_object | PLAN-04, PLAN-05 |
| `setMapElementNumber` | POST | `/api/map-elements/{id}/number` | `MAP_ELEMENT_MANAGE` | `SetMapElementNumberInput` | `MapElementForManager` | number_taken, stale_object | PLAN-08, SEC-14 |
| `removeMapElement` | DELETE | `/api/map-elements/{id}` | `MAP_ELEMENT_MANAGE` | — | `MapElementForManager` | — | PLAN-04 |
| `renumberMap` | POST | `/api/maps/{id}/renumber ?dryRun` | `MAP_MANAGE` | `VersionInput` | `MapRenumbering` | stale_object | PLAN-07, SEC-14 |
| `listMapLegend` | GET | `/api/maps/{id}/legend` | `MAP_READ` | — | `MapLegendEntry`[] | — | PLAN-09, PLAN-10 |
| `listVenuePublishedMaps` | GET | `/api/venues/{id}/published-maps` | `VENUE_READ` | — | `PublishedMapSummary`[] | — | EVT-07, PLAN-11, SEC-21 |
| `getMapView` | GET | `/api/maps/{id}/view` | `MAP_READ` | — | `MapView` | — | PLAN-10, SEC-21 |
| `listPublicEventMaps` | GET | `/api/public/events/{slug}/maps` | `PUBLIC` | — | `PublicMapSummary`[] | — | PUB-02, PLAN-11, PLAN-12, HL-05 |
| `getPublicEventMap` | GET | `/api/public/events/{slug}/maps/{mapId}` | `PUBLIC` | — | `PublicMap` | — | PLAN-09, PLAN-12, PUB-06, SEC-25 |

### Event — Évènements

| operationId | Méthode | Chemin (`*` = paramètre obligatoire) | Accès | Entrée | Sortie | Conflits 409 | FS |
|---|---|---|---|---|---|---|---|
| `listMyEvents` | GET | `/api/events ?scope all` | `USER` | — | `EventSummaryForManager`[] | — | EVT-01, INST-06 |
| `createEvent` | POST | `/api/events` | `EVENT_CREATE` | `CreateEventInput` | `EventForManager` | — | EVT-02, ROL-02, ROL-03, RT-01 |
| `getEvent` | GET | `/api/events/{id}` | `EVENT_READ` | — | `EventForManager` | — | EVT-04, EVT-05, EVT-11 |
| `updateEvent` | PUT | `/api/events/{id}` | `EVENT_MANAGE` | `UpdateEventInput` | `EventForManager` | slug_taken, stale_object | EVT-04, RT-02, SEC-07 |
| `updateEventSettings` | PUT | `/api/events/{id}/settings` | `EVENT_MANAGE` | `UpdateEventSettingsInput` | `EventForManager` | stale_object | EVT-05 |
| `changeEventVenue` | POST | `/api/events/{id}/change-venue` | `EVENT_MANAGE` | `ChangeEventVenueInput` | `EventForManager` | has_dependents, stale_object | EVT-09, ROL-03 |
| `publishEvent` | POST | `/api/events/{id}/publish` | `EVENT_MANAGE` | `VersionInput` | `EventForManager` | slug_taken, checklist_incomplete, stale_object | EVT-06, SEC-25 |
| `unpublishEvent` | POST | `/api/events/{id}/unpublish` | `EVENT_MANAGE` | `ConfirmVersionInput` | `EventForManager` | confirmation_required, stale_object | EVT-06 |
| `publishEventSchedule` | POST | `/api/events/{id}/publish-schedule` | `EVENT_MANAGE` | `VersionInput` | `EventForManager` | checklist_incomplete, stale_object | EVT-14 |
| `unpublishEventSchedule` | POST | `/api/events/{id}/unpublish-schedule` | `EVENT_MANAGE` | `ConfirmVersionInput` | `EventForManager` | confirmation_required, stale_object | EVT-14 |
| `archiveEvent` | POST | `/api/events/{id}/archive` | `EVENT_MANAGE` | `VersionInput` | `EventForManager` | stale_object | EVT-11 |
| `unarchiveEvent` | POST | `/api/events/{id}/unarchive` | `EVENT_READ` | `VersionInput` | `EventForManager` | stale_object | EVT-11 |
| `anonymizeEvent` | POST | `/api/events/{id}/anonymize` | `EVENT_ANONYMIZE` | `ConfirmVersionInput` | `EventForManager` | event_not_finished, confirmation_required | EVT-13, SEC-24 |
| `deleteEvent` | DELETE | `/api/events/{id}` | `EVENT_MANAGE` | — | `EventForManager` | has_dependents | EVT-11, RT-03 |
| `rescheduleEvent` | POST | `/api/events/{id}/reschedule ?dryRun` | `EVENT_MANAGE` | `RescheduleEventInput` | `EventReschedule` | slots_out_of_range, timezone_locked, stale_object | EVT-09, EVT-04, RT-01 |
| `getEventPublicationChecklist` | GET | `/api/events/{id}/publication-checklist` | `EVENT_READ` | — | `PublicationChecklist` | — | EVT-06, EVT-14 |
| `getEventDashboard` | GET | `/api/events/{id}/dashboard` | `EVENT_READ` | — | `EventDashboard` | — | EVT-03 |
| `listEventAlerts` | GET | `/api/events/{id}/alerts` | `EVENT_READ` | — | `EventAlert`[] | — | EVT-10 |
| `getEventDisplayedMaps` | GET | `/api/events/{id}/displayed-maps` | `EVENT_READ` | — | `EventDisplayedMaps` | — | EVT-07 |
| `setEventDisplayedMaps` | PUT | `/api/events/{id}/displayed-maps` | `EVENT_MANAGE` | `SetEventDisplayedMapsInput` | `EventDisplayedMaps` | stale_object | EVT-07, PLAN-11, SEC-07 |
| `listEventManagers` | GET | `/api/events/{id}/managers` | `EVENT_READ` | — | `EventMember`[] | — | EVT-08 |
| `removeEventManager` | DELETE | `/api/event-managers/{id}` | `EVENT_MANAGER_REMOVE` | — | `EventMember` | last_manager, manager_too_recent | EVT-08, ROL-04, SEC-24 |
| `getEventContext` | GET | `/api/events/{id}/context` | `EVENT_ACCESS` | — | `EventContext` | — | CPT-07, CPT-09, EVT-11, SEC-25 |
| `listPublicEvents` | GET | `/api/public/events ?period` | `PUBLIC` | — | `PublicEventSummary`[] | — | PUB-01 |
| `getPublicEvent` | GET | `/api/public/events/{slug}` | `PUBLIC` | — | `PublicEvent` | — | PUB-02, EVT-14, SEC-25, HL-05 |
| `getEventPreview` | GET | `/api/events/{id}/preview` | `EVENT_READ` | — | `PublicEvent` | — | EVT-06 |

### Schedule — Programme : créneaux et séances

| operationId | Méthode | Chemin (`*` = paramètre obligatoire) | Accès | Entrée | Sortie | Conflits 409 | FS |
|---|---|---|---|---|---|---|---|
| `listEventTimeSlots` | GET | `/api/events/{id}/time-slots ?day* locationId state` | `EVENT_READ` | — | `TimeSlotForManager`[] | — | PROG-01, PROP-07, HL-05 |
| `getTimeSlot` | GET | `/api/time-slots/{id}` | `TIME_SLOT_MANAGE` | — | `TimeSlotForManager` | — | PROG-02, PROG-04 |
| `createTimeSlot` | POST | `/api/events/{id}/time-slots` | `EVENT_MANAGE` | `CreateTimeSlotInput` | `TimeSlotForManager` | slot_overlap | PROG-02, PROG-R1, PROG-R2, PROG-R3, SEC-07, SEC-14 |
| `updateTimeSlot` | PUT | `/api/time-slots/{id}` | `TIME_SLOT_MANAGE` | `UpdateTimeSlotInput` | `TimeSlotForManager` | slot_overlap, assignment_overlap, session_started, stale_object | PROG-04, PROG-08 |
| `deleteTimeSlot` | DELETE | `/api/time-slots/{id}` | `TIME_SLOT_MANAGE` | — | `TimeSlotForManager` | slot_filled | PROG-10 |
| `createTimeSlotBatch` | POST | `/api/events/{id}/time-slots/batch ?dryRun` | `EVENT_MANAGE` | `CreateTimeSlotBatchInput` | `TimeSlotBatch` | — | PROG-03 |
| `listEventSessions` | GET | `/api/events/{id}/sessions ?day status locationId search` | `EVENT_READ` | — | `SessionForManager`[] | — | PROG-01, PROG-06, PROG-11, INS-08, HL-05 |
| `getSession` | GET | `/api/sessions/{id}` | `SESSION_MANAGE` | — | `SessionForManager` | — | PROG-06 |
| `createOrganizationSession` | POST | `/api/time-slots/{id}/organization-session` | `TIME_SLOT_MANAGE` | `CreateOrganizationSessionInput` | `SessionForManager` | slot_filled | PROG-05, PROG-R6 |
| `placeOrganizationActivity` | POST | `/api/time-slots/{id}/place-organization-activity` | `TIME_SLOT_MANAGE` | `PlaceOrganizationActivityInput` | `SessionForManager` | slot_filled | PROG-05, SEC-07 |
| `updateSessionSettings` | PUT | `/api/sessions/{id}/settings` | `SESSION_MANAGE` | `UpdateSessionSettingsInput` | `SessionForManager` | capacity_below_taken, confirmation_required, stale_object | PROG-06, PROG-07 |
| `moveSession` | POST | `/api/sessions/{id}/move` | `SESSION_MANAGE` | `MoveSessionInput` | `SessionForManager` | slot_filled, session_started, assignment_overlap, stale_object | PROG-08, PROG-R5, NOTIF-04 |
| `cancelSession` | POST | `/api/sessions/{id}/cancel` | `SESSION_MANAGE` | `CancelSessionInput` | `SessionForManager` | session_started, stale_object | PROG-09, NOTIF-04, BENO-R2 |
| `openSessionRegistrations` | POST | `/api/sessions/{id}/open-registrations` | `SESSION_ATTENDEES_MANAGE` | `VersionInput` | `SessionForHost` | stale_object | PROG-06, PROP-10, SEC-05 |
| `closeSessionRegistrations` | POST | `/api/sessions/{id}/close-registrations` | `SESSION_ATTENDEES_MANAGE` | `VersionInput` | `SessionForHost` | stale_object | PROG-06, PROP-10, SEC-05 |
| `exportEventSchedule` | GET | `/api/events/{id}/exports/schedule ?day locationId` | `EVENT_READ` | — | flux `text/csv` | — | PROG-11, SEC-08 |
| `openRegistrationsForSessions` | POST | `/api/events/{id}/sessions/open-registrations` | `EVENT_MANAGE` | `SessionSelectionInput` | `SessionBulkResult` | — | PROG-06 |
| `getSessionChangeImpact` | GET | `/api/sessions/{id}/impact` | `SESSION_MANAGE` | — | `SessionChangeImpact` | — | PROG-04, PROG-08, PROG-09 |
| `listOrganizationActivities` | GET | `/api/events/{id}/organization-activities` | `EVENT_READ` | — | `OrganizationActivity`[] | — | PROG-05 |
| `updateOrganizationActivity` | PUT | `/api/organization-activities/{id}` | `ORGANIZATION_ACTIVITY_MANAGE` | `UpdateOrganizationActivityInput` | `OrganizationActivity` | stale_object | PROG-05 |
| `deleteOrganizationActivity` | DELETE | `/api/organization-activities/{id}` | `ORGANIZATION_ACTIVITY_MANAGE` | — | `OrganizationActivity` | has_dependents | PROG-05, RT-03 |
| `listPublicEventSessions` | GET | `/api/public/events/{slug}/sessions ?day* type locationId available search` | `PUBLIC` | — | `PublicSession`[] | — | PUB-03, PUB-04, PUB-07, EVT-14, SEC-25, HL-05 |
| `listPublicLocationSessions` | GET | `/api/public/events/{slug}/locations/{locationId}/sessions` | `PUBLIC` | — | `PublicSession`[] | — | PUB-05, PLAN-12, PROG-R2 |
| `getPublicSession` | GET | `/api/public/sessions/{id}` | `PUBLIC` | — | `PublicSession` | — | PUB-06, INS-01, INS-02, SEC-25, HL-05 |
| `listPublicEventLocations` | GET | `/api/public/events/{slug}/locations` | `PUBLIC` | — | `PublicLocation`[] | — | PUB-04, PUB-05 |
| `listMySchedule` | GET | `/api/me/schedule ?eventId` | `USER` | — | `MyScheduleItem`[] | — | PUB-08, HL-05 |
| `listMySessions` | GET | `/api/me/sessions ?eventId` | `USER` | — | `SessionForHost`[] | — | PROP-01, PROP-09, HL-05 |
| `getSessionForHost` | GET | `/api/sessions/{id}/host-view` | `SESSION_HOST` | — | `SessionForHost` | — | PROP-09 |

### Activity — Activités de l'animateur

| operationId | Méthode | Chemin (`*` = paramètre obligatoire) | Accès | Entrée | Sortie | Conflits 409 | FS |
|---|---|---|---|---|---|---|---|
| `removeActivityHost` | DELETE | `/api/activity-hosts/{id}` | `ACTIVITY_HOST_REMOVE` | — | `ActivityHostName` | last_host | PROP-03, SEC-14 |
| `listMyActivities` | GET | `/api/me/activities` | `USER` | — | `MyActivity`[] | — | PROP-01 |
| `createActivity` | POST | `/api/activities` | `USER` | `ActivityInput` | `MyActivity` | activity_limit | PROP-02, RT-02 |
| `getActivity` | GET | `/api/activities/{id}` | `ACTIVITY_HOST` | — | `MyActivity` | — | PROP-01, PROP-02 |
| `updateActivity` | PUT | `/api/activities/{id}` | `ACTIVITY_HOST` | `UpdateActivityInput` | `MyActivity` | stale_object | PROP-02, PROP-14 |
| `deleteActivity` | DELETE | `/api/activities/{id}` | `ACTIVITY_HOST` | — | `MyActivity` | has_dependents | PROP-12, RT-03 |
| `listMyActivityUpdateRequests` | GET | `/api/activities/{id}/update-requests` | `ACTIVITY_HOST` | — | `MyActivityUpdateRequest`[] | — | PROP-14 |
| `listActivityUpdateRequests` | GET | `/api/events/{id}/activity-update-requests ?status` | `EVENT_READ` | — | `ActivityUpdateRequestForManager`[] | — | PROP-14, EVT-03 |
| `acceptActivityUpdate` | POST | `/api/activity-update-requests/{id}/accept` | `ACTIVITY_UPDATE_DECIDE` | — | `ActivityUpdateRequestForManager` | invalid_state | PROP-14, NOTIF-09 |
| `declineActivityUpdate` | POST | `/api/activity-update-requests/{id}/decline` | `ACTIVITY_UPDATE_DECIDE` | `MessageInput` | `ActivityUpdateRequestForManager` | invalid_state | PROP-14, NOTIF-09 |

### Proposal — Propositions et demandes d'annulation

| operationId | Méthode | Chemin (`*` = paramètre obligatoire) | Accès | Entrée | Sortie | Conflits 409 | FS |
|---|---|---|---|---|---|---|---|
| `listMyProposals` | GET | `/api/me/proposals ?eventId` | `USER` | — | `MyProposal`[] | — | PROP-01, PROP-05, CPT-07 |
| `getMyProposal` | GET | `/api/me/proposals/{id}` | `PROPOSAL_OWN` | — | `MyProposal` | — | PROP-05 |
| `submitProposal` | POST | `/api/events/{id}/proposals` | `EVENT_PROPOSE` | `SubmitProposalInput` | `MyProposal` | proposals_closed, proposal_exists, proposal_limit, activity_limit | PROP-04, PROP-08, SEC-25, NOTIF-06 |
| `updateMyProposal` | PUT | `/api/me/proposals/{id}` | `PROPOSAL_OWN` | `UpdateProposalInput` | `MyProposal` | invalid_state, stale_object | PROP-06 |
| `withdrawMyProposal` | POST | `/api/me/proposals/{id}/withdraw` | `PROPOSAL_OWN` | `VersionInput` | `MyProposal` | invalid_state, stale_object | PROP-06, NOTIF-06 |
| `listProposableSlots` | GET | `/api/events/{id}/proposable-slots` | `EVENT_PROPOSE` | — | `ProposableSlot`[] | — | PROP-04, PROG-02 |
| `listProposableLocations` | GET | `/api/events/{id}/proposable-locations` | `EVENT_PROPOSE` | — | `ProposableLocation`[] | — | PROP-04, SEC-25 |
| `listPublicProposableSlots` | GET | `/api/public/events/{slug}/proposable-slots` | `PUBLIC` | — | `ProposableSlot`[] | — | PROP-04, SEC-25 |
| `listEventProposals` | GET | `/api/events/{id}/proposals ?status search` | `EVENT_READ` | — | `ProposalForManager`[] | — | PROP-07 |
| `getProposal` | GET | `/api/proposals/{id}` | `PROPOSAL_DECIDE` | — | `ProposalForManager` | — | PROP-07 |
| `shortlistProposal` | POST | `/api/proposals/{id}/shortlist` | `PROPOSAL_DECIDE` | `MessageVersionInput` | `ProposalForManager` | invalid_state, stale_object | PROP-07, NOTIF-03 |
| `declineProposal` | POST | `/api/proposals/{id}/decline` | `PROPOSAL_DECIDE` | `MessageVersionInput` | `ProposalForManager` | invalid_state, stale_object | PROP-07, NOTIF-03 |
| `reopenProposal` | POST | `/api/proposals/{id}/reopen` | `PROPOSAL_DECIDE` | `VersionInput` | `ProposalForManager` | invalid_state, stale_object | PROP-07 |
| `placeProposal` | POST | `/api/proposals/{id}/place` | `PROPOSAL_DECIDE` | `PlaceProposalInput` | `SessionForManager` | slot_filled, slot_overlap, invalid_state, stale_object | PROP-07, PROG-05, PROG-R6, PROP-14, SEC-07, NOTIF-03 |
| `listMySessionCancellationRequests` | GET | `/api/sessions/{id}/cancellation-requests` | `SESSION_HOST` | — | `MySessionCancellationRequest`[] | — | PROP-13 |
| `requestSessionCancellation` | POST | `/api/sessions/{id}/cancellation-requests` | `SESSION_HOST` | `ReasonInput` | `MySessionCancellationRequest` | request_exists, session_started | PROP-13, PROP-06, NOTIF-06 |
| `listSessionCancellationRequests` | GET | `/api/events/{id}/session-cancellation-requests ?status` | `EVENT_READ` | — | `SessionCancellationRequestForManager`[] | — | PROP-13, EVT-03 |
| `acceptSessionCancellation` | POST | `/api/session-cancellation-requests/{id}/accept` | `CANCELLATION_REQUEST_DECIDE` | `AcceptSessionCancellationInput` | `SessionCancellationRequestForManager` | invalid_state, session_started | PROP-13, PROG-09, NOTIF-09 |
| `declineSessionCancellation` | POST | `/api/session-cancellation-requests/{id}/decline` | `CANCELLATION_REQUEST_DECIDE` | `MessageInput` | `SessionCancellationRequestForManager` | invalid_state | PROP-13, NOTIF-09 |

### Registration — Inscriptions du public

| operationId | Méthode | Chemin (`*` = paramètre obligatoire) | Accès | Entrée | Sortie | Conflits 409 | FS |
|---|---|---|---|---|---|---|---|
| `registerToSession` | POST | `/api/public/sessions/{id}/registrations` | `PUBLIC` | `RegisterToSessionInput` | `RegistrationReceipt` | session_full, pending_limit, person_limit, already_registered, registration_blocked | INS-01, INS-02, INS-03, INS-04, INS-11, CPT-08, SEC-09, SEC-14, SEC-25, NOTIF-02 |
| `viewRegistrationByLink` | POST | `/api/public/registration-links/view` | `PUBLIC` | `TokenInput` | `RegistrationByLink` | — | INS-03, INS-07, SEC-13, SEC-17 |
| `confirmRegistrationByLink` | POST | `/api/public/registration-links/confirm` | `PUBLIC` | `TokenInput` | `RegistrationByLink` | person_limit, already_registered, registration_blocked, invalid_state, session_full | INS-03, CPT-08, SEC-14, SEC-17 |
| `updateRegistrationByLink` | POST | `/api/public/registration-links/update` | `PUBLIC` | `UpdateRegistrationByLinkInput` | `RegistrationByLink` | session_full, session_started | INS-07, SEC-17 |
| `cancelRegistrationByLink` | POST | `/api/public/registration-links/cancel` | `PUBLIC` | `TokenInput` | `RegistrationByLink` | session_started | INS-07, SEC-17 |
| `recoverRegistrationLinks` | POST | `/api/public/registration-links/recover` | `PUBLIC` | `RecoverLinksInput` | `Acknowledgement` | — | INS-10, INS-04, SEC-29 |
| `listMyRegistrations` | GET | `/api/me/registrations ?eventId period` | `USER` | — | `MyRegistration`[] | — | INS-06, CPT-07, EVT-11, HL-05 |
| `getMyRegistration` | GET | `/api/me/registrations/{id}` | `REGISTRATION_OWN` | — | `MyRegistration` | — | INS-06 |
| `updateMyRegistration` | PUT | `/api/me/registrations/{id}` | `REGISTRATION_OWN` | `UpdateMyRegistrationInput` | `MyRegistration` | session_full, session_started, stale_object | INS-07, SEC-14 |
| `cancelMyRegistration` | POST | `/api/me/registrations/{id}/cancel` | `REGISTRATION_OWN` | `VersionInput` | `MyRegistration` | session_started, stale_object | INS-07 |
| `listSessionAttendees` | GET | `/api/sessions/{id}/attendees ?status` | `SESSION_HOST` | — | `AttendeeForHost`[] | — | PROP-10 |
| `addAttendeeOnSite` | POST | `/api/sessions/{id}/attendees` | `SESSION_ATTENDEES_MANAGE` | `AddAttendeeInput` | `AttendeeForHost` | session_full | PROP-10, SEC-14 |
| `cancelAttendee` | POST | `/api/attendees/{id}/cancel` | `ATTENDEE_MANAGE` | `ReasonInput` | `AttendeeForHost` | — | PROP-10, NOTIF-09 |
| `checkInAttendee` | POST | `/api/attendees/{id}/check-in` | `ATTENDEE_MANAGE` | `AttendanceInput` | `AttendeeForHost` | — | PROP-10 |
| `listEventRegistrations` | GET | `/api/events/{id}/registrations ?sessionId status search` | `EVENT_READ` | — | `RegistrationForManager`[] | — | INS-08, PROG-11 |
| `addRegistrationManually` | POST | `/api/sessions/{id}/registrations` | `SESSION_MANAGE` | `AddRegistrationManuallyInput` | `RegistrationForManager` | session_full | INS-08, SEC-22 |
| `cancelRegistration` | POST | `/api/registrations/{id}/cancel` | `REGISTRATION_MANAGE` | `ReasonInput` | `RegistrationForManager` | — | INS-08, NOTIF-09 |
| `checkInRegistration` | POST | `/api/registrations/{id}/check-in` | `REGISTRATION_MANAGE` | `AttendanceInput` | `RegistrationForManager` | — | INS-08 |
| `exportEventRegistrations` | GET | `/api/events/{id}/exports/registrations ?sessionId` | `EVENT_READ` | — | flux `text/csv` | — | INS-08, SEC-08, SEC-12 |
| `listEventRegistrants` | GET | `/api/events/{id}/registrants ?search` | `EVENT_READ` | — | `RegistrantForManager`[] | — | INS-12 |
| `cancelRegistrantRegistrations` | POST | `/api/events/{id}/registrants/cancel-all` | `EVENT_MANAGE` | `RegistrantSelectionInput` | `RegistrationBulkResult` | — | INS-12, NOTIF-09 |
| `listRegistrationBlocks` | GET | `/api/events/{id}/registration-blocks` | `EVENT_READ` | — | `RegistrationBlockForManager`[] | — | INS-12 |
| `createRegistrationBlock` | POST | `/api/events/{id}/registration-blocks` | `EVENT_MANAGE` | `RegistrantSelectionInput` | `RegistrationBlockForManager` | block_exists | INS-12 |
| `deleteRegistrationBlock` | DELETE | `/api/registration-blocks/{id}` | `REGISTRATION_BLOCK_MANAGE` | — | `RegistrationBlockForManager` | — | INS-12 |

### Volunteer — Bénévolat

| operationId | Méthode | Chemin (`*` = paramètre obligatoire) | Accès | Entrée | Sortie | Conflits 409 | FS |
|---|---|---|---|---|---|---|---|
| `removeTeamLead` | DELETE | `/api/team-leads/{id}` | `TEAM_LEAD_REMOVE` | — | `TeamLeadName` | — | BENO-01, ROL-04 |
| `listVolunteerTeams` | GET | `/api/events/{id}/volunteer-teams` | `EVENT_VOLUNTEERS_READ` | — | `VolunteerTeamView`[] | — | BENO-01 |
| `listMyVolunteerTeams` | GET | `/api/me/volunteer-teams` | `USER` | — | `MyVolunteerTeam`[] | — | ROL-04, BENO-01, CPT-07 |
| `createVolunteerTeam` | POST | `/api/events/{id}/volunteer-teams` | `EVENT_MANAGE` | `VolunteerTeamInput` | `VolunteerTeamView` | — | BENO-01 |
| `updateVolunteerTeam` | PUT | `/api/volunteer-teams/{id}` | `VOLUNTEER_TEAM_MANAGE` | `UpdateVolunteerTeamInput` | `VolunteerTeamView` | stale_object | BENO-01 |
| `deleteVolunteerTeam` | DELETE | `/api/volunteer-teams/{id}` | `VOLUNTEER_TEAM_MANAGE` | — | `VolunteerTeamView` | has_dependents | BENO-01, RT-03 |
| `listVolunteerPosts` | GET | `/api/events/{id}/volunteer-posts ?teamId` | `EVENT_VOLUNTEERS_READ` | — | `VolunteerPostView`[] | — | BENO-01, BENO-R1, BENO-R4 |
| `listVolunteerLocations` | GET | `/api/events/{id}/volunteer-locations` | `EVENT_VOLUNTEERS_READ` | — | `VolunteerLocationOption`[] | — | BENO-01 |
| `createVolunteerPost` | POST | `/api/events/{id}/volunteer-posts` | `VOLUNTEER_POST_CREATE` | `VolunteerPostInput` | `VolunteerPostView` | — | BENO-01, SEC-07 |
| `updateVolunteerPost` | PUT | `/api/volunteer-posts/{id}` | `VOLUNTEER_POST_MANAGE` | `UpdateVolunteerPostInput` | `VolunteerPostView` | stale_object | BENO-01, SEC-07 |
| `moveVolunteerPost` | POST | `/api/volunteer-posts/{id}/move` | `VOLUNTEER_POST_MANAGE` | `MovePositionInput` | `VolunteerPostView` | stale_object | BENO-01 |
| `deleteVolunteerPost` | DELETE | `/api/volunteer-posts/{id}` | `VOLUNTEER_POST_MANAGE` | — | `VolunteerPostView` | has_dependents | BENO-01, RT-03 |
| `listVolunteerShifts` | GET | `/api/events/{id}/volunteer-shifts ?day teamId postId sessionId` | `EVENT_VOLUNTEERS_READ` | — | `VolunteerShiftView`[] | — | BENO-02, BENO-10, HL-05 |
| `getVolunteerShift` | GET | `/api/volunteer-shifts/{id}` | `VOLUNTEER_SHIFT_MANAGE` | — | `VolunteerShiftView` | — | BENO-02 |
| `listVolunteerSessions` | GET | `/api/events/{id}/volunteer-sessions` | `EVENT_VOLUNTEERS_READ` | — | `VolunteerSessionOption`[] | — | BENO-02, BENO-03 |
| `createVolunteerShift` | POST | `/api/volunteer-posts/{id}/shifts` | `VOLUNTEER_POST_MANAGE` | `VolunteerShiftInput` | `VolunteerShiftView` | — | BENO-02, BENO-R2, BENO-R3 |
| `createVolunteerShiftFromSession` | POST | `/api/volunteer-posts/{id}/shifts/from-session` | `VOLUNTEER_POST_MANAGE` | `VolunteerShiftFromSessionInput` | `VolunteerShiftView` | — | BENO-03, SEC-07 |
| `updateVolunteerShift` | PUT | `/api/volunteer-shifts/{id}` | `VOLUNTEER_SHIFT_MANAGE` | `UpdateVolunteerShiftInput` | `VolunteerShiftView` | assignment_overlap, capacity_below_assigned, stale_object | BENO-02, BENO-06, NOTIF-05 |
| `duplicateVolunteerShift` | POST | `/api/volunteer-shifts/{id}/duplicate` | `VOLUNTEER_SHIFT_MANAGE` | `DuplicateVolunteerShiftInput` | `VolunteerShiftView` | — | BENO-02 |
| `deleteVolunteerShift` | DELETE | `/api/volunteer-shifts/{id}` | `VOLUNTEER_SHIFT_MANAGE` | — | `VolunteerShiftView` | has_dependents | BENO-02, BENO-R5, RT-03 |
| `exportVolunteerPlanning` | GET | `/api/events/{id}/exports/volunteer-planning ?groupBy*` | `EVENT_MANAGE` | — | flux `text/csv` | — | BENO-12, SEC-08, SEC-12 |
| `createVolunteerShiftBatch` | POST | `/api/volunteer-posts/{id}/shifts/batch ?dryRun` | `VOLUNTEER_POST_MANAGE` | `VolunteerShiftBatchInput` | `VolunteerShiftBatch` | — | BENO-02 |
| `getVolunteerCoverage` | GET | `/api/events/{id}/volunteer-coverage ?team day` | `EVENT_VOLUNTEERS_READ` | — | `VolunteerCoverage` | — | BENO-04, EVT-03 |
| `listEventVolunteers` | GET | `/api/events/{id}/volunteers ?status teamId postId unassigned search` | `EVENT_READ` | — | `VolunteerForManager`[] | — | BENO-05, BENO-09 |
| `getVolunteer` | GET | `/api/volunteers/{id}` | `VOLUNTEER_MANAGE` | — | `VolunteerForManager` | — | BENO-09 |
| `addVolunteerManually` | POST | `/api/events/{id}/volunteers` | `EVENT_MANAGE` | `AddVolunteerManuallyInput` | `VolunteerForManager` | — | BENO-08, SEC-22, NOTIF-09 |
| `updateVolunteer` | PUT | `/api/volunteers/{id}` | `VOLUNTEER_MANAGE` | `UpdateVolunteerInput` | `VolunteerForManager` | stale_object | BENO-09 |
| `acceptVolunteer` | POST | `/api/volunteers/{id}/accept` | `VOLUNTEER_MANAGE` | `MessageVersionInput` | `VolunteerForManager` | invalid_state, stale_object | BENO-05, NOTIF-05 |
| `declineVolunteer` | POST | `/api/volunteers/{id}/decline` | `VOLUNTEER_MANAGE` | `VolunteerDecisionInput` | `VolunteerForManager` | confirmation_required, invalid_state, stale_object | BENO-05, NOTIF-05 |
| `resetVolunteer` | POST | `/api/volunteers/{id}/reset` | `VOLUNTEER_MANAGE` | `VolunteerDecisionInput` | `VolunteerForManager` | confirmation_required, invalid_state, stale_object | BENO-05, NOTIF-05 |
| `deleteVolunteer` | DELETE | `/api/volunteers/{id}` | `VOLUNTEER_MANAGE` | — | `VolunteerForManager` | has_dependents | BENO-08, RT-03 |
| `exportEventVolunteers` | GET | `/api/events/{id}/exports/volunteers` | `EVENT_MANAGE` | — | flux `text/csv` | — | BENO-12, SEC-08, SEC-12 |
| `listAcceptedVolunteers` | GET | `/api/events/{id}/accepted-volunteers ?search postId` | `EVENT_VOLUNTEERS_READ` | — | `VolunteerForLead`[] | — | BENO-09, BENO-07 |
| `getVolunteerContact` | GET | `/api/volunteers/{id}/contact` | `VOLUNTEER_CONTACT_READ` | — | `VolunteerContact` | — | BENO-09, EVT-15, SEC-12 |
| `listShiftWishes` | GET | `/api/events/{id}/shift-wishes ?status postId volunteerId` | `EVENT_VOLUNTEERS_READ` | — | `ShiftWishView`[] | — | BENO-06 |
| `acceptShiftWish` | POST | `/api/shift-wishes/{id}/accept` | `SHIFT_WISH_DECIDE` | `AcceptShiftWishInput` | `ShiftAssignmentView` | volunteer_not_accepted, assignment_overlap, shift_full, outside_availability, invalid_state | BENO-06, BENO-07, BEN-09, SEC-14, NOTIF-05 |
| `declineShiftWish` | POST | `/api/shift-wishes/{id}/decline` | `SHIFT_WISH_DECIDE` | `MessageInput` | `ShiftWishView` | invalid_state | BENO-06, NOTIF-05 |
| `listShiftAssignments` | GET | `/api/events/{id}/shift-assignments ?day teamId postId shiftId volunteerId current` | `EVENT_VOLUNTEERS_READ` | — | `ShiftAssignmentView`[] | — | BENO-02, BENO-10, BENO-12, HL-05 |
| `assignVolunteer` | POST | `/api/volunteer-shifts/{id}/assignments` | `VOLUNTEER_SHIFT_MANAGE` | `AssignVolunteerInput` | `ShiftAssignmentView` | volunteer_not_accepted, assignment_overlap, shift_full, outside_availability | BENO-07, SEC-14, NOTIF-05 |
| `removeShiftAssignment` | POST | `/api/shift-assignments/{id}/remove` | `SHIFT_ASSIGNMENT_MANAGE` | `VersionInput` | `ShiftAssignmentView` | invalid_state, stale_object | BENO-07, BENO-R5, NOTIF-05 |
| `checkInShiftAssignment` | POST | `/api/shift-assignments/{id}/check-in` | `SHIFT_ASSIGNMENT_MANAGE` | `ShiftCheckInput` | `ShiftAssignmentView` | invalid_state | BENO-10 |
| `checkOutShiftAssignment` | POST | `/api/shift-assignments/{id}/check-out` | `SHIFT_ASSIGNMENT_MANAGE` | `ShiftCheckInput` | `ShiftAssignmentView` | invalid_state | BENO-10 |
| `markShiftAssignmentAbsent` | POST | `/api/shift-assignments/{id}/mark-absent` | `SHIFT_ASSIGNMENT_MANAGE` | — | `ShiftAssignmentView` | invalid_state | BENO-10 |
| `resetShiftAssignmentAttendance` | POST | `/api/shift-assignments/{id}/reset-attendance` | `SHIFT_ASSIGNMENT_MANAGE` | — | `ShiftAssignmentView` | invalid_state | BENO-10, PROP-11 |
| `listVolunteerRequests` | GET | `/api/events/{id}/volunteer-requests ?status` | `EVENT_READ` | — | `VolunteerRequestForManager`[] | — | BENO-11, EVT-03 |
| `fulfilVolunteerRequest` | POST | `/api/volunteer-requests/{id}/fulfil` | `VOLUNTEER_REQUEST_DECIDE` | `FulfilVolunteerRequestInput` | `VolunteerRequestForManager` | invalid_state | BENO-11, NOTIF-09 |
| `declineVolunteerRequest` | POST | `/api/volunteer-requests/{id}/decline` | `VOLUNTEER_REQUEST_DECIDE` | `MessageInput` | `VolunteerRequestForManager` | invalid_state | BENO-11, NOTIF-09 |
| `listMyVolunteerRequests` | GET | `/api/sessions/{id}/volunteer-requests` | `SESSION_HOST` | — | `MyVolunteerRequest`[] | — | PROP-11 |
| `requestVolunteers` | POST | `/api/sessions/{id}/volunteer-requests` | `SESSION_HOST` | `RequestVolunteersInput` | `MyVolunteerRequest` | request_limit | PROP-11, NOTIF-06 |
| `listSessionVolunteers` | GET | `/api/sessions/{id}/volunteers` | `SESSION_HOST` | — | `SessionVolunteerForHost`[] | — | PROP-11, PROP-09 |
| `hostCheckInShiftAssignment` | POST | `/api/shift-assignments/{id}/host-check-in` | `SHIFT_ASSIGNMENT_HOST_CHECK` | — | `SessionVolunteerForHost` | invalid_state, outside_check_window | PROP-11 |
| `hostCheckOutShiftAssignment` | POST | `/api/shift-assignments/{id}/host-check-out` | `SHIFT_ASSIGNMENT_HOST_CHECK` | — | `SessionVolunteerForHost` | invalid_state, outside_check_window | PROP-11 |
| `listPublicVolunteerPosts` | GET | `/api/public/events/{slug}/volunteer-posts` | `PUBLIC` | — | `PublicVolunteerPost`[] | — | BEN-01, BENO-R4, SEC-25 |
| `applyAsVolunteer` | POST | `/api/public/events/{slug}/volunteers` | `PUBLIC` | `ApplyAsVolunteerInput` | `VolunteerApplicationReceipt` | applications_closed, already_applied, wish_limit | BEN-01, BEN-02, BEN-03, CPT-08, SEC-09, SEC-25, NOTIF-02, NOTIF-06 |
| `resignMyShiftAssignment` | POST | `/api/me/shift-assignments/{id}/resign` | `SHIFT_ASSIGNMENT_OWN` | — | `MyAssignment` | invalid_state | BEN-08, NOTIF-06 |
| `listMyVolunteering` | GET | `/api/me/volunteering` | `USER` | — | `MyVolunteering`[] | — | BEN-04, CPT-07, EVT-11, HL-05 |
| `getMyVolunteering` | GET | `/api/me/volunteering/{id}` | `VOLUNTEER_OWN` | — | `MyVolunteering` | — | BEN-04 |
| `updateMyVolunteering` | PUT | `/api/me/volunteering/{id}` | `VOLUNTEER_OWN` | `UpdateMyVolunteeringInput` | `MyVolunteering` | stale_object | BEN-05, BADGE-02 |
| `addMyShiftWish` | POST | `/api/me/volunteering/{id}/wishes` | `VOLUNTEER_OWN` | `ShiftWishInput` | `MyVolunteering` | wish_limit | BEN-05, BEN-07, BEN-09 |
| `withdrawMyShiftWish` | POST | `/api/me/shift-wishes/{id}/withdraw` | `SHIFT_WISH_OWN` | — | `MyVolunteering` | invalid_state | BEN-05 |
| `selfAssignToShift` | POST | `/api/me/volunteering/{id}/self-assign` | `VOLUNTEER_OWN` | `SelfAssignInput` | `MyVolunteering` | volunteer_not_accepted, assignment_overlap, shift_full, outside_availability | BEN-06, SEC-14 |
| `withdrawMyVolunteering` | POST | `/api/me/volunteering/{id}/withdraw` | `VOLUNTEER_OWN` | `VersionInput` | `MyVolunteering` | invalid_state, stale_object | BEN-08, NOTIF-06 |
| `listSelfServiceShifts` | GET | `/api/me/volunteering/{id}/self-service-shifts` | `VOLUNTEER_OWN` | — | `SelfServiceShift`[] | — | BEN-06 |
| `viewVolunteeringByLink` | POST | `/api/public/volunteer-links/view` | `PUBLIC` | `TokenInput` | `VolunteeringByLink` | — | BEN-02, BEN-04, SEC-13, SEC-17 |
| `confirmVolunteeringByLink` | POST | `/api/public/volunteer-links/confirm` | `PUBLIC` | `TokenInput` | `VolunteeringByLink` | — | BEN-02, CPT-08, NOTIF-06 |
| `updateVolunteeringByLink` | POST | `/api/public/volunteer-links/update` | `PUBLIC` | `UpdateVolunteerByLinkInput` | `VolunteeringByLink` | — | BEN-02, BEN-05 |
| `addShiftWishByLink` | POST | `/api/public/volunteer-links/add-wish` | `PUBLIC` | `AddWishByLinkInput` | `VolunteeringByLink` | wish_limit | BEN-02, BEN-05, BEN-07 |
| `withdrawShiftWishByLink` | POST | `/api/public/volunteer-links/withdraw-wish` | `PUBLIC` | `VolunteerLinkTargetInput` | `VolunteeringByLink` | invalid_state | BEN-02, BEN-05 |
| `resignShiftAssignmentByLink` | POST | `/api/public/volunteer-links/resign` | `PUBLIC` | `VolunteerLinkTargetInput` | `VolunteeringByLink` | invalid_state | BEN-02, BEN-08 |
| `withdrawVolunteeringByLink` | POST | `/api/public/volunteer-links/withdraw` | `PUBLIC` | `TokenInput` | `VolunteeringByLink` | invalid_state | BEN-02, BEN-08 |
| `requestVolunteerDeletionByLink` | POST | `/api/public/volunteer-links/request-deletion` | `PUBLIC` | `TokenInput` | `Acknowledgement` | — | BENO-08 |
| `attachVolunteeringByLink` | POST | `/api/volunteer-links/attach` | `USER` | `TokenInput` | `MyVolunteering` | already_applied | BENO-08, SEC-22, CPT-08 |

### Badge — Badges

| operationId | Méthode | Chemin (`*` = paramètre obligatoire) | Accès | Entrée | Sortie | Conflits 409 | FS |
|---|---|---|---|---|---|---|---|
| `listBadgeTypes` | GET | `/api/events/{id}/badge-types` | `EVENT_READ` | — | `BadgeTypeForManager`[] | — | BADGE-01, BADGE-02 |
| `createBadgeType` | POST | `/api/events/{id}/badge-types` | `EVENT_MANAGE` | `BadgeTypeInput` | `BadgeTypeForManager` | — | BADGE-01, BADGE-04, SEC-07 |
| `updateBadgeType` | PUT | `/api/badge-types/{id}` | `BADGE_TYPE_MANAGE` | `UpdateBadgeTypeInput` | `BadgeTypeForManager` | stale_object | BADGE-01, BADGE-04 |
| `duplicateBadgeType` | POST | `/api/badge-types/{id}/duplicate` | `BADGE_TYPE_MANAGE` | `DuplicateInput` | `BadgeTypeForManager` | — | BADGE-01 |
| `deleteBadgeType` | DELETE | `/api/badge-types/{id}` | `BADGE_TYPE_MANAGE` | — | `BadgeTypeForManager` | provided_type | BADGE-01 |
| `generateBadgesPdf` | POST | `/api/badge-types/{id}/pdf` | `BADGE_TYPE_MANAGE` | `GenerateBadgesInput` | flux `application/pdf` | badge_limit, generation_busy | BADGE-05, SEC-16, SEC-12 |
| `generateBlankBadgesPdf` | POST | `/api/badge-types/{id}/blank-pdf` | `BADGE_TYPE_MANAGE` | `GenerateBlankBadgesInput` | flux `application/pdf` | generation_busy | BADGE-06, SEC-16 |
| `listBadgeEntries` | GET | `/api/badge-types/{id}/entries ?search flag` | `BADGE_TYPE_MANAGE` | — | `BadgeEntryForManager`[] | — | BADGE-02, BADGE-03 |
| `updateBadgeEntry` | PUT | `/api/badge-entries/{id}` | `BADGE_ENTRY_MANAGE` | `UpdateBadgeEntryInput` | `BadgeEntryForManager` | stale_object | BADGE-03, BADGE-02 |
| `deleteBadgeEntry` | DELETE | `/api/badge-entries/{id}` | `BADGE_ENTRY_MANAGE` | — | `BadgeEntryForManager` | — | BADGE-03 |
| `refreshBadgeEntries` | POST | `/api/badge-types/{id}/refresh` | `BADGE_TYPE_MANAGE` | — | `BadgeEntriesChange` | — | BADGE-02 |
| `addBadgeEntries` | POST | `/api/badge-types/{id}/entries/add` | `BADGE_TYPE_MANAGE` | `AddBadgeEntriesInput` | `BadgeEntriesChange` | provided_type | BADGE-03 |
| `addBadgeEntriesFromSource` | POST | `/api/badge-types/{id}/entries/from-source` | `BADGE_TYPE_MANAGE` | `AddBadgeEntriesFromSourceInput` | `BadgeEntriesChange` | provided_type | BADGE-03 |
| `deduplicateBadgeEntries` | POST | `/api/badge-types/{id}/entries/deduplicate` | `BADGE_TYPE_MANAGE` | — | `BadgeEntriesChange` | — | BADGE-03 |
| `importBadgeEntries` | POST | `/api/badge-types/{id}/entries/import` | `BADGE_TYPE_MANAGE` | `multipart` (`file`) | `BadgeEntriesChange` | provided_type | BADGE-03, SEC-16 |


## 4. Lectures agrégées

| Besoin de l'interface | Opération |
|---|---|
| Programme public jour par jour, filtres, « en ce moment » (PUB-03, PUB-04, PUB-07) | `listPublicEventSessions?day=` (jours dans `getPublicEvent.days`) |
| Programme d'un emplacement (PUB-05, cible des plans) | `listPublicLocationSessions` |
| « Mon programme » (PUB-08) | `listMySchedule` |
| Accueil « Mon espace » (CPT-07) | `listMyRegistrations`, `listMyVolunteering`, `listMyProposals`, `listMySessions`, et côté C1 `getMe`, `listMyInvitations` |
| Mes évènements, ce qui attend une action (EVT-01) | `listMyEvents` |
| Accueil de l'organisation | `listMyEvents`, `listMyVenues`, `listMyVolunteerTeams` |
| Évènements ouverts aux propositions ou aux candidatures | `listPublicEvents` (`proposalsOpen`, `volunteerApplicationsOpen`) |
| Tableau de bord d'un évènement (EVT-03) | `getEventDashboard` |
| Alertes d'organisation (EVT-10) | `listEventAlerts` |
| Couverture bénévole (BENO-04) | `getVolunteerCoverage?team=&day=` |
| Planning : frise d'un jour (PROG-01) | `listVenueLocations` + `listEventTimeSlots?day=` |
| Propositions en surimpression du planning (PROP-07) | `listEventProposals` (suggestions avec `conflict`) + `listEventTimeSlots?day=` |
| Planning bénévole, jour J (BENO-02, BENO-10) | `listVolunteerPosts`, `listVolunteerShifts?day=`, `listShiftAssignments?day=&current=` |
| Légende d'un plan (PLAN-09) | `listMapElements` (éditeur), `listMapLegend`, `getMapView`, `getPublicEventMap` (champs `number`, `fullName`, `type`) |
| Aperçu de renumérotation (PLAN-07) | `renumberMap?dryRun=true` |
| Confirmation d'un déplacement, d'une modification ou d'une annulation de séance (PROG-04, PROG-08, PROG-09) | `getSessionChangeImpact` |
| Listes de contrôle de publication (EVT-06, EVT-14) | `getEventPublicationChecklist`, `getEventPreview` |
| Sélecteur d'évènement, menus selon les droits (CPT-09) | `getEventContext` |
| PDF de badges (BADGE-05, BADGE-06) | `generateBadgesPdf`, `generateBlankBadgesPdf` (flux `application/pdf`) |
| Exports CSV (PROG-11, INS-08, BENO-12) | `exportEventSchedule`, `exportEventRegistrations`, `exportEventVolunteers`, `exportVolunteerPlanning?groupBy=` |
| Feuilles de pointage imprimables (PROG-11, BENO-12) | impression par le navigateur à partir de `listEventRegistrations?sessionId=` et de `listShiftAssignments?day=&postId=` |

## 5. Codes de conflit (409)

| Code | Sens |
|---|---|
| `stale_object` | Version périmée ; la réponse donne la version courante (RT-04). |
| `has_dependents` | Suppression, dépublication ou changement refusé ; liste bornée de ce qui bloque (RT-03, SEC-21). |
| `confirmation_required` | L'opération a des effets sur des tiers : renvoyer avec `confirm: true` ; la réponse dit combien de personnes sont concernées. |
| `invalid_state` | Transition interdite par la machine à états (proposition, candidature, souhait, affectation, demande). |
| `slot_overlap` | Chevauchement de créneaux (PROG-R2) ; données : créneaux en conflit lisibles par le demandeur. |
| `slot_filled` | Le créneau porte déjà une séance planifiée (ou n'est pas vide pour une suppression). |
| `slots_out_of_range` | Des créneaux du programme sortiraient des nouvelles dates (EVT-09) ; liste. |
| `timezone_locked` | Fuseau non modifiable une fois l'évènement publié (EVT-04). |
| `slug_taken`, `checklist_incomplete` | Publication refusée : adresse publique déjà réservée, liste de contrôle incomplète (EVT-06, EVT-14). |
| `event_not_finished` | Anonymisation avant la fin de l'évènement (EVT-13). |
| `session_started` | Séance commencée ou passée : ni déplaçable, ni annulable, inscription non modifiable (PROG-R5, INS-07). |
| `session_full` | La jauge serait dépassée ; données : `seatsLeft`, au plus les places restantes publiques et toujours moins que l'effectif demandé (INS-02, INS-04). |
| `capacity_below_taken` | Jauge inférieure aux places déjà prises ; données : places prises (PROG-07). |
| `pending_limit` | Trop de places retenues par des inscriptions à confirmer (INS-11) : « réessayez dans quelques minutes ». |
| `person_limit` | Plafond par personne atteint : places simultanées ou 20 inscriptions actives (INS-11). |
| `already_registered` | **Compte connecté seulement** : une inscription existe ; données : son identifiant (INS-04). Jamais renvoyé sans session. |
| `registration_blocked` | **Compte connecté seulement** : compte bloqué pour cet évènement (INS-12). |
| `block_exists` | Ce compte ou cette adresse est déjà bloqué. |
| `quota_exceeded` | Quota de fichiers du lieu ou de l'évènement dépassé (SEC-10). |
| `last_manager`, `manager_too_recent`, `last_host` | Invariants « au moins un gestionnaire / un animateur » et ancienneté de 7 jours (ROL-04, PROP-03). |
| `element_limit`, `location_already_placed`, `number_taken` | Plans : 500 éléments, un emplacement au plus une fois par plan, numéro déjà pris (données : l'élément qui le porte, PLAN-08). |
| `activity_limit`, `proposal_limit`, `proposal_exists`, `proposals_closed` | Plafonds et ouverture des propositions (PROP-02, PROP-04). |
| `request_exists`, `request_limit` | Une demande d'annulation est déjà ouverte ; 5 demandes de bénévoles ouvertes par séance. |
| `applications_closed`, `already_applied`, `wish_limit` | Candidatures fermées ; candidature existante (compte connecté seulement) ; 50 souhaits actifs. |
| `volunteer_not_accepted`, `assignment_overlap`, `shift_full`, `outside_availability` | Contrôles d'affectation (BENO-07) ; seul `outside_availability` se force (`forceAvailability`). |
| `capacity_below_assigned` | Maximum d'un créneau bénévole inférieur aux affectations actives. |
| `outside_check_window` | Pointage par l'animateur hors de ± 2 h autour du créneau (PROP-11). |
| `manager_limit`, `host_limit` | Invitation refusée : 20 gestionnaires ou organisateurs autorisés par objet, 10 animateurs par activité ; données : `limit`. |
| `provided_type` | Opération interdite sur les types de badge fournis (Bénévole, Animateur). |
| `badge_limit`, `generation_busy` | Plus de 500 badges demandés ; 2 générations déjà en cours sur l'instance (SEC-16). |

Les données d'un conflit sont des membres du corps JSON, **à côté de `code`** (RFC 9457), jamais sous une
clé `data`. Autres réponses à prévoir : 403 `reauthentication_required` (SEC-24, renvoyé seulement à qui a
le droit sur l'objet), 403 `account_required` (inscription réservée aux comptes), 403 `wrong_account`,
400 `invalid_token` (liens signés), 429 `rate_limited` avec `Retry-After`, 503 `generation_timeout` (PDF).

## 6. Comptes, invitations, instance et journaux

| operationId | Méthode | Chemin | Rôle |
|---|---|---|---|
| `acceptAccountInvitation` | POST | `/api/auth/accept-account-invitation` | Créer son compte depuis une invitation de compte (INST-04) en définissant son mot de passe |
| `cancelEmailChange` | POST | `/api/auth/cancel-email-change` | Annuler un changement d'adresse par le lien reçu à l'ancienne adresse (7 jours) |
| `confirmEmailChange` | POST | `/api/auth/confirm-email-change` | Confirmer la nouvelle adresse par le jeton du lien reçu (CPT-04) |
| `forgotPassword` | POST | `/api/auth/forgot-password` | Demander un lien de réinitialisation (CPT-03) ; réponse identique dans tous les cas |
| `login` | POST | `/api/auth/login` | Se connecter (CPT-02) |
| `logout` | POST | `/api/auth/logout` | Se déconnecter : révoque la session présentée |
| `reauthenticate` | POST | `/api/auth/reauthenticate` | Ressaisir son mot de passe (et son code TOTP) : valable 10 minutes (SEC-24) |
| `register` | POST | `/api/auth/register` | Créer un compte (CPT-01) ; réponse identique que l'adresse ait un compte ou non |
| `resendVerification` | POST | `/api/auth/resend-verification` | Renvoyer le lien de vérification ; réponse identique dans tous les cas |
| `resetPassword` | POST | `/api/auth/reset-password` | Définir un nouveau mot de passe par le jeton du lien ; révoque toutes les sessions |
| `revokeSessionByFingerprint` | POST | `/api/auth/revoke-session` | Révoquer une session par l'empreinte SHA-256 de son jeton (déconnexion faite hors ligne, SEC-15) ; réponse identique que la session existe ou non |
| `verifyEmail` | POST | `/api/auth/verify-email` | Vérifier son adresse par le jeton du lien reçu et le mot de passe choisi à l'inscription |
| `blockEmails` | POST | `/api/email-blocks` | Ne plus recevoir d'e-mail de cette instance (lien de désinscription, SEC-29) |
| `listEventAuditLogs` | GET | `/api/events/{id}/audit-logs` | Journal de l'évènement, le plus récent d'abord |
| `getInstance` | GET | `/api/instance` | Description publique de l'instance |
| `listAuditLogs` | GET | `/api/instance/audit-logs` | Journal d'audit : liste paginée, la plus récente d'abord |
| `getInstanceLegal` | GET | `/api/instance/legal` | Mentions légales et politique de confidentialité |
| `removeInstanceLogo` | DELETE | `/api/instance/logo` | Retirer le logo de l'instance |
| `uploadInstanceLogo` | POST | `/api/instance/logo` | Envoyer le logo de l'instance |
| `getInstanceSettings` | GET | `/api/instance/settings` | Réglages de l'instance |
| `updateInstanceSettings` | PUT | `/api/instance/settings` | Modifier les réglages de l'instance |
| `listUsers` | GET | `/api/instance/users` | Utilisateurs de l'instance : recherche, filtres, pagination |
| `inviteUser` | POST | `/api/instance/users/invite` | Inviter une personne à créer son compte (lien valable 48 h) ; réponse identique que l'adresse ait un compte ou non |
| `getUser` | GET | `/api/instance/users/{id}` | Fiche de compte |
| `disableUser` | POST | `/api/instance/users/{id}/disable` | Désactiver un compte (ROL-07) : sessions révoquées |
| `enableUser` | POST | `/api/instance/users/{id}/enable` | Réactiver un compte |
| `forceUserPasswordReset` | POST | `/api/instance/users/{id}/force-password-reset` | Forcer une réinitialisation : mot de passe invalidé, sessions révoquées, lien envoyé |
| `grantUserRole` | POST | `/api/instance/users/{id}/grant-role` | Donner un rôle global (ROL-05) |
| `resendUserVerification` | POST | `/api/instance/users/{id}/resend-verification` | Renvoyer le lien de vérification |
| `revokeUserRole` | POST | `/api/instance/users/{id}/revoke-role` | Retirer un rôle global (ROL-05) |
| `revokeUserSessions` | POST | `/api/instance/users/{id}/revoke-sessions` | Révoquer toutes les sessions d'un compte |
| `listPendingInvitations` | GET | `/api/invitations` | Invitations en attente d'un objet |
| `invite` | POST | `/api/invitations` | Inviter une adresse à un rôle sur un objet ; réponse identique que l'adresse ait un compte ou non |
| `acceptInvitation` | POST | `/api/invitations/accept` | Accepter une invitation par le jeton de son lien, en étant connecté à l'adresse invitée |
| `previewInvitation` | POST | `/api/invitations/preview` | Lire une invitation par le jeton de son lien, sans l'accepter |
| `revokeInvitation` | DELETE | `/api/invitations/{id}` | Révoquer une invitation en attente |
| `getMe` | GET | `/api/me` | Mon compte |
| `updateMe` | PUT | `/api/me` | Modifier mon nom affiché et ma langue |
| `listMyAuthSessions` | GET | `/api/me/auth-sessions` | Mes sessions actives (20 au plus) |
| `revokeMyOtherAuthSessions` | POST | `/api/me/auth-sessions/revoke-others` | Révoquer toutes mes autres sessions, après ré-authentification |
| `revokeMyAuthSession` | DELETE | `/api/me/auth-sessions/{id}` | Révoquer une de mes sessions |
| `changeMyEmail` | POST | `/api/me/change-email` | Demander un changement d'adresse (effectif après vérification) ; réponse identique que l'adresse soit prise ou non |
| `changeMyPassword` | POST | `/api/me/change-password` | Changer mon mot de passe ; révoque mes autres sessions |
| `exportMyData` | POST | `/api/me/data-export` | Télécharger mes données (JSON), après ré-authentification ; 10 par heure |
| `deleteMyAccount` | POST | `/api/me/delete` | Supprimer mon compte, immédiatement (CPT-06) ; 409 `has_dependents` avec la liste de ce qui bloque |
| `listMyInvitations` | GET | `/api/me/invitations` | Invitations en attente adressées à mon compte |
| `acceptMyInvitation` | POST | `/api/me/invitations/{id}/accept` | Accepter une invitation adressée à mon compte |
| `declineMyInvitation` | POST | `/api/me/invitations/{id}/decline` | Décliner une invitation adressée à mon compte |
| `disableTotp` | POST | `/api/me/totp/disable` | Retirer le second facteur |
| `enableTotp` | POST | `/api/me/totp/enable` | Confirmer l'activation par un premier code ; renvoie les codes de secours |
| `setupTotp` | POST | `/api/me/totp/setup` | Démarrer l'activation du second facteur : secret et URI à afficher |
| `listVenueAuditLogs` | GET | `/api/venues/{id}/audit-logs` | Journal du lieu, le plus récent d'abord |

À savoir pour les autres domaines :

- **Invitations** : chaque domaine fournit son `InvitationType` (droit d'inviter = `VENUE_MANAGE`,
  `EVENT_MANAGE`, `VOLUNTEER_TEAM_MANAGE`, `ACTIVITY_HOST`, `ORGANIZATION_ACTIVITY_MANAGE`) et crée la
  ligne de rôle à l'acceptation (ROL-04).
- **`getMe`** porte, en plus de l'identité, les indicateurs qui pilotent les menus (CPT-09).
- **Rattachement au compte vérifié** (CPT-08) : à la vérification d'e-mail, inscriptions et
  candidatures confirmées par lien rejoignent le compte (SEC-22).
- **Suppression de compte** et **« mes données »** (CPT-06) : chaque domaine fournit ses blocages, ses
  effets et son export.
- **`verifyEmail`** : `token` et `password`, le mot de passe choisi à l'inscription. 401
  `invalid_credentials` : mauvais mot de passe, le lien reste valable ; 400 `invalid_token` ; 429.
- **`inviteUser`** : `INSTANCE_ADMIN` et `RECENT_AUTH`.
- **`revokeMyAuthSession`** : 403 `demo_locked` pour la session d'un autre visiteur du même compte de
  démonstration.
- **Supervision** : `listMyVenues?all=true` et `listMyEvents?all=true` sont réservés au SA ; un objet
  orphelin se réattribue par une invitation créée par le SA (INST-06).

## 7. Exigences R1 sans opération décrite au §3

| Exigences | Raison |
|---|---|
| CPT-01 à CPT-06, CPT-10, INST-01 à INST-05, INST-07, INST-08, NOTIF-01, NOTIF-07 | Opérations du §6 (comptes, sessions, second facteur, invitations, instance, journal). |
| LIEU-12, EVT-15 (lecture des journaux) | Opérations du §6 ; les domaines écrivent dans le journal par `AuditLogger`. |
| EVT-08, LIEU-07, LIEU-11, BENO-01, PROP-03 (ajout par invitation) | Listes et retraits déclarés ici ; l'invitation elle-même est une opération du §6. |
| INST-09, DEMO-01 à DEMO-04, INST-01 | Exploitation : commandes, variables d'environnement, déploiement. DEMO-03 n'ajoute aucun champ, sauf `demoLink` dans `RegistrationReceipt`, `VolunteerApplicationReceipt` et `Acknowledgement`. |
| NOTIF-02 à NOTIF-06, NOTIF-09 | E-mails émis par les processors des opérations (cités dans leur colonne FS) ; aucun point d'API. |
| EVT-13 (anonymisation automatique à 24 mois), INS-02 / INS-03 / BEN-02 (expiration des demandes à confirmer) | Tâches planifiées (Scheduler), sans point d'API. |
| PLAN-05, PLAN-10, PROG-01 (vue liste), PUB-07, PUB-09 à PUB-11, CPT-09, A11Y-01 à A11Y-09, MOB-01 à MOB-06, HL-01 à HL-08 | Purement frontend ou application ; ils s'appuient sur les lectures de ce contrat (HL-05 : les opérations préchargeables portent `HL-05` dans leur colonne FS). |
| PROG-11 (impression, feuilles de pointage), BENO-12 (impression, feuilles de pointage, planning individuel) | Impression par le navigateur à partir des lectures (§4) ; seuls les CSV sont des opérations. |
| BADGE-05 (aperçu de la première page) | Rendu par `pdfjs-dist` du PDF renvoyé par `generateBadgesPdf`. |

Points à trancher, sans opération en v1 :

1. **BENO-08, « demander la suppression de sa fiche »** : la demande est enregistrée
   (`requestVolunteerDeletionByLink`, champ `deletionRequested` de la fiche) et le gestionnaire
   supprime la fiche par `deleteVolunteer`. FS ne dit pas si la suppression doit être automatique.
2. **PROP-04, créneaux « proposables » sans compte** : tranché. `listPublicProposableSlots` les rend
   sans compte si l'évènement et son programme sont publiés et si les propositions sont ouvertes,
   sinon 404 (SEC-25). Tant que le programme n'est pas publié, ils exigent un compte vérifié
   (`listProposableSlots`) ; sans session, le formulaire ne propose que des plages libres.
   Les emplacements à souhaiter suivent la même règle : `listProposableLocations` (identifiant et
   nom complet des emplacements actifs) pour un compte, `listPublicEventLocations` sans session une
   fois le programme publié.
3. **Tri des listes** (RT-06) : aucun tri paramétrable en v1 ; à ajouter liste par liste si les
   écrans le demandent.
4. **INS-04, renvoi du lien de gestion** : pas d'opération dédiée — une nouvelle tentative
   d'inscription (`registerToSession`) ou `recoverRegistrationLinks` renvoie le lien, sous la limite
   d'un envoi par heure. Idem BEN-03 par `applyAsVolunteer`.

## 8. Modèle de données

45 entités dans `backend/src/Entity/` (comptes compris), énumérations dans
`backend/src/Entity/Enum/`, dépôts dans `backend/src/Repository/`. Propriétés publiques
typées, constructeur prenant les champs obligatoires, `id` (UUID v7) et `version` en écriture
privée. Aucune collection inverse : les relations sont des `ManyToOne` unidirectionnels, les listes
se lisent par requête.

Décisions prises faute de précision dans FS ou ARCHITECTURE :

1. **Instants en `TIMESTAMP WITH TIME ZONE`** (`datetimetz_immutable`) : l'instant est exact quel
   que soit le décalage reçu, sans dépendre du fuseau de PHP. (Les entités de comptes utilisent
   `datetime_immutable`.)
2. **`Session` porte `startsAt`, `endsAt` et `location`** en plus de son créneau : copie tenue à
   jour quand le créneau change ou que la séance est déplacée, conservée à l'annulation
   (où `timeSlot` devient NULL). Le programme public, « mon programme » et les contrôles de
   chevauchement lisent la séance seule. `Session.event` est aussi dénormalisé.
3. **Adresse publique d'un évènement** : `Event.slug` est libre en brouillon ; un index unique
   partiel `WHERE status = 'published'` la réserve à la publication (SEC-25).
4. **Unicité des inscriptions et candidatures** : deux index uniques partiels (par compte, par
   e-mail canonique) limités aux états actifs. Un ajout manuel ne renseigne ni `user` ni
   `emailCanonical` (le contact saisi va dans `manualContact` ; pour une fiche bénévole,
   l'index par e-mail est limité à `origin = 'public'`) : il n'occupe donc pas l'unicité (SEC-22).
5. **`ShiftWish.startsAt` / `endsAt` toujours renseignés** (copie de l'horaire du créneau pour un
   souhait de créneau existant) : le souhait reste lisible si le créneau est supprimé.
6. **`BadgeTemplate` n'est pas une entité** : format, logo et variante (`kind`) sont des champs de
   `BadgeType`. Une entrée automatique d'animateur en texte libre est identifiée par
   (type, activité de l'organisation).
7. **`ActivityUpdateRequest`** porte les valeurs proposées des champs publics (`content`) ou le
   compte du co-animateur à valider (`host_added`) ; au plus une demande ouverte par (activité,
   évènement) et par nature (une nouvelle modification remplace la demande ouverte).
8. **`StoredFile`** est rattaché à un lieu **ou** à un évènement (quota), jamais aux deux ; ni
   l'un ni l'autre pour le logo d'instance.
9. **Contraintes `CHECK`** (effectifs ≥ 1, jauges et capacités ≥ 0, fin > début, numéro de plan
   1–9999, minimum ≤ maximum, « étage ⇔ sans parent », « séance planifiée ⇒ créneau », « un seul
   objet par lien signé ») : posées par `columnDefinition`, Doctrine n'ayant pas d'API pour elles.
   La migration les reprend telles quelles (`make test-migrations` le vérifie).
10. **Suppressions en base** : `ON DELETE CASCADE` seulement pour les compositions (gestionnaires,
    matériel, éléments de plan, accompagnants, suggestions, disponibilités, enfants d'un
    évènement) ; les références métier (emplacement d'un créneau, poste d'un créneau bénévole,
    séance d'une inscription, plan affiché) n'ont pas de cascade : la base refuse, le domaine
    répond `has_dependents` (RT-03).
11. **Récalcul des badges** : FS le place « à chaque ouverture de la liste » ; comme aucun `GET`
    ne modifie d'état (SEC-13), c'est l'opération explicite `refreshBadgeEntries`, appelée par
    l'interface à l'ouverture et par `generateBadgesPdf` avant génération.
12. **Planning d'un jour non paginé** : `listEventTimeSlots` exige `day` et n'est pas paginé
    (500 créneaux au plus), comme la lecture publique d'un jour.

Garanties sous concurrence (SEC-14), sur ces contraintes : verrou de
ligne sur `Event` pour le chevauchement de créneaux, sur `Session` pour la jauge, sur
`VolunteerShift` pour la capacité, sur `VenueMap` pour les numéros (échange en deux temps par
`number = NULL`).
