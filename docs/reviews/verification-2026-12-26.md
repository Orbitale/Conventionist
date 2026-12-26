# Vérification du 26/12/2026 : sécurité et conformité

Sept agents ont contrôlé l'application, chacun sur son périmètre : trois tests d'intrusion et quatre
contrôles de conformité à `FUNCTIONAL-SPECS.md`. Ils n'ont pas modifié le code. Sauf mention « lu »,
chaque constat a été reproduit par l'agent qui le signale. **Aucun de ces écarts n'est encore corrigé**,
sauf l'option `replaceState` dépréciée citée par SPU-11.

## 1. Tests d'intrusion

**Aucune faille trouvée** par les trois tests.

| Périmètre | Attaques essayées |
|---|---|
| Droits et sessions | accès aux objets d'autres comptes, élévation de rôle, requêtes forgées, échange de jetons entre site et application, énumération de comptes, ré-authentification, limites de tentatives |
| Logique métier et API | jauge, champs interdits, injections HTML, CSV et PDF, images piégées, entrées malformées |
| Navigateur et Tauri | scripts injectés, redirections, fuite de jetons, traversée de routes, encadrement du site, cache hors ligne ; coquille Tauri relue dans le code, non attaquée |

Deux remarques mineures, sans risque pour les données :

- **HAP-01 (robustesse)** : dans `RegistrationProcessor.php`, l'e-mail de confirmation part après
  l'enregistrement. Si la file d'envoi est en panne, l'inscription existe mais la personne reçoit une
  erreur et aucun lien.
- **HAC-01 (ergonomie)** : un lien `mailto:` dont l'encodage n'est pas en UTF-8 est retiré. C'est un
  choix prudent, à conserver.

Une fuite d'information a en revanche été trouvée par un contrôle de conformité, et confirmée dans le
code : **SPC-02**, le changement d'e-mail révèle si une adresse a un compte.

**Non couvert** : Android et iOS en fonctionnement, en-têtes d'un serveur déployé, `cargo audit`,
isolation entre deux gestionnaires attaquée en direct. Le super-administrateur et sa double
authentification n'ont pas été attaqués en direct ; la suite de sécurité et la matrice les testent.

## 2. Conformité : 37 écarts

| Gravité | Nombre | Constats |
|---|---|---|
| Critique | 0 | |
| Élevée | 1 | SPU-01 |
| Moyenne | 13 | SPC-01 à 04, SPP-01, SPP-02, SPA-01 à 03, SPU-02 à 05 |
| Faible | 23 | les autres |

Ordre de correction conseillé : SPC-02 (fuite d'information), SPU-01 (hors ligne inutilisable dans
« Mon espace »), SPP-01 (erreur 500 et chevauchement), SPP-02 (message faux), puis les autres.

### À trancher avant de corriger

- **Inscription non confirmée** : la spécification l'efface « à l'échéance » (15 minutes) ; le code
  attend la mort du lien, 24 h au plus.
- **Candidature confirmée après la fermeture** : elle est refusée, alors que l'e-mail annonce 7 jours.
- **SPC-03** : écrire le motif et le nouvel horaire à une personne sans compte, ou garder la réserve
  de SEC-29 et la préciser dans la spécification.
- **SPA-06** et **SPU-10** : portée exacte de BEN-04 et d'A11Y-07.

## 3. Tests lancés

| Suite | Résultat |
|---|---|
| Matrice de droits | 915 réussis |
| Sécurité, hors matrice | 262 réussis |
| Comptes, instance, démonstration, contrat | 59, 44, 32 et 5 réussis |
| Lieux, évènements, programme | 234 réussis |
| Participation (5 suites) | 230 réussis |
| Concurrence | 11 (participation) et 8 (plans, créneaux) réussis |
| Vitest | 524 réussis |
| Tauri | 67 réussis |
| Playwright, `chromium-desktop` seulement | 190 réussis, 3 ignorés |

Tout passe : ces tests ne couvrent donc pas les écarts ci-dessous. Non vérifiés : Firefox, WebKit,
mobile, zoom à 200 %, installation Docker.

