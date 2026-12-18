# Revue de sécurité indépendante de l'API

Revue faite sur l'arbre de travail de la branche `sveltekit-tauri`, contre la seule base locale
`app_test_sec` (et `app_test_sec_conc` pour la concurrence). Aucun code applicatif n'a été modifié.

Les preuves sont dans `backend/tests/Security/Review/`.

**État après correction.** Les douze défauts et l'observation O-1 sont corrigés. Chaque test de
défaut porte désormais un nom positif et sert de non-régression ; les résultats « 200 au lieu
de 401 » cités plus bas décrivent l'état **avant** correction, comme les parties 1, 5 et 6. L'état
de chaque défaut est donné sous son titre.

**Bilan.** Aucun défaut critique. 1 élevé, 6 moyens, 5 faibles. Le cloisonnement entre associations
par identifiant, dans l'URL comme dans le corps, n'a pas été percé. Les défauts viennent du cycle
de vie des droits et des jetons (compte non vérifié, invitation, retrait) et de canaux indirects.

## 1. Exigences

« Lecture » : conclusion tirée du code seul. « Test » : test de cette revue ou suite existante lue.

| Exigence | État | Preuve |
|---|---|---|
| SEC-01 Refus par défaut | Respectée | `DenyByDefaultTest` ; les opérations de `frontend/openapi.json` sont toutes dans la matrice, aucune en `awaiting` |
| SEC-02 Autorisation par objet | Respectée | `CrossReferenceReviewTest`, matrice (404 avant 422) |
| SEC-03 Listes filtrées | Respectée | `testHostileListParametersLeakNothing`, `testAllFlagDoesNotWidenLists` |
| SEC-04 Mots de passe, comptes | **Écart** | S-01, S-04, S-08 |
| SEC-05 Champs selon l'audience | Respectée | Matrice ; voir l'observation O-1 sur `openSessionRegistrations` |
| SEC-06 Champs explicites | Respectée | `testMassAssignmentAtRegistrationAndProfileIsRefused` |
| SEC-07 Références croisées | Respectée | `CrossReferenceReviewTest` : 38 références étrangères, aucune écriture |
| SEC-08 Contenu saisi, CSV | Respectée | `testRichTextIsSanitizedOnWrite`, `testFormulasAreNeutralizedInTheRegistrationExport` ; la partie client n'a pas été revue |
| SEC-09 Débit | Respectée pour ce qui est testé | `testFileUploadsAreLimitedPerAccount`, `testSpoofedForwardedAddressDoesNotResetTheLimits` ; O-4 |
| SEC-10 Fichiers | Respectée | Lecture, `ImageSanitizerTest` et `FileTest` ; marge mémoire non vérifiée (O-5) |
| SEC-11 Sessions | **Écart** | S-05, S-06. Rôles relus à chaque requête : `testContextualRolesAreReadAgainAtEachRequest` |
| SEC-12 Journal | Respectée | Lecture |
| SEC-13 CSRF, CORS | Respectée | Matrice (cas CSRF), `testCorsNeverReflectsAnUnknownOrigin`, `testSessionIsBoundToItsTransport` |
| SEC-14 Concurrence | Respectée | `ConcurrencyReviewTest` et tests de concurrence existants |
| SEC-15 Cache local | Non vérifiable ici | Côté client, hors périmètre |
| SEC-16 PDF | Respectée | Lecture : aucun rendu HTML, logo réencodé, 2 générations, 500 badges |
| SEC-17 Liens signés | Respectée | Lecture, `SignedLinksTest`, cibles d'autrui par lien refusées |
| SEC-18 Configuration | Respectée | Lecture de `docker/php/Caddyfile`, `php.ini`, `compose.prod.yaml` ; en-têtes d'une instance déployée non vérifiés |
| SEC-19 Démonstration | Respectée, à durcir | S-11 |
| SEC-20 Instances multiples | Non vérifiable ici | Côté client |
| SEC-21 Lieu et évènements | Respectée | Lecture, matrice |
| SEC-22 Rattachement sur preuve | **Écart** | S-01 |
| SEC-23 E-mail canonique | Respectée | Lecture, `testConcurrentRegistrationsCreateOneAccount` |
| SEC-24 Ré-authentification | **Écart** | S-02, S-03. `reauthentication_required` ne révèle aucun objet : `testReauthenticationNeverRevealsAForeignObject` |
| SEC-25 États et visibilité | Respectée | Matrice, `testHostCannotToggleRegistrationsOutsideHisRights` |
| SEC-26 Second facteur | **Écart** | S-12. Rejeu séquentiel refusé ; SA sans TOTP sans pouvoir |
| SEC-27 Déploiement | Non vérifiable ici | Règle du domaine enregistrable couverte par `CheckDeploymentCommandTest` ; pas d'instance déployée |
| SEC-28 Liens et hôtes | Respectée | Lecture ; O-3 |
| SEC-29 E-mails non vérifiés | **Écart** | S-10. Injection d'en-têtes refusée |
| SEC-30 Vérification du déploiement | Respectée | `CheckDeploymentCommandTest` ; O-3 |

