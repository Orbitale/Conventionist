# Questions à trancher et incohérences — brouillons de MX-a

Périmètre : Common, Venue, Event, Schedule (96 opérations). Chaque case concernée porte
`# À TRANCHER (Q-n)` dans son fichier et la valeur **la plus restrictive**.

## Questions (une case en dépend)

| N° | Question | Valeur retenue | Fichiers |
|---|---|---|---|
| Q-1 | **Écriture sur un évènement archivé** par son GE ou un SA. API-CONTRACT §2.2 : le voter `EVENT_MANAGE` refuse (donc 404 par `Deny::AS_NOT_FOUND`). §2.1 : « 409 avec code pour une écriture » — et aucun code n'existe en §5. | 404 pour tous (seul refus dont l'exécuteur vérifie l'absence d'effet). | `event`, `timeslot`, `event-session`, `organization-activity` |
| Q-2 | **SA sans TOTP** sur `VENUE_CREATE` / `EVENT_CREATE` (« AD, SA ») : son rôle global vaut-il `ROLE_ADMIN` pour créer ? Sur les objets, il est traité comme un compte sans droit (404), comme dans les matrices de C1. | 403 | `venue`, `event` |
| Q-3 | `listMyVenues?all=true` et `listMyEvents?all=true` par un non-SA : 403, 400, ou paramètre ignoré ? | Non écrit en case (une requête par opération) ; test ciblé à écrire une fois tranché. | `venue`, `event` |
| Q-4 | `listVenueHostedEvents` pour un **SA** : `managed` vaut-il vrai, et `eventId` sort-il ? | `eventId` jamais présent. | `venue` |
| Q-5 | `getEventContext` : une **candidature refusée** (BE_DECLINED), retirée, une inscription annulée, un co-animateur accepté mais non validé donnent-ils encore un « lien » avec l'évènement ? | 404 pour BE_DECLINED et CO_HOST_PENDING. | `event-public` |
| Q-6 | **Animateur sur un évènement dépublié ou archivé** : lit-il encore « Ma séance », peut-il ouvrir / fermer les inscriptions ? SEC-25 ne cite que « inscription, candidature, proposition », alors que `SessionForHost.eventAvailable` suggère que la séance reste lisible. | 404 pour AN et CO_HOST (lecture et écriture). | `event-session` |
| Q-7 | `listPublicEventLocations` quand le **programme n'est pas publié** : SEC-25 n'exige le programme publié que pour séances et créneaux. | 404 | `schedule-public` |
| Q-8 | `removeEventManager` sur un évènement archivé (`EVENT_MANAGER_REMOVE` ne dit rien de l'archivage). | 404 | `event` |

## Questions sans case (à décider avant l'implémentation)

- Q-9 `anonymizeEvent` sur un évènement **archivé** terminé : permis ? (`EVENT_ANONYMIZE` n'en dit rien.)
- Q-10 `publishEventSchedule` sur un évènement **brouillon** : permis ?
- Q-11 Un GE dont **tous** les évènements du lieu sont archivés garde-t-il `VENUE_READ` / `MAP_READ` ?
- Q-12 Un organisateur autorisé ou un gestionnaire peut-il **se retirer lui-même** ? (Retenu : ORGANIZER 404 sur sa propre ligne, d'après « GL du lieu, SA ».)
- Q-13 Fichier privé d'un plan **publié mais non public** : lisible par ORGANIZER et GE (déduit de `MAP_READ`, puisque `getMapView` leur donne `imageId`). À confirmer.

## Incohérences entre FS, SECURITY, API-CONTRACT et l'existant

- I-1 **Archivé : 404 ou 409** (voir Q-1) ; aucun code `event_archived` en API-CONTRACT §5.
- I-2 `matrix/audit.yaml` (C1, `awaiting`) donne **200 à GL et AD_GL sur `listEventAuditLogs`**. SEC-12, l'annexe B (« Journal de l'évènement : GE ») et `EVENT_READ` (GE, SA) disent le contraire : un GL lirait les acteurs et actions d'un évènement qu'il ne gère pas.
- I-3 `EventContext` expose `slug`, `status`, `schedulePublished` à un simple inscrit sur un évènement brouillon ou archivé ; SEC-25 dit « nom et dates ». `SessionForHost.eventSlug` : même remarque.
- I-4 `openSessionRegistrations` / `closeSessionRegistrations` (audience `host`) renvoient **`SessionForManager`** : l'animateur reçoit `registrationCount`, `attendeeMessage`, `proposalId`, `visible`, alors qu'une opération = une audience (SEC-05) et que `getSession` lui est refusé. Aucune coordonnée, mais la classe de sortie est trop riche : `SessionForHost` conviendrait.
- I-5 `HostedEvent` n'a aucun identifiant pour un évènement non géré : les lignes ne sont pas distinguables côté client (sans effet sur la sécurité).
- I-6 **Acteurs manquants** dans `Actor.php` : (a) AD **et** organisateur autorisé — ORGANIZER n'a pas `ROLE_ADMIN`, donc le cas positif de ROL-03 / LIEU-11 n'est jamais exercé ; (b) GE aussi GL ou organisateur d'un autre lieu — seul SA réussit `changeEventVenue` ; (c) GL aussi GE d'un évènement accueilli — `HostedEvent.managed = true` et `eventId` jamais vus.
- I-7 Les `DELETE` déclarent une classe de sortie dans le contrat (« Sortie : `VenueForManager` ») ; les brouillons attendent **204 sans corps**.
- I-8 `matrix/invitation.yaml` demande à chaque domaine d'ajouter « les mêmes opérations » dans son fichier, mais `testEveryRouteIsInTheMatrixOrJustified` interdit un `operationId` dans deux fichiers. Les invitations de gestionnaire de lieu, d'organisateur autorisé et de gestionnaire d'évènement n'ont donc pas de ligne ici.
- I-9 `duplicateVenue` : un GL sans `ROLE_ADMIN` reçoit 404 sur un lieu qu'il gère (effet de `Deny::AS_NOT_FOUND`) ; 403 serait plus lisible.

## Limites de l'outillage de matrice (C1) rencontrées

- O-1 **Réponse binaire** : `ApiTester::json()` lève une exception sur un corps non JSON → `getFile` et `exportEventSchedule` ne peuvent pas réussir une case 2xx.
- O-2 **Multipart** : l'exécuteur pose l'en-tête mais n'envoie aucun fichier → `uploadVenueFile`, `uploadEventFile` ne peuvent pas atteindre 201.
- O-3 **Une requête par opération** (`MatrixWorld::set` refuse de redéfinir un nom) : impossible de viser deux objets avec la même opération. Tests ciblés à écrire : `getFile` sur une couverture (publique si et seulement si l'évènement est publié), un logo de badge (GE seulement), le logo d'instance ; plan du lieu B demandé sous le slug de l'évènement A ; références croisées SEC-07.
- O-4 **Champs par acteur, pas par état** : un champ nul étant omis, une opération dont un champ n'apparaît que dans un état ne peut pas le lister. `getPublicSession` sur une séance annulée (`cancellationReason`) n'est donc pas une case ; l'état « séance annulée » est couvert par les deux listes publiques.
- O-5 **409 non vérifié** : l'absence d'effet n'est contrôlée que pour 401, 403, 404.
- O-6 `session.yaml` est pris par les sessions d'authentification : le fichier des séances s'appelle `event-session.yaml`.