## 4. Détail des écarts

### Comptes, rôles, instance

#### SPC-01 — La fiche de compte affirme à tort qu'un gestionnaire ne gère rien — moyenne — INST-05 — reproduit
Un administrateur crée un lieu et un évènement (il en est gestionnaire, ROL-02). Le SA ouvre
`/fr/manage/instance/users/<id>` : « Ce compte ne gère aucun lieu ni évènement, ne dirige aucune
équipe et n'anime aucune activité. » (`pw/shots/fiche.png`)
Cause : seuls `backend/src/State/Activity/ActivityAccountHooks.php:141` et
`backend/src/State/Volunteer/VolunteerAccountHooks.php:99` fournissent des relations.
`State/Event/EventAccountHooks.php` et `Domain/Venue/Account/VenueAccountData.php` n'implémentent pas
`AccountRelationsProvider`. L'interface et les textes (`venue_manager`, `event_manager`,
`authorized_organizer`) sont déjà prêts. Aucun test ne couvre ces relations.
Correction : implémenter l'interface dans ces deux classes ; tester un compte GL + GE + organisateur.

#### SPC-02 — Le changement d'e-mail révèle si une adresse a un compte — moyenne — CPT-04, SEC-24 — reproduit
La réponse HTTP est identique (202), mais l'effet observable ne l'est pas : le demandeur reçoit à SA
propre adresse « Changement d'adresse e-mail demandé » si l'adresse visée est libre, et rien si elle a
un compte vérifié. Tout compte connecté peut donc tester des adresses (10 par heure et par compte).
Cause : `backend/src/Account/Profile/EmailChange.php`, `request()` : retour anticipé avant l'envoi à
l'ancienne adresse. `ProfileTest::testEmailChangeToATakenAddressAnswersIdentically` ne vérifie que la
réponse et l'absence d'e-mail à l'adresse prise.
Correction : envoyer l'e-mail d'annulation (et émettre son jeton) dans les deux cas ; compléter le test.

#### SPC-03 — Un inscrit sans compte ne reçoit ni motif, ni nouvel horaire — moyenne — NOTIF-04, PROG-09, INS-08 — reproduit (annulation de séance), lu (déplacement, annulation d'une inscription)
Inscription sans compte confirmée par lien, puis séance annulée avec motif : l'e-mail dit seulement
« a été annulée ». Pour un déplacement, le gabarit ne donne ni horaire, ni lieu, ni motif, ni lien.
Avec un compte, tout y est.
Cause : `backend/src/State/Registration/RegistrationMailer.php`, `notify()` / `toAddress()` : toute
personne sans compte est traitée comme une adresse non vérifiée (`MailTemplate::UNVERIFIED_PARAMETERS`).
Nuance : SEC-29 interdit le texte d'un tiers vers une adresse *dont la possession n'est pas prouvée* ;
ici elle l'est (lien suivi). La restriction reste juste pour les ajouts manuels. L'horaire et le lieu ne
sont pas du texte de tiers. À arbitrer : enrichir l'e-mail, ou écrire l'exception dans la spécification.

#### SPC-04 — Supprimer son compte à moins de 24 h d'un créneau ne prévient pas immédiatement — moyenne — NOTIF-06, CPT-06 — reproduit
Bénévole affecté le lendemain à 8 h. « Me désister » : le gestionnaire reçoit aussitôt « Désistement de
dernière minute ». « Supprimer mon compte » : aucun e-mail immédiat ; il reste le résumé groupé.
Cause : `backend/src/State/Volunteer/VolunteerAccountHooks.php`, `onAccountDeletion()` ignore la liste
rendue par `VolunteerApplications::withdraw()`, que `MyVolunteeringProcessor.php:133` exploite.
Correction : appeler `urgentResignation()` pour ces affectations, avant l'anonymisation du nom.

