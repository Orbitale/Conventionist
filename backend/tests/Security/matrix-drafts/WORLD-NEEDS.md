# Monde de référence — objets nécessaires aux brouillons de MX-a

Fichiers concernés : `file`, `venue`, `location`, `map`, `event`, `event-public`, `timeslot`,
`event-session`, `organization-activity`, `schedule-public`. Le socle (`AccountWorldContributor`)
fournit déjà `venueA/B`, `eventA` (publié), `eventA2` (brouillon, lieu A), `eventB`, `teamA/A2/B`
et les comptes. Tout ce qui suit est à créer par les contributeurs de C2 et C3a, **symétriquement
pour l'association B** (même nom, suffixe `B`, rattaché au lieu B / à l'évènement B, géré par
GL_OTHER / GE_OTHER_VENUE) afin que tout refus inter-associations ait une cible réelle.

## Règles générales

1. **Version 1** : tout objet de référence modifiable est à `version = 1` (les corps envoient `version: 1`).
2. **Champs facultatifs renseignés** : un champ de sortie nul est omis, et l'exécuteur compare la
   liste exacte des champs. Tout champ facultatif des objets nommés ici est donc **renseigné**, sauf
   ceux listés « absents » ci-dessous. (Le socle crée `venueA`, `eventA`, `eventA2` sans ces champs :
   les contributeurs C2 / C3a les complètent.)
3. **Aucun autre évènement publié n'affiche `mapA`** que `eventA` (sinon l'état `event_draft` de
   `file` ne rend pas le fichier privé).
4. **`eventA2` reste nu** : ni créneau, ni poste localisé, ni plan affiché, ni inscription,
   candidature ou proposition (il sert à `changeEventVenue`, `publishEvent`, `deleteEvent`) ; sa
   liste de contrôle de publication est complète (description renseignée, adresse publique libre).
5. **Slug** : `eventA` garde le slug `festival-a` (écrit en dur dans les requêtes publiques).

## Rattachement des acteurs

| Acteur | Rattachement attendu |
|---|---|
| FORMER_MANAGER | A été gestionnaire du lieu A **et** de l'évènement A ; les deux lignes sont supprimées, la session reste ouverte. |
| GE | Gestionnaire de `eventA`, `eventUnscheduledA`, `eventPastA`, `eventArchivedA` (aucun droit sur le lieu). |
| GE_OTHER | Gestionnaire de `eventA2` seulement (socle). |
| AN, CO_HOST | Animateurs **validés** (copie figée `SessionHost`) de `sessionA` et de `sessionClosedA`. |
| CO_HOST_PENDING | Invité comme co-animateur de l'activité A, invitation **non acceptée** : aucune ligne d'animateur. |
| AN_PENDING | Auteur d'une proposition `envoyée` (non placée) à `eventA` ; aucune séance. |
| AN_OTHER | Animateur validé d'une autre séance (`sessionOtherA`) du **même** évènement A. |
| PA_OWNER | Inscription confirmée à `sessionA`. |
| PA_OTHER | Inscription confirmée à `sessionOtherA` (même évènement A, autre séance) — **à harmoniser avec MX-b** : si PA_OTHER n'a aucun lien avec `eventA`, sa case de `getEventContext` devient 404. |
| BE_ASSIGNED, BE_UNASSIGNED, BE_PENDING, BE_DECLINED | Candidatures à `eventA` (acceptée ×2, en attente, refusée). |
| BE_OTHER_EVENT | Candidature acceptée à `eventB`. |
| RE, RE_VOLUNTEER, RE_OTHER | Socle : équipes `teamA`, `teamA2`, toutes deux de `eventA`. |

## Lieu A (C2)

| Nom | Description |
|---|---|
| `venueA` (complété) | `city`, `contactDetails`, `accessInfo`, `accessibilityInfo` renseignés. |
| `venueSpareA` | Second lieu géré par GL et AD_GL, ORGANIZER autorisé ; **aucun évènement**, aucun emplacement (cible de `deleteVenue`). |
| `venueManagerSpareA` | Ligne `VenueManager` du lieu A pour un compte dédié hors acteurs, ajoutée **après** celles de GL et AD_GL (retirable, ROL-04). |
| `venueOrganizerA` | Ligne `VenueAuthorizedOrganizer` de ORGANIZER sur le lieu A (créée par le socle : à nommer). |
| `locationFloorA` | Étage actif. |
| `locationRoomA` | Salle active de `locationFloorA` ; capacité, notes d'accessibilité, un matériel ; porte `sessionA` et `sessionCancelledA`. |
| `locationBoothA` | Stand actif de `locationRoomA`, ayant au moins un frère ; capacité, notes, matériel. |
| `locationFreeA` | Salle active sans aucun créneau (cible de `createTimeSlot`, `createTimeSlotBatch`). |
| `locationInactiveA` | Emplacement **désactivé**, avec parent, capacité, notes, matériel. |
| `locationUnusedA` | Emplacement sans enfant, sans créneau, sans poste, sur aucun plan. |
| `locationUnplacedA` | Emplacement actif absent du plan `mapA`. |
| `mapImageA` | `StoredFile` du lieu A, fond de `mapA`. |
| `venueFileSpareA` | `StoredFile` du lieu A, référencé par aucun plan. |
| `mapA` | Plan **publié**, `subjectLocationId = locationFloorA`, ≥ 2 éléments, affiché par `eventA` seulement. |
| `mapElementA` | Élément (marqueur) de `mapA` ; le numéro 4242 est libre sur ce plan. |
| `mapDraftA` | Plan **brouillon** du lieu A, avec sujet. |
| `mapPublishedUnusedA` | Plan **publié** du lieu A qu'aucun évènement n'affiche, avec sujet. |

