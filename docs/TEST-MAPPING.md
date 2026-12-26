# Correspondance des tests historiques

> **Archive.** Ce document décrit une version de Conventionist dont le code a été supprimé du dépôt
> (dernier état : commit `bef2e56`). Il ne décrit pas l'application actuelle : voir
> `docs/FUNCTIONAL-SPECS.md`, `docs/ARCHITECTURE.md` et `docs/API-CONTRACT.md`.

Où se trouve, dans la réécriture, chaque test PHPUnit historique (`tests/**` à la racine du dépôt,
application Symfony), et où la réécriture se comporte volontairement différemment (décisions D-1 à
D-4 et corrections REVIEW-1 de `docs/SPEC.md`).

## Couches de tests de la réécriture

| Couche | Emplacement | Exécutée sur |
| --- | --- | --- |
| Scénarios de contrat partagés | `tests/contract/scenarios/*.json` (format : `tests/contract/README.md`) | commandes TS sur node:sqlite et sql.js (`tests/contract/contract.test.ts`), commandes Rust (`src-tauri/tests/contract.rs`) |
| Tests unitaires des commandes TS | `src/lib/backend/**/*.test.ts`, `src/lib/server/**/*.test.ts` | les deux pilotes SQLite |
| API HTTP (cible web) | `src/routes/api/commands/[command]/*.test.ts` | endpoint SvelteKit + `hooks.server.ts` |
| Composants | `src/**/*.svelte.test.ts` | jsdom + Testing Library |
| Tests unitaires Rust | `src-tauri/src/**/tests.rs` | Rust |
| Smoke (application web construite) | `scripts/smoke-web.sh` | sortie de `pnpm build:web` sur une base de démonstration temporaire |

Les tests historiques exécutaient chaque requête dans les deux langues (`ProvidesLocales`) ; dans la
réécriture, la langue ne change que l'interface (routes et libellés), donc le comportement dépendant
de la langue est couvert par `paths.test.ts`, `i18n.test.ts` et les tests de composants, sans être
répété pour chaque commande.

## Correspondance

Légende : **Porté** = même assertion ; **Couvert** = comportement équivalent vérifié dans une autre
couche ; **Écart** = la réécriture vérifie un comportement différent et voulu ; **N/A** = aucun
équivalent.

### `tests/SmokeTest.php`

| Historique | Réécriture | Statut |
| --- | --- | --- |
| Chaque route statique répond en 2xx (routes d'administration connecté, connexion ignorée) | `scripts/smoke-web.sh` (serveur web construit : pages publiques, pages `/{locale}/admin/...` (ADM-001, SPEC D-5) et anciennes URL `/admin/...`, échange du lien de réinitialisation, commandes de l'API, connexion, `delete_many`) | Couvert |

### `tests/Controller/Public/IndexControllerTest.php`