#### SPC-05 — Un gestionnaire qui supprime son compte disparaît sans avis ni trace — faible — ROL-04, NOTIF-07, SEC-12 — reproduit (évènement), lu (lieu)
Le gestionnaire restant ne reçoit rien et le journal de l'évènement ne montre aucun retrait.
Cause : `EventAccountHooks::onAccountDeletion()` (DELETE direct) et `VenueAccountData::onAccountDeletion()`.
Correction : journaliser `event.manager.removed` / `venue.manager.removed` et envoyer `manager_removed`.

#### SPC-06 — E-mail trompeur lors d'une réinitialisation forcée — faible — INST-05, NOTIF-01 — reproduit
Le SA force la réinitialisation : l'ancien mot de passe est refusé (401), mais l'e-mail dit « Si vous
n'avez rien demandé, ignorez ce message : votre mot de passe reste inchangé ».
Cause : `UserAdministration::forcePasswordReset()` réutilise le gabarit `reset_password`.
Correction : gabarit propre (« un administrateur a invalidé votre mot de passe »), fr et en.

#### SPC-07 — Démonstration : « Mot de passe oublié ? » mène à une fonction bloquée — faible — CPT-09, DEMO-03 — reproduit
La page de connexion garde le lien ; après saisie : « Cette action est bloquée pour les comptes de
démonstration ». « Recevoir un nouveau lien de vérification » n'a pas d'usage non plus dans ce mode.
Cause : `(account)/account/(anonymous)/login/+page.svelte`, liste `.links` sans condition.
Correction : masquer les deux liens si `instance.info.demo`.

#### SPC-08 — Formulaires publics sans lien vers la politique de confidentialité — faible — RT-07 — reproduit
`/account/forgot-password` et `/account/resend-verification` : 0 lien vers `/privacy` dans toute la page.
L'usage de l'adresse est dit ; il manque le renvoi. Inscription, candidature, « retrouver mes
inscriptions » et création de compte sont conformes.
Cause : `frontend/src/lib/account/EmailRequest.svelte`.

#### SPC-09 — « Mes données » incomplet — faible — CPT-06 — lu
Absents du fichier : suggestions d'une proposition, demandes de bénévoles, d'annulation et de mise à jour
d'activité rédigées par le compte, message de décision reçu sur une candidature.
Cause : `ActivityAccountHooks::export()`, `VolunteerAccountHooks::export()`.

### Lieux, plans, évènements, programme

#### SPP-01 — moyenne — EVT-04, RT-01, PROG-R2/R3 — changer le fuseau d'un brouillon : 500 ou créneaux qui se chevauchent — REPRODUIT (T1)
1. Brouillon en UTC, 27-28 mars 2027 ; `POST /api/events/{id}/reschedule` vers `Europe/Paris`.
2. Avec un créneau 02:00–03:00 UTC le 28 : **HTTP 500**. `test.log` : violation `time_slot_check` (début = fin = 01:00Z). Rien n'est écrit.
3. Avec 01:30–02:30 et 03:00–04:00 sur le même stand : **HTTP 200**, puis 01:30+01:00→03:30+02:00 et 03:00+02:00→04:00+02:00. Deux créneaux se chevauchent en base, ce que PROG-R2 interdit partout ailleurs.
- En automne, le créneau testé (01:30–03:00) passe de 1 h 30 à 2 h 30 de durée réelle sans avertissement ; c'est cohérent avec « conserver l'heure locale ».
- Cause : `backend/src/State/Event/EventExtrasProcessor.php:217-229` applique `EventDays::keepLocalTime`, qui laisse PHP avancer une heure inexistante, sans revérifier durée ni chevauchement.
- Correction : après conversion, contrôler heure inexistante, fin > début et `OverlapRule` ; répondre 409 en nommant les créneaux, y compris en `dryRun`.
- Portée : seulement un brouillon ayant des créneaux de nuit un jour de changement d'heure.

