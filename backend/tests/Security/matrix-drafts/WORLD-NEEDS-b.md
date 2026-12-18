# Monde de référence — besoins des brouillons MX-b

Domaines : Activity, Proposal, Registration (C3b), Volunteer (C4), Badge (C5). Complète
`WORLD-NEEDS.md` (MX-a), dont je réutilise `locationRoomA`, `timeSlotEmptyA`, `eventADay1`,
`sessionA`, `sessionOtherA` et les réglages de `eventA`. Tout objet « A » a son symétrique « B »
(association B : `eventB`, `teamB`), même quand seul le A est cité par un fichier.

## 1. Règles générales

1. **Versions** : tout objet cité avec `version: 1` dans un corps doit avoir la version 1 dans
   **tous** les états du fichier (poser les états sans incrémenter la version, ou la remettre à 1).
2. **Champs facultatifs** : un champ nul est omis de la sortie et compte alors comme « manquant ».
   Les objets de référence renseignent donc **tous** les champs facultatifs, sauf ceux que la ligne
   de matrice exclut explicitement (commentaire de la ligne). Quand un champ ne dépend que de
   l'état (`arrivedAt`, `decidedAt`, `cancellationReason`…), un second objet du monde le fournit
   dans les listes (voir §4, objets « Old », « Done », « Past », « CancelledByOrg »).
3. **Dates** : `eventA` commence dans 30 jours (socle). Sauf mention, séances et créneaux bénévoles
   sont au jour 1 de `eventA`.
4. **Liens signés** : les jetons sont déposés comme valeurs (`$world->set('…Token', $token)`).
5. **Débit** : les limiteurs (formulaires publics, essais de jeton invalides : 10 par heure et par
   adresse, PDF : 10 par heure et par compte, e-mails vers adresses non vérifiées) doivent être
   remis à zéro entre deux acteurs d'une même case, sinon les cases publiques et par lien
   répondent 429 après quelques acteurs.

## 2. Rattachement des acteurs

| Acteur | Rattachement attendu par mes fichiers |
|---|---|
| AN | Créateur et animateur de `activityA` ; `SessionHost` de `sessionA`. |
| CO_HOST | `ActivityHost` de `activityA` (ligne `activityHostCoA`) et `SessionHost` validé de `sessionA`. |
| CO_HOST_PENDING | **Divergence avec MX-a (à harmoniser)** : ici, il a **accepté** l'invitation de co-animateur après le placement de `sessionA` → il est `ActivityHost` de `activityA` mais **pas** `SessionHost` (demande `host_added` ouverte, PROP-14). C'est le cas « non validé » : droits sur l'activité et la proposition, aucun sur la séance, ses inscrits et ses bénévoles. MX-a a retenu « invité, non accepté » (aucune ligne). Si ce second sens est gardé, CO_HOST_PENDING passe à 404 dans `activity.yaml` et `proposal.yaml` (retirer l'acteur des ancres `hosts` / `own`), rien d'autre ne change. |
| AN_PENDING | Anime `activityPendingA` (proposition `envoyée` à `eventA`) et `activityDeclinedA` (proposition `refusée`) ; aucune séance. |
| AN_OTHER | Anime `activityOtherA`, placée en `sessionOtherA` (même évènement). |
| PA_OWNER | Titulaire de `registrationA` (confirmée, `sessionA`) et de `registrationCancelledByOrgA`. |
| PA_OTHER | **Divergence avec MX-a (à harmoniser)** : ici, inscription confirmée `registrationOtherA` à la **même** séance `sessionA` (participant sur l'inscription d'un autre, même séance). Si PA_OTHER est inscrit ailleurs, sa case de `registerToSession` (`default`) passe de 409 à 201. |
| BE_ASSIGNED | Titulaire de `volunteerA` (acceptée). |
| BE_UNASSIGNED | Titulaire de `volunteerUnassignedA` (acceptée, aucune affectation, souhait `wishA`). |
| BE_PENDING, BE_DECLINED | Candidatures `en attente` / `refusée` à `eventA`. |
| BE_OTHER_EVENT | Candidature acceptée et affectée à `eventB` (symétrique de `volunteerA`). |
| RE_VOLUNTEER | Responsable de `teamA` **et** titulaire d'une candidature acceptée à `eventA` (`volunteerOfReA`, avec notes internes), affectée et pointée (`assignmentDoneA`). |
| USER | Aucun lien, mais son adresse (`user@matrix.test`) est celle de la fiche manuelle `volunteerManualA`. |
| FORMER_MANAGER | Ancien gestionnaire de `eventA` (comme MX-a). |
| LINK_VALID / LINK_OTHER / LINK_EXPIRED | Anonymes ; les jetons sont donnés par `request.actors` (§5). |

