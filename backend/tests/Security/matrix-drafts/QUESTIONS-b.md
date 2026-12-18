# Questions, incohérences et tests ciblés — brouillons MX-b

Domaines : Activity, Proposal, Registration, Volunteer, Badge. Chaque question est marquée
`À TRANCHER (Q-bNN)` dans les fichiers ; la valeur écrite est toujours la plus restrictive.
Références : FS = `docs/FUNCTIONAL-SPECS.md`, SEC = `docs/SECURITY.md`, CONTRAT = `docs/API-CONTRACT.md`.

## 1. Questions à trancher

| Id | Question | Valeur retenue | Fichiers |
|---|---|---|---|
| Q-b01 | Le SA agit-il « à la place » d'une personne sur ses objets propres (`ACTIVITY_HOST`, `ACTIVITY_HOST_REMOVE`, `PROPOSAL_OWN`, `REGISTRATION_OWN`, `VOLUNTEER_OWN`, `SHIFT_WISH_OWN`, `SHIFT_ASSIGNMENT_OWN`) ? FS §3.2 lui donne ✔ sur « Activités et propositions : créer, modifier, retirer » ; CONTRAT §2.2 ne l'accorde pas ; ROL-06 interdit l'usurpation. | SA = 404 | activity, proposal, registration, volunteering |
| Q-b02 | Code d'une écriture de gestionnaire (ou de RE, d'animateur) sur un objet d'un évènement **archivé**. Même question que Q-1 de MX-a. | 404 pour tous | tous les fichiers à état `event_archived` |
| Q-b03 | `submitProposal` avec l'activité d'autrui **et** propositions fermées : quel refus prime ? | 404 (référence croisée) | proposal |
| Q-b04 | `listProposableSlots` quand les propositions sont fermées : les propositions existantes « restent modifiables » (FS §4.7), mais la liste expose des créneaux d'un programme non publié à tout compte. | 404 | proposal |
| Q-b05 | Peut-on **placer** directement une proposition `envoyée` ? Le cycle écrit envoyée → retenue → placée ; PROP-07 liste « placer » pour la file des envoyées et retenues. | 409 `invalid_state` | proposal |
| Q-b06 | Sur un évènement **archivé**, l'animateur lit-il encore l'espace de sa séance (inscrits, bénévoles, demandes), et un RE son équipe ? SEC-25 ne laisse à AN et BE que « leurs propres objets (inscription, candidature, proposition) » ; rien pour RE. | 404 pour AN, CO_HOST et tous les RE ; 200 pour GE, SA | session-cancellation-request, attendee, shift-assignment, shift-wish, volunteer-request, volunteer, volunteer-team, volunteer-post, volunteer-shift |
| Q-b07 | `registerToSession` et `confirmRegistrationByLink` quand les inscriptions sont fermées ou la séance commencée : le contrat n'a aucun code 409 pour ces cas ; INS-01 dit « 404 ou refus ». | 404 | registration-public |
| Q-b08 | Une personne peut-elle **modifier ou annuler son propre objet** (inscription, candidature, souhait, affectation ; par compte ou par lien) quand l'évènement est dépublié ou archivé, ou le programme dépublié ? SEC-25 ne parle que de lecture. | refus 409 (objet connu de son titulaire) | registration, registration-public, volunteering, volunteering-public |
| Q-b09 | Code pour modifier ou annuler une inscription **déjà annulée** (ni `invalid_state` ni autre code n'est listé pour ces opérations). | 409 | registration |
| Q-b10 | Un RE lit-il le **nom affiché des responsables** d'équipe (`VolunteerTeamView.leads`) ? L'annexe B ne lui donne que le nom des bénévoles acceptés. | `leads` vide pour un RE | volunteer-team |
| Q-b11 | `createVolunteerPost` par un RE pour l'équipe d'un autre : 403 ou 404 ? | 404 | volunteer-post |
| Q-b12 | Un GE (ou SA) lui-même bénévole de son évènement : `getVolunteer` / `listEventVolunteers` sur **sa** fiche doivent omettre `internalNotes` (annexe B : « sauf sur sa propre fiche »), alors que le schéma est statique. Omission du champ, ou refus ? Aucun acteur de la liste fermée ne porte ce cas. | non couvert par la matrice — test ciblé exigé | volunteer |
| Q-b13 | Transitions d'affectation non écrites : retirer une affectation pointée ou absente ; pointer l'arrivée d'une affectation `absent` ; marquer absent une affectation `présent` ou `terminée`. | 409 `invalid_state` | shift-assignment |
| Q-b14 | La fenêtre ± 2 h de `hostCheckIn/OutShiftAssignment` s'applique-t-elle à GE, RE, SA passant par cette route ? | oui (409 hors fenêtre pour tous) | shift-assignment |
| Q-b15 | Une candidature `refusée` ou `retirée` est-elle encore modifiable par son titulaire (coordonnées, souhaits) ? | 409 | volunteering |
| Q-b16 | `listSelfServiceShifts` pour une candidature non acceptée : liste vide ou refus ? Les créneaux en libre-service peuvent appartenir à des postes internes (DEC-26). | 404 hors état `acceptée` et hors évènement publié | volunteering |
| Q-b17 | Après désistement, les consignes du poste restent-elles dans la réponse (`instructions`) ? BENO-R4 : consignes pour les bénévoles **affectés**. | absentes | volunteering, volunteering-public |
| Q-b18 | `attachVolunteeringByLink` : un compte **autre** que celui de l'adresse de la fiche, porteur du lien, peut-il rattacher la fiche ? SEC-22 parle du « titulaire » sans exiger l'égalité d'adresse. | non : 403 (comme `acceptInvitation`) | volunteering |
| Q-b19 | `listPublicVolunteerPosts` une fois les candidatures fermées (les bénévoles existants peuvent encore proposer une plage, BEN-07). | 404 | volunteering-public |
| Q-b20 | Confirmer une candidature (lien valable 7 jours) après la fermeture des candidatures. | 409 `applications_closed` | volunteering-public |
| Q-b21 | `requestVolunteerDeletionByLink` : accepté quel que soit l'état de l'évènement ? ouvert aux fiches d'origine publique ou seulement aux fiches manuelles ? (voir aussi CONTRAT §7, point 1) | 202 dans tous les états, testé sur une fiche manuelle | volunteering-public |
| Q-b22 | Générer un PDF de badges (aucune écriture hors journal) sur un évènement archivé. | 404 | badge-type |

## 2. Incohérences relevées entre FS, SECURITY et CONTRAT

| Id | Constat |
|---|---|
| I-b01 | **SA et objets « soi »** : FS §3.2 (✔ pour SA) contre CONTRAT §2.2 (animateur seul) — voir Q-b01. Le socle fait passer le SA d'office dans `ObjectVoter` : les voters `*_OWN` et `ACTIVITY_HOST*` devront l'exclure (`superAdminMayOverride()`) si la valeur restrictive est confirmée. |
| I-b02 | **Liens signés** : la règle générale « objet confidentiel = 404 » ne s'applique pas ; le socle répond **400 `invalid_token`** pour un jeton inconnu, expiré, révoqué ou d'un autre usage. Réponse unique (rien n'est révélé), mais hors des codes prévus par SEC §3 et non couverte par le contrôle « refus sans effet ». |
| I-b03 | **Exports bénévoles sous `EVENT_MANAGE`** : `exportEventVolunteers` et `exportVolunteerPlanning` (lectures) exigent `EVENT_MANAGE`, refusé sur un évènement archivé, alors que `exportEventRegistrations` et `exportEventSchedule` sont sous `EVENT_READ`. Un GE ne peut donc plus exporter ses bénévoles après archivage. |
| I-b04 | **`PublicVolunteerPost`** expose `teamName` et `locationFullName` ; BENO-R4 limite le formulaire public à « nom, description publique, horaires des créneaux ». Exclus de la liste de champs. |
| I-b05 | **`BadgeEntryForManager.lastGeneratedAt`** relève de BADGE-07 (R2). Exclu. |
| I-b06 | **`MyProposal.suggestions[].conflict`** : la classe de suggestion est partagée avec `ProposalForManager` ; l'indication de conflit (PROP-07, gestionnaire) révélerait à l'animateur l'occupation d'un programme non publié. Exclu côté animateur. |
| I-b07 | **`registerToSession`** : le contrat ne liste aucun conflit pour « inscriptions fermées », « séance commencée », « accès libre », « séance annulée » (INS-01) — voir Q-b07. |
| I-b08 | **`VolunteerTeamView.leads`** est servi à l'audience `lead` alors que l'annexe B ne donne pas au RE le nom des responsables — voir Q-b10. |
| I-b09 | **Notes internes sur sa propre fiche** (annexe B, FS §3.2) contre schéma statique (SEC-05) — voir Q-b12. |
| I-b10 | **`SHIFT_ASSIGNMENT_HOST_CHECK`** place la fenêtre ± 2 h dans la description de la règle d'accès alors qu'un conflit `outside_check_window` existe : refus 404 (voter) ou 409 (processor) ? 409 retenu (le code de conflit existe). |
| I-b11 | **DELETE** : CONTRAT §1 dit 204, mais la colonne « Sortie » des suppressions nomme une classe. 204 sans corps retenu. |
| I-b12 | **Statuts** : `placeProposal`, `createVolunteerShiftFromSession`, `duplicateVolunteerShift`, `duplicateBadgeType` déclarent 201 dans le code ; `acceptShiftWish` crée une affectation mais répond 200. Valeurs du code reprises. |

## 3. Cas hors du format de la matrice (tests ciblés exigés)

Une ligne = une requête par opération : ces cas ne peuvent pas s'écrire dans les fichiers.

1. **Contenu des collections restreintes** : RE ne reçoit que son équipe dans `listVolunteerTeams`,
   `listVolunteerPosts`, `listVolunteerShifts`, `listShiftWishes`, `getVolunteerCoverage` ;
   `VolunteerForLead.wishes` limité aux postes de son équipe ; `listAcceptedVolunteers` sans
   candidature non acceptée ; `listMy*` sans objet d'autrui ; `listProposableSlots` sans créneau pourvu.
2. **Cas symétriques** : RE sur un objet de l'équipe A2 (`postA2`) ; GE sur chaque objet de
   l'association B ; GE_OTHER_VENUE sur ceux de A (couvert) et inversement.
3. **Références croisées (SEC-07)** dans les corps : activité d'autrui (`submitProposal`, couvert
   pour AN_OTHER), séance de B (`createVolunteerShiftFromSession`, `updateVolunteerShift`), fiche de
   B (`assignVolunteer`), poste interne ou de B (`addMyShiftWish`, `applyAsVolunteer`), créneau de B
   (`acceptShiftWish`, `selfAssignToShift`, `placeProposal`), poste de B
   (`fulfilVolunteerRequest`, `duplicateVolunteerShift`), équipe d'un autre (`updateVolunteerPost`
   par un RE), entrées d'un autre type (`generateBadgesPdf`), `logoId` d'un autre évènement,
   `userId` non inscrit (`cancelRegistrantRegistrations`, `createRegistrationBlock` : ne doit pas
   servir d'oracle d'existence de compte).
4. **GE lui-même bénévole** (Q-b12) et **co-animateur invité qui n'a pas accepté** (aucun droit).
5. **Journalisation** : `getVolunteerContact` par un RE, exports, génération de badges, actions du SA.
6. **`X-Offline-Cache: deny`** sur toutes les sorties d'audience gestionnaire et `getVolunteerContact`.
7. **Lien de gestion après annulation, après rattachement à un compte, après « renvoyer un lien »**
   (révocation, SEC-17) ; réponse par lien sans autre donnée du même e-mail.
8. **Réponses identiques** sans session, que l'adresse ait ou non un compte, une inscription ou une
   candidature (`registerToSession`, `applyAsVolunteer`, `recoverRegistrationLinks`).
9. **Conflits propres** non exercés ici : `last_host`, `has_dependents` (équipe, poste, fiche),
   `provided_type`, `request_limit`, `wish_limit`, `shift_full`, `badge_limit`, `generation_busy`.