## 2. Défauts

### Élevé

#### S-01 — Un tiers peut garder la main sur le compte d'une autre personne

- **État : corrigé.** Chaque inscription est une tentative portée par son propre jeton ; la
  vérification exige le mot de passe de la tentative et efface les autres. Même cause corrigée
  ailleurs : la connexion à un compte non vérifié révélait les adresses libres ; un compte non
  vérifié bloquait une invitation de compte, un changement d'e-mail et son annulation.
- **Scénario.** L'attaquant crée un compte à l'adresse de la victime, avec son propre mot de passe.
  La victime s'inscrit à son tour. L'API ne remplace rien et envoie le lien de vérification du
  compte existant. La victime clique : le compte est vérifié **avec le mot de passe de
  l'attaquant**, qui se connecte. Les inscriptions et candidatures faites avec cette adresse
  rejoignent ce compte (CPT-08).
- **Preuve.** `AccountReviewTest::testPreRegisteredPasswordDoesNotOpenTheAccountVerifiedByItsOwner` :
  connexion de l'attaquant, 200 au lieu de 401.
- **Code.** `backend/src/Account/Registration/AccountRegistration.php`, l. 71-78.
- **Correction.** À la réinscription d'un compte non vérifié, remplacer mot de passe, nom et langue,
  et invalider les jetons antérieurs. Cela ne suffit pas si l'attaquant se réinscrit **après** la
  victime : lier le mot de passe au jeton de vérification (l'empreinte est portée par le jeton et
  appliquée à la vérification), ou demander le mot de passe sur la page de vérification.

### Moyen

#### S-02 — Le lien d'annulation d'un changement d'e-mail peut être neutralisé

- **État : corrigé.** Les liens d'annulation coexistent 7 jours. L'annulation ramène à l'adresse
  d'origine, annule les demandes en cours et les liens d'annulation plus récents, révoque les
  sessions. **Reste** : le mot de passe volé n'est pas changé ; le titulaire doit en choisir un
  autre.
- **Scénario.** Une personne qui a volé session et mot de passe change l'adresse A en B, confirme,
  puis demande B vers C. Cette demande invalide le lien d'annulation envoyé à A, valable 7 jours.
  Le titulaire ne peut plus récupérer son compte.
- **Preuve.** `testCancelLinkSurvivesASecondEmailChange` : 400 `invalid_token` au lieu de 204.
- **Code.** `backend/src/Account/Profile/EmailChange.php`, méthodes `request()` et `cancel()` ;
  `backend/src/Account/Token/AccountTokenManager.php`, `issue()`.
- **Correction.** Ne pas invalider les jetons `EmailChangeCancel` d'un changement confirmé. Dans
  `cancel()`, revenir à `oldEmail` même si l'adresse courante n'est plus `newEmail`, et invalider
  les demandes plus récentes.

#### S-03 — Rôle d'administration donné sans ré-authentification

- **État : corrigé.** `inviteUser` exige `RECENT_AUTH`, quel que soit le rôle. L'invitation ne vaut
  plus si son auteur n'est plus super-administrateur.
- **Scénario.** Avec une session SA ouverte depuis plus de 10 minutes (poste laissé ouvert, session
  volée), `inviteUser` avec `role: admin` envoie une invitation qui crée un compte AD.
- **Preuve.** `testInvitingAnAdministratorRequiresRecentAuthentication` : 202 au lieu de 403.
  Témoin : `grantUserRole` exige bien `RECENT_AUTH`.
- **Code.** `backend/src/ApiResource/Instance/AdminUserDetail.php`, l. 42.
- **Correction.** Ajouter `and is_granted('RECENT_AUTH')` à `inviteUser`, au moins quand un rôle est
  donné.