| Historique | Réécriture | Statut |
| --- | --- | --- |
| `testRoot` : `/` redirige vers la langue préférée | `scripts/smoke-web.sh` (`/` sert la SPA) ; `src/routes/admin/[...rest]/page.svelte.test.ts` "/ (PUB-001, legacy IndexController::root…)" (langue de l'utilisateur, préférence du navigateur, `?lang=` ignoré selon SPEC D-6) ; `i18n.test.ts` "unlocalizedPageLocale" | Porté |
| (nouveau) BR-048 langue des pages sans langue dans l'URL (pas de `?lang=`, SPEC D-6) | `i18n.test.ts` "unlocalizedPageLocale…" ; test de redirection des anciennes URL d'administration (langue de l'utilisateur > navigateur, `?lang=` ignoré) | Ajouté |
| `testRootWithLocale`, `testIndexWithLocale` : accueil dans chaque langue | `HomePage.svelte.test.ts` "shows the title and the account buttons…" ; smoke `/fr`, `/en` | Porté |
| `testIndexLoggedIn` : bouton « back-office » | `HomePage.svelte.test.ts` "shows the backoffice button to logged-in users" | Porté |
| (nouveau) l'accueil des cibles locales n'a pas de liens de compte (D-4, AUTH-013) | `HomePage.svelte.test.ts` | Ajouté |

### `tests/Controller/Public/EventControllerTest.php`

| Historique | Réécriture | Statut |
| --- | --- | --- |
| `testIndexistentEvent` : 404 | contrat `public.json` "unpublished events are hidden from every public command" (slug inconnu → `not_found`) ; `EventPage.svelte.test.ts` | Couvert |
| `testEventView` : cartes, jours, étages, salles, textes des activités | contrat `public.json` "get_public_event groups the visible slots by day, floor and room" (cartes exactes), "event days cover every calendar date…" (OQ-015), "slots are hidden when the event does not allow proposals…" (BR-018) ; `EventPage.svelte.test.ts` (une colonne par jour à partir de `lg`, onglets en dessous, cartes rendues une seule fois : PUB-004, SPEC D-5) | Porté (horaires décalés, OQ-032) |

### `tests/Controller/Public/AuthControllerTest.php`

| Historique | Réécriture | Statut |
| --- | --- | --- |
| `testLogin` | `auth-flows.test.ts` "registers, verifies the e-mail, logs in…", "admin login…" ; `auth.test.ts` "logs in with the username or the e-mail…" ; `LoginPage.svelte.test.ts` | Porté |
| `testLoginWithRedirect` | `LoginPage.svelte.test.ts` (paramètre de cible), `url-token.test.ts`, `paths.test.ts` (cibles de même origine uniquement, D-1/OQ-023) | Porté + Écart (pas de redirection ouverte) |
| `testFailedLogin` | `auth-flows.test.ts` "rejects bad credentials with a generic violation" ; `auth.test.ts` | Porté |
| `testLogout` | `auth-flows.test.ts` (déconnexion, puis un cookie volé obtient un 401) | Écart : la déconnexion est une commande POST (D-1/OQ-036), pas `GET /logout` |
| (nouveau) limitation de débit | `auth-flows.test.ts` "throttles failed logins (429, Retry-After)…", `rate-limit.test.ts` (REVIEW-1 F-05) | Ajouté |

### `tests/Controller/Public/RegistrationControllerTest.php`, `tests/Mailer/RegistrationEmailVerifierTest.php`, `tests/Security/UserCheckerTest.php`

| Historique | Réécriture | Statut |
| --- | --- | --- |
| `RegistrationControllerTest::testRegister` (lien → formulaire de connexion → les identifiants confirment l'e-mail) | `auth-flows.test.ts` inscription → vérification (jeton seul 400, mauvais mot de passe 422, identifiants 200) → connexion ; `auth.test.ts` "registers an unconfirmed user and sends the verification e-mail in their locale" (identifiants requis, identifiants d'un autre compte refusés), "verifies a logged-in user without asking the password again", "validates registration (BR-026, BR-041, OQ-021)" ; `VerifyEmailPage.svelte.test.ts` (formulaire de connexion, identifiants invalides, jeton d'un autre compte, utilisateur connecté) ; `RegisterPage.svelte.test.ts` | Porté (AUTH-008 comme l'historique, SPEC D-5) |
| (nouveau) la demande de mot de passe du lien de vérification est limitée en débit | `auth-flows.test.ts` "throttles the password prompt of the verification link like the login" | Ajouté (D-1, F-05) |
| `RegistrationEmailVerifierTest::testSendRegistrationConfirmation` | `auth.test.ts` (e-mail capturé, langue), `emails.test.ts` | Porté |
| `testHandleEmailConfirmationWithInexistendUser` | `auth-flows.test.ts` (jeton réutilisé/inconnu → 422 `token_invalid`) ; `VerifyEmailPage.svelte.test.ts` | Porté (URL signée remplacée par un jeton à usage unique) |
| `testHandleEmailConfirmation` (les programmations créées passent en attente de validation, BR-012) | `auth.test.ts` "moves the created schedules to pending review on confirmation" | Porté |
| `UserCheckerTest::testPostAuthEmailConfirmed`, `testFunctionalEmailConfirmed` | `auth-flows.test.ts` (connexion 403 `user_email_not_confirmed` avant vérification ; "refuses unvalidated users") ; `auth.test.ts` "refuses unconfirmed e-mails" | Porté |
| `UserCheckerTest::testValidCase` | `auth-flows.test.ts` connexion après vérification | Porté |

### `tests/Controller/Public/ResetPasswordControllerTest.php`

| Historique | Réécriture | Statut |
| --- | --- | --- |
| `testRequest` (page de demande, e-mail envoyé, le lien redirige vers l'URL sans jeton, nouveau mot de passe, redirection vers `/{locale}`) | `auth-flows.test.ts` "resets a password…" (e-mail inconnu : rien n'est envoyé, un e-mail par heure, lien localisé `/mot-de-passe/reinitialiser/{token}`, GET → 303 vers l'URL sans jeton + cookie de réinitialisation HttpOnly, pas de session de réinitialisation → 404, mot de passe faible refusé, jeton à usage unique, sessions supprimées, ancien mot de passe refusé), "redirects the reset links of every format…" ; `auth.test.ts` (BR-042, "resets the password with a strong one, once", "stores the link token hashed, for 15 minutes") ; `paths.test.ts` "recognises the password reset links…" ; `PasswordRequestPage.svelte.test.ts`, `PasswordResetPage.svelte.test.ts` (aucun jeton envoyé, retour à `/{locale}`) | Porté (AUTH-011 session de réinitialisation côté serveur, SPEC D-5) + étendu |
| (nouveau) la réinitialisation confirme l'e-mail | `auth-flows.test.ts` "OQ-019" | Ajouté (OQ-019) |

### `tests/Controller/Public/SubmitActivityToSlotControllerTest.php`

| Historique | Réécriture | Statut |
| --- | --- | --- |
| `testSlotDoesNotExist` | contrat `public.json` "get_public_time_slot returns the slot page" (id inconnu → `not_found`) | Porté |
| `testClosedSlot` | contrat `public.json` "submit_activity_to_slot refuses closed slots" (BR-017) | Porté |
| `testSlotWithAcceptedActivity` | contrat `public.json` "submit_activity_to_slot refuses closed slots" (créneau accepté, BR-034) | Porté |
| `testSubmitWithExistingActivity` (déjà proposée) | contrat `public.json` "a logged-in user proposes one of their activities" (BR-033 `already_submitted_activity`) | Porté |
| `testSubmitAsInexistentUser` (compte créé à partir de l'e-mail, nom d'utilisateur tiré de la partie locale, langue, état `created`, propriétaire de la nouvelle activité) | contrat `public.json` "an anonymous proposal with a new e-mail creates an unconfirmed account", "auto-created usernames are made unique" ; `SubmitActivityPage.svelte.test.ts` | Porté |
| (l'e-mail anonyme d'un compte existant rattachait la proposition à ce compte) | contrat `public.json` "anonymous e-mails are validated and may not belong to an existing account" (`email_requires_login`) | **Écart D-3/OQ-018** |
| (cibles locales) | contrat `public.json` "the local administrator proposes and registers without e-mail" | Ajouté (D-4) |

### `tests/Controller/Public/ActivityAttendeeRegisterControllerTest.php`

| Historique | Réécriture | Statut |
| --- | --- | --- |
| `testActivityDoesNotExist` | contrat `public.json` "get_public_scheduled_activity reports the registration state" (inconnu → `not_found`) ; `RegisterAttendeePage.flows.svelte.test.ts` "shows a not-found error…" | Porté |
| `testCannotRegisterActivity`, `testCannotRegisterActivityForUnregisterableBooth` | contrat `public.json` "register_attendee requires a registrable accepted schedule" (BR-019, indicateur du stand) ; `RegisterAttendeePage.flows.svelte.test.ts` "goes back to the event when the activity cannot be registered to" | Porté |
| `testAlreadyRegisteredToActivity` | contrat `public.json` "register_attendee as a logged-in user" (BR-031) ; `RegisterAttendeePage.flows.svelte.test.ts` "…already registered" | Porté |
| `testUnauthenticatedWorkingIndex`, `testLoginLinkRedirectsToForm` | `RegisterAttendeePage.flows.svelte.test.ts` "registers an anonymous visitor…" (champ e-mail, lien de connexion) | Porté |
| `testAuthenticatedWorkingIndex`, `testAuthenticatedSubmitSuccessfully` | contrat "register_attendee as a logged-in user" ; composant "prefills the name of a logged-in user…" (BR-032) | Porté |
| `testNonAuthenticatedSubmitSuccessfullyWithUnknownEmail` | contrat "register_attendee as an anonymous visitor with a new e-mail" ; `RegisterAttendeePage.svelte.test.ts` (langue de la page, F-07/OQ-020) | Porté |
| `testNonAuthenticatedSubmitSuccessfullyExistingEmail` (inscription rattachée au compte existant) | contrat "register_attendee as an anonymous visitor with a new e-mail" (e-mail existant → `email_requires_login`) | **Écart D-3/OQ-018** |
| `testNonAuthenticatedSubmitFailsIfAlreadyRegistered` | couvert par l'écart OQ-018 (un visiteur anonyme ne peut pas utiliser l'e-mail d'un compte) et par BR-031 pour les utilisateurs connectés | Écart |
| (nouveau) `number_of_attendees` ≥ 1 | contrat "register_attendee as a logged-in user" (`integer_min`, OQ-017) ; composant "shows field and form-level violations" | Ajouté |
| (nouveau) les propositions pas encore acceptées ne sont pas publiques | contrat "get_public_scheduled_activity reports the registration state" (created/pending/rejected → `not_found`) | Ajouté (REVIEW-1 F-18) |

### `tests/Controller/Admin/DashboardControllerTest.php`

| Historique | Réécriture | Statut |
| --- | --- | --- |
| `testAdminPermissions` : entrées du menu de `/fr/admin`, « Users » réservé aux administrateurs | `src/lib/admin/nav.test.ts` "lists every legacy section", "links to the localised back office", "marks the current section as active", "hides the administration section from non-admins", "hides the users section in the local targets (D-4)" ; `Dashboard.svelte.test.ts` ; smoke `/fr/admin` | Porté (ADM-001 `/{locale}/admin`, SPEC D-5) |
| (nouveau) anciennes URL `/admin/...` | `src/routes/admin/[...rest]/page.svelte.test.ts` "old /admin URLs…" (redirection vers `/{locale}/admin/...`, chemin et paramètres conservés) | Ajouté (SPEC D-5) |
| (nouveau) compteurs du tableau de bord | contrat `system.json` "dashboard counts everything for admins", "dashboard counts are scoped to what non-admins own" | Ajouté |

### `tests/Controller/Admin/CalendarControllerTest.php`

| Historique | Réécriture | Statut |
| --- | --- | --- |
| `testCalendarEventsList` (admin : TDC 2025 + Custom event ; ash : TDC 2025 ; visitor : Custom event) | contrat `options.json` "list_event_options returns editable events, latest first" ; `events.json` "list_events is scoped to the events the user owns" ; `calendar.json` "calendar is reserved to admins and the event creators" ; `CalendarPage.svelte.test.ts` | Porté |
| (nouveau) données du calendrier | contrat `calendar.json` (ressources, entrées, couleurs, horaires, tri, filtres d'état) | Ajouté |

### `tests/Controller/Admin/*CrudControllerTest.php`

`runIndexPage` vérifiait les lignes visibles par un utilisateur ; `runNewFormSubmit` /
`runEditFormSubmit` vérifiaient que le formulaire enregistre. Dans la réécriture, les lignes visibles
sont les résultats des commandes `list_*` ; le back-office est construit avec SvelteAdmin
(`docs/SVELTEADMIN.md`), donc les formulaires sont testés au travers des définitions de crud
(`src/lib/admin/cruds/cruds.svelte.test.ts` : valeurs par défaut du state provider, processor →
charge utile documentée de la commande, violations associées à leur champ, actions de suppression)
et des widgets de champ propres à Conventionist (`LayoutFormField.svelte.test.ts`,
`EquipmentField.svelte.test.ts`) ; l'interface générique de liste, de formulaire et de sélection est
couverte par les propres tests de SvelteAdmin. La protection contre les modifications non
enregistrées (Q-19, QUIRKS-2 N-01/N-02) est `src/lib/admin/form-guard.svelte.test.ts`.
Non-régressions de la revue REVIEW-SVELTEADMIN : SA-01 `src/lib/admin/carry-over.svelte.test.ts`
(valeurs saisies conservées lors d'un changement de langue), SA-02
`src/lib/components/admin/fields/DynamicFormField.svelte.test.ts` (un seul chargement des choix
pendant la saisie), SA-03 `src/lib/server/missing-page.test.ts` (HTTP 403) et
`cruds.svelte.test.ts` (erreurs typées), SA-04 et SA-06 `cruds.svelte.test.ts` / `paths.test.ts`.
Identifiants dans le chemin (tour 5) : `src/lib/admin/paths.test.ts` (`adminUrl`, `adminItemUrl`,
redirections historiques et `?id=`), `missing-page.test.ts`, `auth-flows.test.ts` (404/200 sur
`…/view/{id}`), `scripts/smoke-web.sh` (redirections 308, 404).

| Historique | Réécriture | Statut |
| --- | --- | --- |
| `VenueCrudControllerTest` liste admin/visitor | contrat `venues.json` "list_venues is scoped to the venues the user owns" | Porté |
| `VenueCrudControllerTest` création/modification | contrat `venues.json` "create_venue validates the payload", "update_venue enforces ownership", "a non-admin creating a venue becomes one of its creators" (BR-024/OQ-003) ; `cruds.svelte.test.ts` "venues (ADM-004)" (plan et agencement envoyés uniquement s'ils ont changé, éléments conservés listés), `LayoutFormField.svelte.test.ts` (agencement imbriqué) | Porté |
| `FloorCrudControllerTest` liste admin/visitor | contrat `layout.json` "list_floors is scoped through the venue creators" | Porté |
| `FloorCrudControllerTest` création/modification | contrat `layout.json` "create_floor validates the venue and its ownership", "update_floor cannot move a floor to another venue" ; `cruds.svelte.test.ts` "floors, rooms and booths" | Porté (+ lieu verrouillé en modification) |
| `RoomCrudControllerTest` liste/création/modification | contrat `layout.json` "list_rooms is scoped…", "rooms: get, create, update and delete" ; `cruds.svelte.test.ts` "floors, rooms and booths" | Porté |
| `BoothCrudControllerTest` liste/création/modification | contrat `layout.json` "list_booths is scoped…", "create_booth applies defaults and validation", "update_booth may move a booth…" | Porté |
| `EventCrudControllerTest` liste admin/visitor | contrat `events.json` "list_events is scoped to the events the user owns" | Porté |
| `EventCrudControllerTest::testNewAsAdmin`, `testEdit` | contrat `events.json` "create_event generates a unique slug and applies the defaults", "update_event regenerates the slug on rename and keeps the non-admin author", "update_event keeps the regenerated slug unique and public URLs follow it" (BR-005, SPEC D-5) ; `events.test.ts` ; `cruds.svelte.test.ts` "events (ADM-006)" (valeurs par défaut BR-051, champs masqués conservés) | Porté |
| `EventCrudControllerTest::testNewAsNonAdmin` (visitor crée un évènement dans **CPC**, un lieu appartenant à d'autres : succès) | contrat `events.json` "a non-admin can only create events in venues they own" (→ violation sur `venue_id`) | **Écart D-1/OQ-004** |
| `ActivityCrudControllerTest` liste admin/non-admin | contrat `activities.json` "list_activities is scoped to the activities the user created" | Porté |
| `ActivityCrudControllerTest` création (admin, visitor), modification | contrat `activities.json` "create_activity adds a non-admin author to the creators" (BR-024), "get and update activities enforce ownership" ; `cruds.svelte.test.ts` "activities, time slots and schedules" | Porté |
| `ScheduledActivityCrudControllerTest::testIndexAdmin` | contrat `activities.json` "list_scheduled_activities shows submitted schedules and those of owned events" | Porté |
| `ScheduledActivityCrudControllerTest::testIndexVisitor` (uniquement les programmations proposées par visitor) | même scénario : visitor voit aussi les programmations des évènements qui lui appartiennent (`COMMANDS.md`, nécessaire pour examiner les propositions, BR-013/BR-014) | **Écart (périmètre COMMANDS.md)** |
| `ScheduledActivityCrudControllerTest::testNewAsAdmin` | contrat `activities.json` "create_scheduled_activity submits for review when the author is confirmed" (BR-011) | Porté |
| `ScheduledActivityCrudControllerTest::testNewAsNonAdmin` (visitor propose sur le créneau `ed52861f`) | contrat `activities.json` "back-office proposals follow the public slot rules for non-owners" (autorisé sur un créneau ouvert d'un évènement publié acceptant les propositions ; refusé sur les créneaux fermés, les évènements refusant les propositions, les évènements non publiés) | Porté + Écart (REVIEW-1 F-04) |
| (nouveau) acceptation/refus | contrat `activities.json` "accepting a schedule rejects the other open proposals of its slot" (BR-013, OQ-014), "rejecting a schedule" (BR-014), "accept and reject are restricted to the event creators" | Ajouté |
| (nouveau) suppressions avec enfants | contrat `*.json` "delete_* refuses …" (`conflict`, OQ-016) | Ajouté |
| Suppression par lot EasyAdmin (ADM-023, aucun test historique) | contrat `batch.json` (3 scénarios) ; `batch.test.ts` ; `cruds.svelte.test.ts` "deletions from the lists" (une seule confirmation nommant les éléments, refus signalés ; interface de sélection : propres tests de SvelteAdmin) | Ajouté (SPEC D-5) |

### `tests/Entity/EventTest.php`

| Historique | Réécriture | Statut |
| --- | --- | --- |
| `testGetScheduledActivityById` (trouvée via lieu → étage → salle → stand → créneau) | contrat `activities.json` "get_scheduled_activity is visible to its submitter and the event creators" ; `public.json` "get_public_scheduled_activity reports the registration state" | Couvert (recherche SQL, sans parcours d'entités) |

### `tests/Enum/ScheduleActivityStateTest.php`

| Historique | Réécriture | Statut |
| --- | --- | --- |
| `testColor` | `src/lib/components/display/states.test.ts` ; contrat `calendar.json` (couleurs des entrées) | Porté |
| `testCssClass` (`secondary`, `warning text-white`, `danger`, `success`) | `states.test.ts` (`text-bg-secondary`, `text-bg-warning`, `text-bg-danger`, `text-bg-success`) | Écart (helpers de contraste de Bootstrap 5.3, mêmes couleurs) |

### `tests/Twig/ActivityExtensionTest.php`

| Historique | Réécriture | Statut |
| --- | --- | --- |
| `is_user_registered_to_activity` pour chaque fixture de participant, faux pour ash/admin | contrat `public.json` "get_public_event groups…" (`user_registered`), "get_public_scheduled_activity reports the registration state" (`already_registered`) | Couvert |

### `tests/Twig/TypesExtensionTest.php`

| Historique | Réécriture | Statut |
| --- | --- | --- |
| Test Twig `is numeric` (utilisé pour afficher les quantités d'équipement) | N/A : pas de Twig. Les quantités d'équipement sont validées comme entiers (`equipment_invalid`) : contrat `layout.json` "create_booth applies defaults and validation" ; `equipment.test.ts`, `validation.test.ts` | N/A |

### `tests/TestUtils/**`, `tests/Controller/Admin/Utils/**`, `tests/http/**`

Utilitaires (recherche de fixtures, connexion, assertions sur les messages flash, assertions CRUD
génériques) et fichiers HTTP manuels : remplacés par `src/lib/server/db/testing.ts`
(`createTestDatabase`, `createDemoDatabase`, `DEMO`, `FIXED_NOW`, `contextFor`),
`src/lib/components/testing/fixtures.ts` et les exécuteurs de contrat. N/A.

## Écarts volontaires (récapitulatif)

| Comportement historique (vérifié ou permis par les tests historiques) | Réécriture | Décision |
| --- | --- | --- |
| Un visiteur crée un évènement dans un lieu qui ne lui appartient pas | violation sur `venue_id` | D-1, OQ-004 |
| Une proposition/inscription anonyme avec l'e-mail d'un compte existant est rattachée à ce compte | violation `email_requires_login` | D-3, OQ-018 |
| `GET /logout` | commande POST `logout` | D-1, OQ-036 |
| Le `_target_path` de connexion pouvait rediriger n'importe où | chemins de même origine uniquement | D-1, OQ-023 |
| Liste des programmations d'un visiteur = programmations qu'il a proposées | + programmations des évènements qui lui appartiennent | COMMANDS.md (les créateurs d'évènement examinent les propositions) |
| Propositions du back-office acceptées sur n'importe quel créneau | même règle que le formulaire public pour les non-propriétaires | REVIEW-1 F-04 |
| Propositions created/pending/rejected lisibles sur la page publique d'inscription | `not_found` | REVIEW-1 F-18 |
| Évènements non publiés non modifiables / affichés | `is_published` modifiable, masqué des commandes publiques | D-3, OQ-010 |
| Liens de connexion, d'inscription et de réinitialisation partout | masqués dans les cibles locales ; l'administrateur local propose et inscrit | D-4 |
| Aucune limitation de débit | 429 `too_many_requests` sur les écritures anonymes d'authentification/publiques | REVIEW-1 F-05 |