#### SPP-02 — moyenne — EVT-06, EVT-14, RT-05 — « n'est plus en ligne » affiché alors que l'évènement est toujours publié — REPRODUIT (T2)
1. Évènement publié avec une inscription ; Réglages > Publication > Dépublier ; confirmer.
2. À la seconde confirmation (« 1 inscription »), **annuler**.
3. Notification : « « Festival … » n'est plus en ligne. » ; barre et serveur : `published`.
- Cause : `frontend/src/lib/events/PublicationPanel.svelte`, `retract()` : `if (!insist) return event;` puis `act()` affiche le succès. Le même code sert au retrait du programme (lu, non rejoué).
- Correction : distinguer l'abandon du succès. Test : l'e2e existant ne couvre que l'acceptation.

#### SPP-03 — faible — LIEU-06, LIEU-10, RT-03 — emplacement utilisé par un évènement archivé : ni désactivé, ni désactivation proposée — REPRODUIT (T3)
- `DELETE /api/locations/{id}` : 409, `blockers: []`, `hiddenCount: 1`, `archivedOnly: true`. L'emplacement reste actif.
- L'interface dit « 1 élément que vous ne pouvez pas consulter le bloque », alors que ce compte gère l'évènement archivé en question. Elle ne propose rien.
- Cause : `backend/src/Domain/Venue/Layout/LocationUsage.php:78-79` masque tous les évènements archivés ; `archivedOnly` n'est lu nulle part dans le frontend (`venues/conflicts.ts`, `LocationTree.svelte:249`), alors que le commentaire de `LocationProcessor.php` dit que « l'interface propose de le désactiver ».
- Contournement : le bouton Désactiver du même panneau existe.
- Correction : lire `archivedOnly`, dire « utilisé seulement par des évènements archivés » et proposer Désactiver.

#### SPP-04 — faible — RT-01 — aucun rappel du fuseau dans l'organisation quand l'appareil en a un autre — REPRODUIT (T4, navigateur à `America/Montreal`)
- Des heures sont affichées sans fuseau ni rappel sur : Programme (frise et liste), séance, version imprimable, inscriptions. L'en-tête de l'évènement, commun à toutes ces pages, donne aussi ses dates sans fuseau (capture T4). Aucun rappel non plus sur la page de série ni sur le planning bénévole.
- Rappel présent là où il y a un champ date-heure (créneau, dates), et prévu sur les pages publiques et de compte (`TimezoneNotice`, lu).
- Correction : `TimezoneNotice` dans l'en-tête commun de l'évènement.

#### SPP-05 — faible — RT-06, RT-08, LIEU-01 — « Mes lieux » s'arrête à 100 sans le dire — REPRODUIT (T10)
- 101 lieux créés : « Lieu 101 » absent, ni total, ni page suivante.
- Même appel borné à 100, lu seulement : plans d'un lieu (`venues/[id]/maps/+page.svelte:39`), évènements accueillis (`venues/[id]/+page.svelte:36`), menu « Évènement courant » (`manage/events/+layout.svelte:21`).
- Cause : `manage/venues/+page.svelte:23`. Correction : `fetchAll` (déjà utilisé ailleurs) et total. Cas rare en pratique.

#### SPP-06 — faible — PLAN-05, PLAN-08 — déplacement au clavier perdu si on applique un numéro ou recharge dans les 0,6 s — REPRODUIT (T5)
- Témoin : 3 flèches puis attente, x passe de 0,33 à 0,36. Mêmes flèches puis « numéro 9 » aussitôt : numéro enregistré, x **reste** à 0,36 au lieu de 0,39. Flèches puis rechargement immédiat : perdu aussi. Un lien interne ne perd rien.
- Cause : `frontend/src/lib/maps/MapEditor.svelte:479` attend `chain`, pas les minuteries `timers` ; `query.reload()` écrase ensuite le point local.
- Correction : vider les minuteries avant `applyNumber`, la renumérotation et le départ de la page.

#### SPP-07 — faible — PLAN-07, RT-04 — l'aperçu de renumérotation peut différer de ce qui est appliqué — REPRODUIT (T6)
- Aperçu : 0 changement. Un autre gestionnaire déplace un élément. Application avec la même `version` : 200, **2 numéros changés**.
- Cause : poser, déplacer ou numéroter un élément n'avance pas `venue_map.version`, seule contrôlée (`backend/src/Domain/Venue/Map/MapNumbers.php:138`).
- Correction : avancer la version du plan à chaque écriture d'élément, ou renvoyer une empreinte de l'aperçu.