#### S-04 — La jauge publique révèle si une adresse est inscrite ou bloquée

- **État : corrigé.** La jauge publique ne compte que les inscriptions confirmées ;
  `session_full.seatsLeft` ne dépasse pas ce qu'elle montre ; le plafond du client passe avant le
  contrôle des places. **Reste** : deux clients d'adresses IP différentes, sur une séance presque
  pleine, peuvent encore voir par `session_full` ou `pending_limit` si une place a été retenue
  (freiné par 10 demandes par heure et par adresse IP).
- **Scénario.** Un anonyme lit `seatsLeft`, demande une inscription pour l'adresse d'une autre
  personne, puis relit `seatsLeft`. La jauge baisse pour une adresse inconnue, et ne bouge pas pour
  une adresse déjà inscrite ou bloquée. La réponse du formulaire est identique, comme le veut
  INS-04, mais l'information sort par la jauge.
- **Preuve.** `testPublicGaugeDoesNotRevealWhetherAnAddressIsRegistered` : variation de 0 contre 1.
- **Code.** `backend/src/State/Registration/RegistrationBook.php`, l. 108-133 ;
  `backend/src/State/Schedule/ScheduleView.php`, l. 203-240.
- **Correction.** Calculer `seatsLeft` et `full` publics sans les demandes en attente. Le contrôle
  des places, lui, continue de les compter : vérifier alors que `session_full` et `pending_limit`
  ne recréent pas le même signal. Autre voie : retenir une place leurre pendant 15 minutes.

#### S-05 — Une invitation survit au retrait de la personne qui l'a envoyée

- **État : corrigé.** Le retrait révoque, dans la même transaction, les invitations de la personne
  sur l'objet, pour tous les types ; l'acceptation revérifie sous verrou le droit de l'auteur. La
  suppression d'un compte révoque aussi ses invitations.
- **Scénario.** Un gestionnaire invite un second compte à lui, puis est retiré. Il accepte avec ce
  second compte et gère de nouveau l'évènement ou le lieu.
- **Preuve.** `testInvitationFallsWithTheRemovedInviter`, cas évènement et lieu : acceptation
  204, puis lecture 200 au lieu de 404. Les autres types (co-animateur, responsable d'équipe,
  organisateur autorisé, animateur invité) ont le même code, à la lecture seulement.
- **Code.** `grant()` de chaque `*InvitationType` ; `backend/src/State/Event/EventExtrasProcessor.php`,
  l. 132 ; `backend/src/Domain/Venue/Membership/VenueMembers.php`, l. 81.
- **Correction.** Au retrait d'un droit, révoquer dans la même transaction les invitations en attente
  envoyées par cette personne sur l'objet. À défaut, vérifier à l'acceptation que l'invitant a
  encore `manageAttribute()` sur la cible.

#### S-06 — Un animateur retiré lit encore les inscrits

- **État : corrigé.** Les copies gardées perdent le lien vers le compte et conservent le nom. Badges
  : l'entrée Animateur tirée d'une telle séance passe « à retirer » au recalcul, sans être supprimée
  (BADGE-02).
- **Scénario.** Un co-animateur est retiré de l'activité. Il garde l'accès aux noms des inscrits des
  séances annulées et des évènements terminés.
- **Preuve.** `testRemovedHostNoLongerReadsAttendees` : 200 avec les noms au lieu de 404. Témoin :
  l'accès cesse bien sur une séance planifiée à venir.
- **Code.** `backend/src/State/Activity/ActivityUpdates.php`, l. 88-100.
- **Correction.** Sur les séances conservées, garder le nom affiché (PROP-14) mais mettre
  `SessionHost.user` à nul. Vérifier l'effet sur les badges, qui s'appuient sur ce lien.

#### S-07 — L'anonymisation laisse les adresses bloquées

- **État : corrigé.** Blocages supprimés ; motifs, consignes et messages libres des demandes
  d'annulation, demandes de bénévoles et propositions vidés.
- **Scénario.** Après l'anonymisation d'un évènement (EVT-13), l'adresse e-mail en clair des
  personnes bloquées reste en base, et la liste des blocages n'est pas vidée.