## 3. Activités, propositions, séance

| Nom | Description |
|---|---|
| `activityA` | Activité de AN ; tous les champs facultatifs renseignés ; animateurs AN, CO_HOST, CO_HOST_PENDING. |
| `activityHostCoA` | Ligne `ActivityHost` de CO_HOST sur `activityA`. |
| `proposalA` | Proposition de `activityA` à `eventA`, **placée** (→ `sessionA`), version 1 ; `message` et `organizerMessage` renseignés ; 2 suggestions : `timeSlotEmptyA` et une plage libre avec `locationRoomA`. |
| `activityUpdateRequestA` | Demande ouverte, nature `content`, (`activityA`, `eventA`) : nom, description, type et public visé proposés tous renseignés. |
| `activityUpdateRequestHostA` | Demande ouverte, nature `host_added` (CO_HOST_PENDING), même activité, même évènement. |
| `activityUpdateRequestDecidedA` | Demande déjà acceptée (`decidedAt`), même activité. |
| `activityPendingA`, `activityDeclinedA`, `activityOtherA` | Voir §2. |
| `cancellationRequestA` | Demande d'annulation **ouverte** de `sessionA`, par AN, avec motif. |
| `cancellationRequestOldA` | Demande d'annulation de `sessionA` déjà **refusée** (`decisionMessage`, `decidedAt`). |
| `volunteerRequestA` | Demande de bénévoles **ouverte** sur `sessionA`, par AN (nombre, consignes). |
| `volunteerRequestOldA` | Demande déclinée sur `sessionA` (`decisionMessage`). |
| `volunteerRequestDoneA` | Demande transformée en créneau (`shiftId`). |

`timeSlotEmptyA` doit être « proposable » et rester vide dans tous les états de `proposal`.

## 4. Inscriptions, bénévolat, badges