## Évènements du lieu A (C3a)

| Nom | Description |
|---|---|
| `eventA` (complété) | Publié, **programme publié**, à venir ; description, billetterie, `eventCoverA`, e-mail de contact, dates limites, `maxConcurrentSeats` renseignés ; `anonymizedAt` **absent** ; « les animateurs gèrent les inscriptions » = oui ; ≥ 1 inscription et ≥ 1 candidature. |
| `eventA2` (complété) | Brouillon ; tous champs facultatifs renseignés sauf `anonymizedAt` ; voir règle 4. |
| `eventUnscheduledA` | Publié, **programme non publié**, ≥ 1 séance visible (liste de contrôle du programme complète) ; géré par GE. |
| `eventPastA` | Publié, **terminé** (fin dans le passé), ≥ 1 inscription et ≥ 1 candidature, non anonymisé ; géré par GE. |
| `eventArchivedA` | **Archivé** ; géré par GE. |
| `eventCoverA` | `StoredFile` de but `event_cover` rattaché à `eventA`. |
| `eventManagerSpareA` | Ligne `EventManager` de `eventA` pour un compte dédié hors acteurs, ajoutée après celle de GE. |
| `timeSlotEmptyA` | Créneau **vide** de `eventA`, jour 1, avec matériel ; aucun bénévole lié. |
| `sessionA` | Séance planifiée de l'activité A (proposition placée → `proposalId`), salle `locationRoomA`, jour 1, visible, sur inscription, **ouverte**, jauge 12, groupe max 4, message aux inscrits, description et public visé ; inscrit : PA_OWNER ; matériel du créneau et matériel nécessaire renseignés. |
| `sessionClosedA` | Autre séance animée par AN et CO_HOST (issue d'une proposition), inscriptions **fermées**, sans inscrit, mêmes champs facultatifs renseignés. |
| `sessionOtherA` | Séance de AN_OTHER, même évènement, même horaire que `sessionA` sur un autre emplacement (ROL-01). |
| `sessionCancelledA` | Séance **annulée** avec motif, jour 1, salle `locationRoomA`, visible. |
| `organizationActivityA` | Activité de l'organisation de `eventA`, description, public visé et nom d'animateur renseignés. |
| `organizationActivityUnusedA` | Activité de l'organisation de `eventA` **sans séance**. |

## Valeurs (chaînes)

| Nom | Valeur |
|---|---|
| `eventAStartsAt`, `eventAEndsAt` | Début et fin de `eventA`, ISO 8601 avec décalage. |
| `eventAOpensAt` | Instant passé (date d'ouverture des inscriptions). |
| `eventADay1`, `eventADay2` | Premier et deuxième jour de `eventA` (`AAAA-MM-JJ`, fuseau de l'évènement). |
| `newEventStartsAt`, `newEventEndsAt` | Dates futures cohérentes pour `createEvent`. |
| `freeRangeAStartsAt`, `freeRangeAEndsAt` | Plage d'une heure, jour 1, incluse dans `eventA`, libre sur `locationFreeA`. |
| `timeSlotEmptyAStartsAt`, `timeSlotEmptyAEndsAt`, `timeSlotEmptyALocation` | Horaires et identifiant d'emplacement actuels de `timeSlotEmptyA`. |

## États (`applyState`)

| Ressource | État | Effet |
|---|---|---|
| `file` | `event_draft` | `eventA` repasse en brouillon. |
| `file`, `map` | `map_draft` | `mapA` repasse en brouillon et sort des plans affichés de `eventA`. |
| `map` | `event_draft`, `event_archived` | `eventA` dépublié / archivé ; `mapA` reste publié. |
| `event` | `event_archived` | `eventA`, `eventA2`, `eventUnscheduledA` archivés ; `eventPastA`, `eventArchivedA` inchangés. |
| `event-public` | `schedule_unpublished`, `event_draft`, `event_archived`, `event_finished` | Sur `eventA` ; `event_finished` : dates passées, toujours publié. |
| `timeslot`, `organization-activity` | `event_archived` | `eventA` archivé. |
| `event-session` | `event_draft`, `event_archived` | Sur `eventA`. |
| `event-session` | `host_management_off` | Réglage EVT-05 « les animateurs gèrent les inscriptions » de `eventA` = non. |
| `schedule-public` | `schedule_unpublished`, `event_draft`, `event_archived` | Sur `eventA`. |
| `schedule-public` | `session_hidden` | `sessionA` masquée (elle garde l'inscription de PA_OWNER). |