- **Preuve.** `testAnonymizationLeavesNoPersonalData` : `registration_block.email_canonical`.
- **Code.** `backend/src/Domain/Event/EventAnonymizer.php`, `anonymize()`.
- **Correction.** Supprimer les `RegistrationBlock` de l'évènement. Décider aussi du sort des textes
  libres non traités : motifs des demandes d'annulation, consignes des demandes de bénévoles,
  messages des propositions.

### Faible

#### S-08 — Un lien de réinitialisation survit au changement d'adresse

- **État : corrigé.** Confirmation et annulation invalident les liens de réinitialisation ; un
  changement de mot de passe invalide une demande de changement d'adresse.
- **Preuve.** `testResetLinkSentToTheFormerAddressIsRevokedByTheEmailChange` : 204 au lieu
  de 400. Fenêtre limitée à 1 heure.
- **Code et correction.** `EmailChange::confirm()` et `cancel()` : invalider les jetons
  `ResetPassword` du compte.

#### S-09 — Un responsable d'équipe apprend l'état d'une candidature qu'il ne voit pas

- **État : corrigé.** Même réponse 422 `volunteer.unknown` que pour une fiche inconnue. **Reste** :
  un responsable qui connaît l'UUID d'un souhait déposé sur un poste de son équipe reçoit 409
  `volunteer_not_accepted` s'il l'accepte ; la matrice de droits prévoit cette réponse.
- **Preuve.** `testTeamLeadDoesNotLearnTheStatusOfAHiddenApplication` : 409 `volunteer_not_accepted`
  avec `volunteerStatus` (`pending`, `declined`), contre 422 `volunteer.unknown` pour une fiche
  inconnue. Il faut connaître l'UUID de la fiche.
- **Code et correction.** `backend/src/State/Volunteer/ShiftAssigner.php`, `assign()` : pour un
  responsable, répondre 422 `volunteer.unknown` dès que la fiche n'est pas acceptée.

#### S-10 — Des adresses web passent dans les noms d'objets

- **État : corrigé.** Un seul motif, `Rules::NAME_FORBIDDEN`, pour les noms d'objets, de personnes,
  d'accompagnants et de badges.
- **Preuve.** `testObjectNamesRefuseUrlsAndDirectionCharacters` : `evil.example.com/prix`,
  `ftp://…`, U+061C et U+2028 sont acceptés (201) pour lieu, évènement, activité, séance et poste.
- **Risque.** Les noms de l'évènement et de la séance figurent dans les e-mails envoyés à des adresses non vérifiées
  (SEC-29), et beaucoup de messageries rendent `domaine/chemin` cliquable.
- **Code et correction.** `backend/src/ApiResource/Common/Rules.php`, l. 17 : `NAME_FORBIDDEN` et
  `PlainNameValidator` doivent partager un seul motif, le plus strict.

#### S-11 — Un compte de démonstration reste utilisable hors du mode démonstration

- **État : corrigé.** La connexion n'est pas bloquée, par décision. `app:check-deployment` échoue si
  des comptes de démonstration existent avec `APP_DEMO=0`, et si `TRUSTED_HOSTS` accepte un hôte
  étranger (O-3). **Reste** : le contrôle des comptes est sans effet si la base ne répond pas encore
  quand le conteneur démarre.
- **Scénario.** Une base de démonstration est reprise avec `APP_DEMO=0` : les comptes au mot de passe
  public se connectent, et leurs verrous (`DemoMode::locks`) ne s'appliquent plus.
- **Preuve.** `testDemoAccountsOutsideTheDemoModeFailTheDeploymentCheck` : 200 au lieu de 401.
- **Correction.** Refuser la connexion d'un compte `demo` quand le mode est inactif. La spécification
  ne le demande pas : c'est un durcissement, à confirmer.

#### S-12 — Un code à usage unique est accepté plusieurs fois en parallèle

- **État : corrigé.** Second facteur relu sous verrou de ligne, à la vérification comme à
  l'activation.
- **Preuve.** `ConcurrencyReviewTest::testOneTimeCodeIsAcceptedOnceUnderConcurrency` :
  six vérifications simultanées, de 1 à 6 acceptées selon le tour, pour un code TOTP comme pour un
  code de secours. Le test appelle `TotpManager::verify()`. Par `POST /api/auth/login`, 4 requêtes
  sur 5 tours n'en ont laissé passer qu'une à chaque fois : le hachage étale les requêtes.