#### SPP-08 — faible — RT-01 — l'API accepte des instants sans décalage — REPRODUIT (T1)
- `startsAt: "2027-03-27T10:00:00"` : 201, compris comme UTC (11:00 à Paris). `"28 March 2027 10:00"` : 201 aussi. Le contrat demande un « ISO 8601 avec décalage ».
- L'interface envoie toujours le décalage : seul un autre client est touché.
- Correction : imposer le format à la désérialisation (`DateTimeNormalizer::FORMAT_KEY`), sinon 422.

#### SPP-09 — faible — RT-01, PROG-03 — série de créneaux : heure répétée prise à la première occurrence sans demander — LU
- `backend/src/Domain/Schedule/SlotSeries.php:32-33` via `EventDays::localInstant` ; la page de série n'a pas de choix d'occurrence. RT-01 demande que l'interface pose la question. Elle le fait pour un créneau seul (vérifié, T9).

### Propositions, inscriptions, bénévolat, badges

#### SPA-01 — Affecter une personne qui avait souhaité ce créneau laisse son souhait « à traiter » (moyenne, reproduit)
- **Exigences** : BENO-06 (« pour un créneau existant choisi → affecter »), BENO-07, BENO-R5, BEN-06.
- **Étapes** : Paola souhaite « Buvette, mar. 26 janv. 12:00–16:00 » ; candidature acceptée ; le GE ouvre le créneau, où Paola figure en tête avec « Souhaite ce créneau », et clique « Affecter ». Réussite affichée. Ensuite :
  - « Souhaits » montre toujours sa demande à traiter ; « Accepter » → 409 `assignment_overlap`, « Une personne ne peut pas être à deux endroits en même temps ». La personne est en conflit avec sa propre affectation ;
  - « Mon bénévolat » montre la mission « Prévue » et le souhait identique « En attente » ;
  - la file ne se vide qu'en déclinant (ou si la personne retire son souhait). Reproduit avec Bastien : il reçoit « Nouvelle affectation : Accueil du public » puis « Souhait non retenu : Accueil du public » pour **le même créneau** (Mailpit).