| Nom | Description |
|---|---|
| `registrationA` | PA_OWNER, `sessionA`, confirmée, effectif 2, un accompagnant, non pointée, version 1. |
| `registrationOtherA` | PA_OTHER, `sessionA`, confirmée. |
| `registrationCancelledByOrgA` | PA_OWNER, `sessionOtherA`, annulée par l'organisation avec motif. |
| `registrationLinkA` | Sans compte, `link-valid@matrix.test`, `sessionA`, confirmée, effectif 2. |
| `registrationPendingA` | Sans compte, `sessionA`, à confirmer, échéance dans 15 minutes. |
| `registrationManualA` | Ajout manuel par GE avec `manualContact`. |
| `registrationBlockA` | Blocage de l'adresse `bloque@matrix.test` sur `eventA`. |
| `registrationBlockUserA` | Blocage d'un compte dédié hors acteurs sur `eventA` (`userId`, `displayName`). |
| `teamEmptyA` | Équipe de `eventA` sans poste ni responsable. |
| `teamLeadA` | Ligne `TeamLead` de RE sur `teamA` (créée par le socle : à nommer). |
| `postA` | Poste de `teamA`, **proposé au public**, localisé (`locationRoomA`), description publique, consignes, compétences ; version 1. |
| `postA2` | Poste **interne** de `teamA2`, avec un créneau et une affectation (contenu réservé à RE_OTHER). |
| `postNoTeamA` | Poste public sans équipe. |
| `postEmptyA` | Poste de `teamA` sans créneau. |
| `shiftA` | Créneau de `postA`, jour 1, lié à `sessionA`, minimum 1, maximum 4, pas en libre-service, version 1. |
| `shiftSelfA` | Créneau de `postA` « ouvert au libre-service », non complet, sans recoupement avec `shiftA`, dans les disponibilités de `volunteerA`. |
| `shiftWishA` | Créneau de `postA` visé par `wishA`, non complet. |
| `shiftFreeA` | Créneau de `postA` sans affectation ni souhait. |
| `shiftPastA` | Créneau de `postNoTeamA` déjà passé (montage). |
| `volunteerA` | BE_ASSIGNED, acceptée, origine publique ; e-mail, téléphone, compétences, message, disponibilités, commentaire, **notes internes** ; version 1. |
| `assignmentA` | `volunteerA` sur `shiftA`, `affectée`, posée par un gestionnaire, non pointée, version 1. |
| `assignmentPastA` | `volunteerA` sur `shiftPastA`, `terminée` (`arrivedAt`, `leftAt`). Hors de toute équipe : ne donne aucun droit de contact à un RE. |
| `wishMineA` | Souhait `à traiter` de `volunteerA` : plage proposée sur `postA`, avec commentaire. Seul lien « souhait » de `volunteerA` avec l'équipe A. |
| `wishAcceptedMineA` | Souhait `accepté` de `volunteerA` sur un créneau existant de `postNoTeamA` (`shiftId`). |
| `volunteerUnassignedA` | BE_UNASSIGNED, acceptée, aucune affectation ; disponible sur `shiftA`. |
| `wishA` | Souhait `à traiter` de `volunteerUnassignedA` sur `shiftWishA`, avec commentaire. |
| `volunteerOfReA`, `assignmentDoneA` | Fiche de RE_VOLUNTEER ; affectation `terminée` sur `shiftA` (fournit `arrivedAt`, `leftAt` aux listes). |
| `volunteerLinkA` | Sans compte, origine publique, **acceptée**, tous champs renseignés ; `wishLinkA` (à traiter, `postA`) ; `assignmentLinkA` (affectée, non pointée, poste avec consignes et emplacement). |
| `volunteerUnconfirmedA` | Sans compte, à confirmer (7 jours), tous champs renseignés, un souhait. |
| `volunteerManualA` | Créée à la main par GE, e-mail `user@matrix.test`, téléphone, compétences ; aucun compte, aucune affectation. |
| `volunteerLinkB` | Symétrique de `volunteerLinkA` à `eventB`. |
| `badgeTypeA` | Type libre « STAFF » de `eventA`, sans logo, version 1, ≥ 2 entrées dont un doublon. |
| `badgeEntryA` | Entrée manuelle de `badgeTypeA`, avec ligne secondaire, version 1. |
| `badgeTypeVolunteerA` | Type fourni « Bénévole » de `eventA`. |

## 5. Valeurs

| Nom | Valeur |
|---|---|
| `freeStartsAt`, `freeEndsAt` | Plage d'une heure, jour 1 de `eventA`, incluse dans l'évènement, libre de tout créneau sur `locationRoomA`, de tout créneau bénévole de `postA`, et de toute affectation de `volunteerA`, `volunteerUnassignedA`, `volunteerLinkA`. |
| `availStartsAt`, `availEndsAt` | Plage de disponibilité couvrant tout le jour 1. |
| `shiftAStartsAt`, `shiftAEndsAt` | Horaires actuels de `shiftA`. |
| `unknownLinkToken` | Jeton bien formé (longueur valide), jamais émis. |
| `registrationManageToken` | Lien de **gestion** valide de `registrationLinkA`. |
| `registrationExpiredToken` | Lien de gestion **expiré** de `registrationLinkA`. |
| `registrationRevokedToken` | Ancien lien de gestion de `registrationLinkA`, **révoqué** (« renvoyer un nouveau lien »). |
| `registrationConfirmToken` | Lien de **confirmation** valide de `registrationPendingA`. |
| `registrationConfirmExpiredToken` | Lien de confirmation expiré (plus de 15 minutes) d'une autre demande. |
| `volunteerManageToken` | Lien de gestion valide de `volunteerLinkA`. |
| `volunteerExpiredToken`, `volunteerRevokedToken` | Liens de gestion expiré / révoqué de `volunteerLinkA`. |
| `volunteerConfirmToken` | Lien de confirmation valide de `volunteerUnconfirmedA`. |
| `volunteerConfirmExpiredToken` | Lien de confirmation expiré (plus de 7 jours). |
| `volunteerManualToken` | Lien envoyé à l'adresse de `volunteerManualA` (rattacher / demander la suppression). |
| `volunteerLinkTokenB` | Lien de gestion valide de `volunteerLinkB`. |