- **Risque.** Il faut déjà le mot de passe et un code valide.
- **Code et correction.** `backend/src/Account/Totp/TotpManager.php`, `verify()` : relire
  `TotpCredential` sous verrou de ligne, ou consommer par un `UPDATE` conditionnel, comme
  `AccountTokenManager::consume()`.

### Trouvés après la revue

- **Candidature bénévole en démonstration** : acceptait une adresse réelle, contre DEMO-03.
  **Corrigé** (422 `email.demo_domain`) ; `testVolunteerApplicationRefusesRealAddresses`.
- **Gestionnaires et organisateurs d'un lieu en démonstration** : un visiteur pouvait retirer un autre
  compte de démonstration. **Corrigé** (403 `demo_locked`) ; `testDemoAccountsCannotBeRemovedFromAVenue`.
- **Sessions en démonstration** : un visiteur pouvait déconnecter un autre visiteur du même compte.
  **Corrigé** (403 `demo_locked`, sauf sa propre session) ; `testAVisitorCannotDisconnectAnotherVisitor`.
  **Reste** : une 21e connexion évince la session la plus ancienne, et la liste montre les sessions
  des autres visiteurs.

## 3. Observations, sans défaut démontré

- **O-1. `openSessionRegistrations` et `closeSessionRegistrations`.** La vue gestionnaire rendue à
  l'animateur n'expose ni identité ni coordonnée (`testAHostTogglingRegistrationsGetsTheHostView`).
  Elle ajoute des champs de gestion (identifiants de proposition et de créneau, visibilité, nombre
  d'inscriptions). Tout champ ajouté plus tard à `SessionForManager` irait aussi à l'animateur :
  mieux vaut rendre `SessionForHost`. **Corrigé** : les deux opérations rendent `SessionForHost`.
- **O-2. Proposition refusée.** `ProposalForManager` montre le contenu **actuel** de l'activité, y
  compris après un refus (constaté par une requête). La spécification est muette : à arbitrer.
- **O-3. `app:check-deployment`.** `TRUSTED_HOSTS=.*` est accepté (constaté). SEC-30 n'exige que
  « non vide » ; refuser un motif qui accepte un hôte arbitraire serait plus sûr.
- **O-4. Hypothèses non prouvées.** Limites « échecs seulement » non atomiques
  (`ensureAvailable` puis `tryConsume`) ; validation du mot de passe avant toute limite sur
  `register` et `reset-password` ; compte non vérifié créé par un tiers gênant une invitation.
- **O-5. Mémoire des images.** 6000 × 6000 px demandent environ 144 Mo, plus 64 Mo pour la réduction,
  sous un `memory_limit` de 256 Mo. La marge est faible ; non mesurée dans l'image de production.
- **O-6. Temps de réponse.** Médianes locales sur 25 requêtes : `forgot-password` 1,0 ms (inconnue)
  contre 2,6 ms (connue) ; `register` 7,0 ms contre 4,0 ms. Écart faible, freiné par
  `public_form_ip`, mais mesurable. Envoyer l'e-mail et créer le jeton en tâche de fond le réduirait.

## 4. Dépendances

- `composer audit` : aucune vulnérabilité ; `doctrine/common` est abandonné.
- `pnpm audit` : 1 modérée, `esbuild` ≤ 0.24.2 (GHSA-67mh-4wv8-2f99) par `svelte-i18n`. Elle ne
  concerne que le serveur de développement d'esbuild.

## 5. Non vérifié

- Client web, application Tauri, cache local, CSP dans un navigateur.
- Instance de production réelle : en-têtes, cookies, limites sous FrankenPHP, mémoire de GD.
- Course entre révocation et acceptation d'une invitation.
- Énumération par le temps depuis un réseau réel.

## 6. Commandes lancées

| Commande | Résultat |
|---|---|
| `make test-backend SUITE=security AGENT=sec` (matrice comprise) | 1101 tests, 16 échecs, **tous** des tests de défaut ; lancée avant l'écriture de `OutputReviewTest` |
| `bin/phpunit tests/Security/Review` (base `app_test_sec`) | 101 tests, 18 échecs, tous des tests de défaut |
| `make test-concurrency AGENT=sec` | 34 tests, 2 échecs, tous deux S-12 |
| PHPStan et php-cs-fixer sur `tests/Security/Review` | aucune erreur |
| `composer audit`, `pnpm audit` | voir la partie 4 |

Ces résultats datent de la revue, avant correction.