- Même effet en libre-service (reproduit par l'API : souhait `pending`, affectation `assigned`).
- **Cause** : `ShiftAssigner::assign()` accepte un souhait facultatif, jamais fourni par `backend/src/State/Volunteer/ShiftAssignmentProcessor.php:119` ni `MyVolunteeringProcessor.php:185`. Aucun test ne couvre ce cas.
- **Correction** : dans `ShiftAssigner::assign`, si aucun souhait n'est fourni, chercher sous le verrou le souhait `pending` de cette personne sur ce créneau, le passer `accepted` et le lier à l'affectation (le retrait par un gestionnaire le remet alors à traiter, BENO-R5). Tests : affectation directe, libre-service, retrait.

#### SPA-02 — Après la fermeture des candidatures, un bénévole ne peut plus proposer de plage ni ajouter de souhait (moyenne, reproduit)
- **Exigences** : BEN-07 (« proposer une plage **après coup** »), BEN-05, BEN-02 (lien).
- **Étapes** : fermer les candidatures dans les réglages. `/account/volunteering/{id}` d'un bénévole accepté et `/link/volunteering#token=…` n'ont plus le bloc « Ajouter un souhait » (présent quand c'est ouvert), sans explication. L'API accepte pourtant la même action : `POST /me/volunteering/{id}/wishes` → 200.
- **Pas une limite voulue** : `backend/tests/Security/matrix/volunteering-public.yaml:37` note « gérer sa candidature ne dépend pas de l'ouverture (BEN-05, BEN-07) ».
- **Cause** : `frontend/src/routes/[locale=locale]/(account)/account/volunteering/[id]/+page.svelte:54` et `(site)/link/volunteering/+page.svelte:40` ne chargent les postes que si `volunteerApplicationsOpen` ; `listPublicVolunteerPosts` répond 404 une fois fermé (choix Q-b19), donc l'interface n'a pas de source.
- **Correction** : fournir les postes publics au titulaire d'une candidature (opération sous `/me/volunteering/{id}` et équivalent par lien, ou postes joints à la réponse), sans rouvrir l'opération anonyme. Nouvelle opération : règle d'accès, matrice, export OpenAPI.

#### SPA-03 — La file « Souhaits » mêle des candidatures non acceptées, y compris refusées (moyenne, reproduit)
- **Exigence** : BENO-06 (« souhaits d'un bénévole **accepté** »), BENO-05.
- **Étapes** (données d'exemple) : Éli Moreau, candidature en attente, est dans « Souhaits » avec « Accepter telle quelle ». Son état de candidature n'est pas affiché. « Accepter » → 409 `volunteer_not_accepted`. Après **refus** de sa candidature, le souhait reste `pending`, dans la file et dans le compteur « 3 souhaits de créneau » de la couverture, sans pouvoir être accepté.
- **Cause** : `backend/src/State/Volunteer/VolunteerOrganizationProvider.php:375` ne filtre `v.status = accepted` que pour un RE ; `wishes/+page.svelte:22` et `lib/volunteers/Attention.svelte:25` demandent tous les `pending` ; `WishRow.svelte:29` a `acceptable = true` par défaut. Selon la lecture du code, les candidatures `pending_confirmation` (adresse non prouvée) sont concernées aussi (non reproduit).
- **Correction** : limiter l'opération aux candidatures acceptées pour tous (les souhaits des autres restent sur leur fiche). Test : souhait absent en attente et après refus, présent après acceptation.

#### SPA-04 — « Accepter » proposé sur une candidature refusée, toujours refusé par l'API (faible, reproduit)
- **Exigence** : BENO-05.
- **Étapes** : fiche de Charlie Durand (« Candidature refusée ») → « Accepter » → 409 `invalid_state`, « L'état a changé entre-temps : rechargez la page ». Message trompeur : recharger ne change rien, il faut d'abord « Remettre à traiter ». Même refus de l'API pour `pending_confirmation`.
- **Cause** : `volunteers/people/[personId]/+page.svelte:179` teste `sheet.status !== 'accepted'` ; `ApplicationTransitions::canAccept` (l. 23) n'admet que `pending`.
- **Correction** : n'afficher les deux boutons « Accepter » que pour `pending`.

#### SPA-05 — Annuler une séance conserve les inscriptions jamais confirmées, adresse comprise (faible, reproduit)
- **Exigence** : §4.8 et SEC-17 (« à confirmer » échue : supprimée, e-mail compris).
- **Étapes** : inscription anonyme avec `spa-exp@demo.invalid`, échéance reculée de 20 min en base (absente alors de la liste du gestionnaire), annulation de la séance → la ligne devient `cancelled_by_organizer`, adresse conservée, et apparaît au gestionnaire. Aucun e-mail d'annulation n'est parti.
- **Cause** : `backend/src/State/Schedule/SessionProcessor.php:212` change le statut de toutes les inscriptions actives, `pending` échues comprises ; `RegistrationMaintenance` n'efface que les `pending`, donc plus jamais celles-ci.
- **Correction** : à l'annulation, supprimer les `pending` échues au lieu de les changer d'état ; trancher aussi pour les `pending` non échues (adresse non prouvée).

#### SPA-06 — La page par lien n'affiche pas les heures prévues / faites (faible, reproduit)
- **Exigence** : BEN-04, que BEN-02 ouvre par le lien (« ouvrant sa page “Mon bénévolat” »). BEN-04 ne cite que le rôle BE : lecture à confirmer.
- **Preuve** : lien d'un bénévole affecté à « Montage » : mission, lieu et consignes, pas d'heures ; la page avec compte affiche « Prévu : 11,5 heures ». L'API renvoie déjà `plannedHours` et `doneHours`.
- **Cause / correction** : `frontend/src/lib/site/VolunteeringSummary.svelte` : y afficher ces deux valeurs.

#### SPA-07 — Après la date limite, une proposition se modifie sans la liste des créneaux ni des emplacements (faible, reproduit)
- **Exigence** : §4.7 (« les existantes restent modifiables »), PROP-06.
- **Preuve** : propositions fermées, « Modifier ma demande » : `proposable-slots` et `proposable-locations` répondent 404 ; le choix d'emplacement disparaît et seuls les créneaux déjà suggérés sont listés. Nombre, message, horaires libres restent modifiables ; l'enregistrement marche et **conserve** l'emplacement déjà choisi.
- **Cause** : `ProposalProvider::proposableSlots` / `proposableLocations` (contrôle vers la l. 180), masqué par `orEmpty` dans `loadOffer`.
- **Correction** : autoriser ces lectures à l'auteur d'une proposition encore modifiable.

### Site public, accessibilité, hors ligne

#### SPU-01 — élevée — « Mon espace » jamais lisible hors ligne dans un navigateur (HL-02, HL-05 b, HL-08, PUB-08) — reproduit
Connexion avec « appareil personnel », page `/fr/account` ouverte en ligne, préchargement terminé, réseau coupé, page rouverte : « Non disponible hors ligne », avec dessous « vos espaces restent consultables hors ligne » (`t4-mon-espace-hors-ligne.png`). Identique pour participant, benevole, animateur ; aussi pour responsable et evenement sans visite préalable. `/account/registrations`, `/volunteering`, `/activities` marchent.
Cause : `frontend/src/routes/[locale=locale]/(account)/account/+page.svelte:40-42` lit quatre listes dans un `Promise.all` ; `GET /api/me/invitations` répond `X-Offline-Cache: deny` (`backend/src/ApiResource/Account/MyInvitation.php:87`), n'est donc jamais en cache, et son échec masque le programme, pourtant en cache.
Correction : lire les invitations à part, et tolérer `OfflineError` pour elles seules. Test e2e sur `/account` hors ligne (l'actuel n'utilise que la vitrine `_kit`). L'application mobile ignore `deny` : non concernée d'après le code.

#### SPU-02 — moyenne — Responsable d'équipe : aucune page d'évènement hors ligne après préchargement (HL-05 b, c) — reproduit
Compte responsable, appareil personnel, `data-preload="done"`, coupure : `/manage`, tableau de bord, bénévolat, planning, Jour J et pages publiques de son évènement sont toutes indisponibles. Équipes, postes, créneaux et affectations sont pourtant en cache.
Cause : `frontend/src/lib/volunteers/preload.ts` ne lit pas `getEventContext`, exigé par `frontend/src/lib/events/EventLayout.svelte:40` ; évènement, emplacements, séances et plans ne sont pas préchargés non plus (`lib/events/preload.ts` part de `listMyEvents`, sans les évènements dont on n'est que RE).
Correction : ajouter `getEventContext` et les lectures publiques de l'évènement pour chaque équipe dirigée.

#### SPU-03 — moyenne — Gestionnaire d'évènement : plans et images non préchargés (HL-05 b) — reproduit
Inventaire du cache du compte evenement : 77 entrées, aucun plan ni image. Hors ligne, `/e/…/maps` et `settings/maps` sont indisponibles ; programme, planning et Jour J marchent.
Cause : `frontend/src/lib/events/preload.ts` n'a aucune opération de plan ; `lib/account/preload.ts` ne retient que les évènements où l'on participe.
Correction : précharger plans affichés et images des évènements gérés.

#### SPU-04 — moyenne — Du plan au programme d'un emplacement : indisponible hors ligne (HL-05 a, PUB-05) — reproduit
Évènement ouvert, préchargement terminé, coupure, clic sur un emplacement de la légende du plan : « Non disponible hors ligne » (`t1-emplacement-hors-ligne.png`). HL-05 ne cite pas cette page nommément, mais demande le « programme complet ».
Cause : `listPublicLocationSessions` absent de `frontend/src/lib/site/preload.ts`.
Correction : l'ajouter pour chaque emplacement (dans le plafond), ou recalculer depuis les journées en cache ; attention, la règle d'exclusivité PROG-R2 n'est connue que du serveur.

#### SPU-05 — moyenne — Logo SVG sans `width`/`height` invisible (CUSTOMIZING §3) — reproduit
Un SVG n'ayant qu'un `viewBox` s'affiche en 0 × 0 px, à 1280 et 390 px de large ; le nom du site étant retiré quand il y a un logo, l'en-tête n'a plus d'identité visible. Le guide conseille justement un SVG et annonce 32 px de haut. Avec dimensions : 200 × 50 donne 128 × 32 ; 16 × 16 reste à 16.
Cause : `frontend/src/lib/ui/shell/Shell.svelte:166`, `max-height: 2rem` sans hauteur.
Correction : `height: 2rem; width: auto`.

#### SPU-06 — faible — « En ce moment » oublie une séance commencée la veille (PUB-07) — reproduit avec données simulées
Séance de 20:30 à 02:00 (fin modifiée dans la réponse), horloge à 00:30 : le jour courant ne montre que « à suivre » à 10:00 ; l'onglet de la veille, où la séance est dite « Commencée », n'a pas de repère.
Cause : `(site)/e/[slug]/schedule/+page.svelte:78` ne regarde que les séances du jour affiché.
Correction : lire aussi la veille pour ce bloc.

#### SPU-07 — faible — `name` de `site.config.ts` ignoré dans les titres (CUSTOMIZING §3) — reproduit
Avec `name: 'Les Ludophiles'`, le pied de page change, mais le `h1` de l'accueil et le titre de l'onglet restent « Conventionist ».
Cause : `lib/ui/Page.svelte:39` et `(site)/+page.svelte:40` lisent `instance.info.name`.
Correction : utiliser le même nom partout sur le site public, ou préciser la limite dans le guide.

#### SPU-08 — faible — Évènement archivé : page « Gestionnaires » en erreur (EVT-11, hors de mon périmètre) — reproduit
Comptes superadmin et evenement : la liste des gestionnaires s'affiche, mais « Invitations » montre « Impossible d'afficher ces informations » (404 sur `/api/invitations`).
Cause : `backend/src/State/Account/PendingInvitationProvider.php:75` exige `EVENT_MANAGE`, refusé sur un évènement archivé ; `lib/invitations/PeoplePanel.svelte:87` appelle quand même.
Correction : ne pas lire les invitations en lecture seule.

#### SPU-09 — faible — A11Y-09 incomplet : grille RGAA absente — constaté par recherche dans le dépôt
Aucune grille manuelle sur 8 pages témoins ; RGAA n'est cité que dans la spécification et une archive. Aucun appui clavier dans les specs e2e `public`, `activities`, `proposals`, `registrations`. Les flèches des onglets de jours marchent (essayées à la main).

#### SPU-10 — faible — Pointage côté gestionnaire : bouton de 32 px sur téléphone (A11Y-07) — reproduit
À 390 px, « Pointer l'arrivée » mesure 178 × 32 px dans `/manage/events/…/registrations/sessions/…`. A11Y-07 cite « pointage des inscrits PROP-10 », c'est-à-dire la vue de l'animateur, où je n'ai pas relevé ce défaut : interprétation à trancher.
Cause : `lib/registrations/SessionAttendees.svelte`, `size="small"`.

#### SPU-11 — faible — Avertissements de console en développement — reproduit
1. Chaque page : `link_option_invalid`, valeur `off` refusée par SvelteKit 3 (`src/app.html:10`) → `false`.
2. `goto_replace_state_deprecated` : introduit par la correction récente (`src/routes/[...path]/+page.svelte:13`), aussi `lib/account/ProfilePanel.svelte:47` → `replace: true`. Le comportement est correct.
3. `binding_property_non_reactive` : `lib/site/DayTabs.svelte:46`.

#### SPU-12 — faible — CUSTOMIZING : adresse réservée `instances` non citée — lu
La route `(app)/instances` existe ; un dossier `(custom)/instances` aurait la même adresse. À ajouter à la liste du guide.