## 6. États (`applyState`)

| Ressource | État | Effet |
|---|---|---|
| `activity` | `no_dependents` | `proposalA` retirée, `sessionA` supprimée : `activityA` n'a ni proposition non retirée ni séance. |
| `activity-update-request` | `decided` | `activityUpdateRequestA` acceptée. |
| `proposal` | `submitted`, `shortlisted`, `declined`, `withdrawn` | État de `proposalA` ; `sessionA` n'existe pas. |
| `proposal` | `proposals_closed` | Date limite des propositions de `eventA` passée **et** `proposalA` envoyée. |
| `session-cancellation-request` | `decided` | `cancellationRequestA` refusée ; plus aucune demande ouverte sur `sessionA`. |
| `session-cancellation-request`, `registration`, `registration-public` | `session_started` | `sessionA` a commencé (non terminée). |
| `registration-public` | `registrations_closed` | Inscriptions de `sessionA` fermées. |
| `registration-public` | `session_full` | Jauge de `sessionA` atteinte, places de `registrationPendingA` comprises. |
| `registration-public` | `session_hidden`, `schedule_unpublished` | `sessionA` masquée ; programme de `eventA` dépublié. |
| `registration` | `cancelled` | `registrationA` annulée par son titulaire. |
| `attendee` | `hosts_cannot_manage` | Réglage EVT-05 de `eventA` = non (même effet que `host_management_off` de MX-a). |
| `volunteer` | `pending`, `declined` | État de `volunteerA` ; en `pending`, ses affectations non pointées sont retirées. |
| `volunteer-contact` | `no_team_link` | `wishMineA` supprimé : `volunteerA` n'a plus, sur l'équipe A, que `assignmentA` (gestionnaire, non pointée). |
| `shift-wish` | `decided` | `wishA` décliné. |
| `shift-wish` | `volunteer_not_accepted` | `volunteerUnassignedA` en attente. |
| `shift-assignment` | `in_progress` | `shiftA` (et `sessionA`) en cours maintenant ; `assignmentA` affectée. |
| `shift-assignment` | `present`, `done`, `absent` | Comme `in_progress`, `assignmentA` dans cet état (pointée par un gestionnaire). |
| `shift-assignment` | `removed` | `assignmentA` retirée par un gestionnaire. |
| `volunteer-request` | `decided` | `volunteerRequestA` déclinée. |
| `volunteering` | `pending`, `declined`, `withdrawn` | État de `volunteerA` (affectations retirées / désistées ; en `withdrawn`, souhaits retirés). |
| `volunteering` | `checked_in` | `assignmentA` à l'état `présent`. |
| `volunteering-public` | `applications_closed` | Date limite des candidatures de `eventA` passée. |
| plusieurs | `event_draft`, `event_archived` | `eventA` dépublié / archivé, objets conservés, versions inchangées. |

## 7. Outillage (demandes au chantier C1)

1. **Champs facultatifs par état** : `fields` ne varie pas selon l'état et tout champ absent est
   « manquant ». Une syntaxe `champ?` (permis, non exigé) ou des `fields` par état éviterait les
   objets de complément du §4.
2. **Multipart** : l'exécuteur ne sait pas joindre un fichier ; `importBadgeEntries` est en
   `awaiting`. Besoin : `request.file: { name, content }`.
3. **Réponses non JSON** (PDF, CSV) : vérifier que `json()` renvoie un tableau vide sans erreur, et
   contrôler au moins le type de contenu (`text/csv`, `application/pdf`).
4. **Corps `{}`** : un corps vide est encodé `[]` ; les opérations dont tous les champs sont
   facultatifs en dépendent.
5. **Code 400 des liens signés** : les contrôles « refus sans effet » ne portent que sur
   401 / 403 / 404 ; un jeton refusé (400 `invalid_token`) n'est donc pas vérifié « sans écriture »
   (le compteur d'essais écrit de toute façon).
6. **Contenu des collections filtrées** : la matrice ne compare que les noms de champs. Les
   restrictions « son équipe seulement » exigent des tests ciblés (liste dans `QUESTIONS-b.md` §3).
