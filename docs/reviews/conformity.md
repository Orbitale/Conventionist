# Conformité à la demande et aux spécifications

> **Relevé du 25/12/2026, en grande partie dépassé.** L'état à jour est dans
> [`verification-2026-12-26.md`](verification-2026-12-26.md). Une relecture rapide du code le 26/12
> trouve corrigés les écarts 1 à 5, 7 à 9, 11, 14, 16 à 19, 21, 23, 25, 31 et 33, et la correction du
> 6 en partie. Les autres (10, 12, 13, 15, 20, 22, 24, 26 à 30, 32) n'ont pas été recontrôlés un par un.

Contrôle par **lecture du code**, le 25/12/2026. Aucun test ni navigateur n'a été lancé : quand un
test est cité, il existe, mais son résultat n'a pas été constaté ici.

Lu en entier : l'interface (`frontend/src`), hors quelques petits composants de compte. Lu de façon
ciblée : le backend (évènements, séances, plans, inscriptions, candidatures, e-mails, démonstration,
anonymisation, limites des champs). Non lu : le code Rust de l'application mobile. Le backend était
modifié par un autre agent pendant la relecture : les numéros de ligne peuvent bouger.

Abréviations de chemins : `lib/` = `frontend/src/lib/` ; `(site)/`, `(account)/`, `(manage)/` =
`frontend/src/routes/[locale=locale]/…/`.

## 1. Écarts à corriger

### Importants

1. **Les nouveaux postes bénévoles sont proposés au public par défaut** (BENO-R4, DEC-26 : contredit).
   `lib/volunteers/PostForm.svelte:55` met `public: post?.public ?? true` ; l'API, elle, a le bon
   défaut (`backend/src/ApiResource/Volunteer/VolunteerPostInput.php`). Un poste « Sécurité » ou
   « Caisse » créé sans décocher la case paraît sur le site. → `?? false`, et un test.
2. **Les plans sont cachés tant que le programme n'est pas publié** (EVT-14 : contredit).
   `lib/site/EventNav.svelte:13` retire l'entrée « Plans » ; `(site)/e/[slug]/maps/+page.svelte:27`
   et `:52` affichent « programme à venir » à la place. Le serveur sait pourtant déjà les servir sans
   lien (`MapProvider.php`, `scheduleLinks`), et `MapView` sait les afficher ainsi. → retirer ces
   trois conditions.
   Même cause hors ligne (HL-05) : `lib/site/preload.ts:39` et `lib/account/preload.ts:150`
   abandonnent avant de charger les plans. → n'y conditionner que séances et emplacements.
3. **La page d'un évènement ne montre ni les plans ni le programme** (PUB-02 : partiel).
   `(site)/e/[slug]/+page.svelte:28` n'a qu'un bouton « Voir le programme », présent même quand rien
   n'est publié. → ajouter une section « Plans » et une section « Programme », avec « Programme à
   venir » sinon.
4. **Un bénévole ne peut pas envoyer sa candidature sans choisir d'horaire** (BEN-01 : contredit).
   La spécification rend les souhaits facultatifs et l'API les accepte vides, mais
   `lib/site/VolunteerForm.svelte:53` et `:59` refusent l'envoi. Quelqu'un qui n'a rempli que ses
   disponibilités est bloqué. → retirer la règle `nothing`, et adapter
   `frontend/e2e/public-forms.spec.ts:202` qui l'attend.
5. **Les propositions retenues disparaissent de la file à traiter** (PROP-07 : partiel).
   `(manage)/manage/events/[id]/proposals/+page.svelte:27` filtre par défaut sur `submitted` seul.
   Une activité retenue sans horaire risque d'être oubliée. L'API
   n'accepte qu'un état à la fois, mais sans filtre elle classe déjà les envoyées puis les retenues en
   tête (`backend/src/State/Proposal/ProposalProvider.php:105`). → au plus simple, « Toutes » par
   défaut ; sinon un filtre « À traiter » côté API.
6. **« Vous avez déjà… » sans moyen d'y aller** (INS-04, BEN-03 : partiel). Connecté, une seconde
   inscription ou candidature donne un message sans lien (`lib/i18n/fr/public.json:205` et `:212`),
   alors que l'API renvoie `registrationId` et `volunteerId`. Pour le bénévolat, la personne a rempli
   tout le formulaire avant de l'apprendre. → lien vers `/account/registrations/{id}` ou
   `/account/volunteering/{id}` ; et, dans `(site)/e/[slug]/volunteer/+page.svelte`, remplacer le
   formulaire par ce lien si une candidature est en cours.
7. **Confirmation bénévole trompeuse.** `(site)/link/volunteering-confirm/+page.svelte:27` affiche
   « Votre candidature est transmise » pour tout état autre que « à confirmer », donc aussi pour une
   candidature refusée ou retirée. → réserver ce message à `pending` et `accepted`.
8. **Heure répétée au passage à l'heure d'hiver** (RT-01 : contredit). `lib/site/ranges.ts:27` prend
   la première occurrence sans demander, pour les plages des bénévoles et des animateurs ;
   `lib/schedule/days.ts:84` fait de même dans la frise. Une nuit de convention fin octobre serait
   décalée d'une heure. → réutiliser le choix déjà présent dans `lib/ui/time/DateTimeField.svelte`.

### Moyens

9. **Pas de zoom à deux doigts dans l'éditeur de plans** (PLAN-05 : partiel).
   `lib/maps/MapEditor.svelte:510` ne traite que Ctrl + molette ; `touch-action` (`:1002`, `:1034`,
   `:1057`) empêche le geste natif. Les boutons de zoom marchent. → gérer deux pointeurs simultanés.
10. **Export et impression des plans incomplets** (PLAN-10 : partiel). Un gestionnaire d'évènement
    qui ne gère pas le lieu n'a l'export que sur le site public, donc pas avant publication :
    `(manage)/manage/events/[id]/settings/maps/+page.svelte` n'offre aucun aperçu. Aucune page de plan
    n'a de bouton « Imprimer » ; dans l'application mobile, qui n'a pas de menu d'impression, c'est
    impossible. → aperçu avec `MapView` et `exportSlug` dans cette page ; bouton « Imprimer » à côté de
    `MapExport` (`lib/maps/MapView.svelte:138`).
11. **Pas de commentaire sur un horaire proposé** (BEN-01 : partiel). L'API l'accepte et
    l'organisation l'affiche (`lib/volunteers/WishRow.svelte:103`), mais ni `lib/site/WishesField.svelte`,
    ni `lib/site/WishAdd.svelte`, ni `toWishes` (`lib/site/volunteer-form.ts`) ne le proposent.
    → champ facultatif « Commentaire ».
12. **Affectations sans plan** (BEN-04 : partiel). `(account)/account/volunteering/[id]/+page.svelte:201`
    donne le lieu en texte seul. → lien vers le plan ou vers la page de l'emplacement.
13. **« Voir le plan » de « Ma séance » mène à la liste générale** (PROP-09 : partiel), et à une page
    vide avant la publication du programme : `(account)/account/sessions/[id]/+page.svelte:102`.
    → ouvrir le plan sur l'emplacement de la séance ; masquer le lien s'il n'y a pas de plan.
14. **Suivi par lien, sans compte : informations manquantes.** `lib/site/VolunteeringSummary.svelte`
    ne montre pas la réponse de l'organisation (`decisionMessage`), alors que l'espace connecté la
    montre. Or l'e-mail sans compte ne contient volontairement pas ce message : la personne ne le lit
    nulle part. L'API l'expose déjà (`VolunteeringByLink.php:136`). → l'afficher.
15. **Emplacement souhaité limité avant la publication du programme** (PROP-04 : partiel).
    `lib/activities/offer.ts:50` ne connaît alors que les emplacements des créneaux proposables.
    → lecture des emplacements réservée aux comptes connectés (ajout d'API), ou champ de texte libre.
16. **Le tableau de bord envoie au mauvais endroit** (EVT-03 : partiel).
    `(manage)/manage/events/[id]/+page.svelte:50-51` envoie candidatures et demandes vers
    `/volunteers` ; l'accueil, lui, va à `/volunteers/people` (`lib/manage/home.ts:37`). Les alertes
    (`:139`) sont du texte sans lien. → `/volunteers/people`, `/volunteers/requests`, et un lien par
    alerte grâce à ses sujets. Commentaire périmé en `:25`.
17. **Feuilles de pointage bénévoles sans choix du jour** (BENO-12 : partiel).
    `(manage)/manage/events/[id]/volunteers/exports/+page.svelte:63` imprime tous les créneaux de tous
    les jours. → filtres jour et poste (réutiliser `lib/schedule/DayPicker.svelte`).
18. **Textes légaux à saisir en HTML.** `(manage)/manage/instance/settings/+page.svelte:263` et `:278`
    utilisent une zone de texte brute, alors que les descriptions ont un éditeur.
    → `lib/events/RichTextField.svelte`.
19. **Refus de supprimer une activité sans dire pourquoi** (RT-03 : partiel).
    `(account)/account/activities/[id]/+page.svelte:59` ignore la liste `blockers` renvoyée par l'API.
    → l'afficher, comme `lib/venues/BlockedNotice.svelte`.
20. **Aperçu avant publication simplifié** (EVT-06 : partiel).
    `(manage)/manage/events/[id]/settings/publication/+page.svelte:110` montre un résumé : ni accès, ni
    accessibilité, ni billetterie, ni contact, ni boutons. → extraire le corps de la page publique dans
    un composant commun.

### Mineurs

21. **Longueurs différentes de l'annexe A** (RT-08 : partiel). Nom limité à 100 au lieu de 120 :
    `lib/site/VolunteerForm.svelte:130`, `lib/site/VolunteeringEdit.svelte:88`,
    `lib/site/PartyFields.svelte:62` et `:95`, `lib/account/ProfilePanel.svelte:66`,
    `(account)/account/(anonymous)/register/+page.svelte:102`. E-mail à 180 au lieu de 254 :
    `VolunteerForm.svelte:143`, `lib/site/RegistrationForm.svelte:119`,
    `(site)/registrations/+page.svelte:59`. Textes à 1 000 au lieu de 2 000 : `VolunteerForm.svelte:193`
    et `:204`, `VolunteeringEdit.svelte:115` et `:123`, `lib/volunteers/PostForm.svelte:178`,
    `DecisionModal.svelte:63`, `WishRow.svelte:165`, `PersonForm.svelte:82`. → constantes communes.
22. **État hors de l'URL** (RT-06 : partiel) : page des journaux
    (`(manage)/manage/venues/[id]/journal/+page.svelte:22`,
    `(manage)/manage/events/[id]/settings/journal/+page.svelte:19`), recherche et filtre de
    `lib/instance/SupervisionList.svelte:15`, recherche de `lib/registrations/SessionAttendees.svelte:38`.
23. **Structure des titres** (A11Y-02 : partiel). Saut de h1 à h3 : `lib/account/ItemCard.svelte:36`
    sous le titre de page dans `account/invitations`, `account/volunteering` et `account/propose`.
    Deux h1 en cas d'accès refusé : `lib/volunteers/VolunteersPage.svelte:70` et
    `lib/badges/BadgesPage.svelte:36`, car `AccessDenied` a son propre h1. → niveau de titre en
    paramètre.
24. **Groupe de plages mal nommé** : `lib/site/RangesField.svelte:57` prend le libellé du bouton
    « Ajouter… » comme nom du groupe. → libellé propre au groupe.
25. **Champs facultatifs non signalés dans les listes** : `lib/ui/form/SelectField.svelte` n'ajoute pas
    « (facultatif) », contrairement à `TextField.svelte:44`.
26. **Retrait d'une invitation sans confirmation** : `lib/events/ManagersPanel.svelte:171`,
    `lib/venues/MembersPanel.svelte:180`, `lib/activities/HostsPanel.svelte:131`,
    `lib/volunteers/TeamLeads.svelte:108`. Retirer une personne en demande une.
27. **Boutons différents pour la même action** : « Annuler » en `tertiary` dans l'espace personnel
    (`lib/account/VolunteeringEdit.svelte:138`, `lib/activities/ProposalEdit.svelte:85`), `secondary`
    dans l'organisation ; retraits en `ghost` pour les badges et les inscrits, `danger-tertiary`
    ailleurs.
28. **Liens de création encore actifs hors ligne** : `AppLink class="bx--btn"` au lieu d'`ActionButton`
    dans `volunteers/teams`, `volunteers/people`, `volunteers/planning`, `badges` et `instance/users`.
    L'envoi reste bien bloqué ; on s'en rend seulement compte plus tard.
29. **Vocabulaire et dates** : « Candidature » et « Mon bénévolat » pour la même fiche ; dates longues
    avec le jour sur le site, format moyen dans l'organisation ; types d'activité traduits trois fois
    (`site.types`, `activities.type`, `schedule.activityType`).
30. **« Mes évènements » vide sans bouton dans le message** (bouton présent en haut de page) :
    `(manage)/manage/events/+page.svelte`.
31. **Offres de bénévolat limitées à 5** sans « voir plus » :
    `(account)/account/volunteering/+page.svelte:46`.
32. **Évènements accueillis par un lieu sans lien**, même pour qui les gère :
    `(manage)/manage/venues/[id]/+page.svelte:122`.
33. **Page provisoire livrée** : `(manage)/manage/_kit/+page.svelte`, hors menu mais ouverte par
    l'adresse, avec `lib/i18n/{fr,en}/kit.json`. Elle appelle une API qui n'existe pas en production.
    → l'exclure du build ; des tests de `shell` et `offline` s'en servent.

## 2. Code en double ou mort

À fusionner en priorité :

- quatre panneaux « personnes et invitations » (790 lignes) : `lib/events/ManagersPanel`,
  `lib/venues/MembersPanel`, `lib/activities/HostsPanel`, `lib/volunteers/TeamLeads` ;
- `VolunteeringEdit` et `RegistrationEdit`, chacun en double dans `lib/account` et `lib/site` : c'est
  la cause des longueurs différentes (écart 21) ;
- `Period`, `dayLabel`, `timeRange` : `lib/site/format.ts`, `lib/schedule/days.ts`, `lib/account/when.ts` ;
- `ACTIVITY_TYPES` : `lib/site/schedule.ts:144` et `lib/activities/activity.ts:5`, plus
  `lib/schedule/activity-types.ts` ;
- modales de décision : `lib/volunteers/DecisionModal`, `lib/proposals/DecisionModal`,
  `lib/registrations/CancelModal`, au-dessus de `events/ActionModal` et `volunteers/FormModal` ;
- journaux d'évènement et de lieu, presque identiques.

Mort : clés `common.placeholder.*`, `instance.users.open`, `session.signedInAs` ; opérations d'API
que l'interface n'appelle jamais (`revokeSessionByFingerprint`, `listMapLegend`, `getVenueOverview`) ;
`NotImplementedProcessor`, encore déclaré sur des ressources qui semblent en lecture seule.

## 3. Doutes

- **Démonstration en ligne** : la remise à zéro toutes les 24 h est codée et testée ; la mise en
  service de `demo.conventionist.app` ne se vérifie pas dans le dépôt.
- **Application mobile** : le côté Rust (partage de fichiers, impression, stockage du jeton) n'a pas
  été lu. iOS est reporté par la spécification (MOB-07, R2).
- **À constater dans un navigateur** : contrastes (A11Y-03), taille des cibles et zoom à 200 %
  (A11Y-07), même comportement hors ligne dans Firefox (HL-06).
- **A11Y-09** : axe est branché dans `frontend/e2e/fixtures/index.ts:390`, mais le fichier demandé
  `frontend/e2e/a11y-exclusions.ts` n'existe pas, et la couverture de chaque route n'est pas prouvée.
- **Préchargement des gestionnaires** limité à 5 évènements (`lib/events/preload.ts:32`,
  `lib/volunteers/preload.ts:19`) : la spécification dit « chaque évènement ».

## 4. Demande d'origine, exigence par exigence

« Fait » : écran, opération d'API et test existent. Tests backend dans `backend/tests/`, e2e dans
`frontend/e2e/`.

| # | Exigence | État | Interface | API | Test |
|---|---|---|---|---|---|
| 1 | De vraies pages par usage, pas de CRUD | fait | `(site)`, `(account)`, `(manage)` | `backend/src/ApiResource` | e2e `manage-home` |
| 2 | Rôles super-admin, admin, organisateur, bénévole, participant | fait | `(manage)/manage/instance/users/[id]` | `Security/Voter/ObjectVoter.php` | `Security/MatrixTest` |
| 3 | Cloisonnement des rôles | fait | `lib/session/RequireRight.svelte` | `Security/Voter/ObjectVoter.php` | `Security/Review/IsolationReviewTest` |
| 4 | Étage, salle, stand | fait | `lib/venues/LocationTree.svelte` | `State/Venue/LocationProcessor.php` | `Venue/LocationTest` |
| 5 | Créneaux définissables et modifiables | fait | `(manage)/manage/events/[id]/schedule` | `State/Schedule/TimeSlotProcessor.php` | `Schedule/TimeSlotTest` |
| 6 | Activité sur stand, salle ou étage | fait | `lib/schedule/SlotFields.svelte` | `State/Schedule/TimeSlotProcessor.php` | `Schedule/Unit/OverlapRuleTest` |
| 7 | Proposer librement une activité | fait | `(account)/account/(anonymous)/propose` | `State/Proposal/ProposalProcessor.php` | `Proposal/ProposalTest` |
| 8 | Suggérer des créneaux | partiel (15) | `lib/activities/offer.ts` | `State/Proposal/Suggestions.php` | `Proposal/ProposalTest` |
| 9 | Les gestionnaires placent les activités | partiel (5) | `lib/proposals/PlaceProposal.svelte` | `State/Schedule/SessionPlacement.php` | e2e `proposals` |
| 10 | Ouvrir et fermer les inscriptions par activité | fait | `lib/schedule/SessionSettingsForm.svelte` | `State/Schedule/SessionProcessor.php` | `Schedule/SessionTest` |
| 11 | Nombre maximal de personnes | fait | `lib/schedule/SessionSettingsForm.svelte` | `State/Registration/RegistrationRules.php` | `Concurrency/RegistrationGaugeTest` |
| 12 | S'inscrire seul | fait | `lib/site/RegistrationForm.svelte` | `State/Registration/RegistrationBook.php` | `Registration/RegistrationTest` |
| 13 | S'inscrire en groupe | fait | `lib/site/PartyFields.svelte` | `State/Registration/RegistrationRules.php` | `Registration/RegistrationTest` |
| 14 | Planning bénévole faiblement lié aux activités | fait | `(manage)/manage/events/[id]/volunteers/planning` | `State/Schedule/LinkedShifts.php` | `Volunteer/StaffingTest` |
| 15 | Bénévoles avant et après l'évènement | fait | `lib/volunteers/ShiftForm.svelte` | `State/Volunteer/VolunteerShiftProcessor.php` | `Volunteer/StaffingTest` |
| 16 | Bénévoles sur une salle ou un étage | fait | `lib/volunteers/PostForm.svelte` | `State/Volunteer/VolunteerPostProcessor.php` | `Volunteer/OrganizationTest` |
| 17 | Vérifier qu'il y a assez de bénévoles | fait | `lib/volunteers/CoverageMatrix.svelte` | `State/Event/EventStats.php` | `Volunteer/StaffingTest` |
| 18 | Formulaire public sur postes prédéfinis | contredit (1, 4) | `lib/site/VolunteerForm.svelte` | `State/Volunteer/VolunteerApplicationProcessor.php` | `Volunteer/ApplicationTest` |
| 19 | Créneaux définis ou autres créneaux | partiel (11) | `lib/site/WishesField.svelte` | `State/Volunteer/VolunteerApplications.php` | `Volunteer/ApplicationTest` |
| 20 | Créneaux personnalisés (buvette, entrée) | fait | `lib/site/WishAdd.svelte` | `State/Volunteer/ShiftWishProcessor.php` | `Volunteer/VolunteeringTest` |
| 21 | Site public accessible | partiel (23, 24) | `(site)` | `State/Schedule/ScheduleProvider.php` | e2e `public` |
| 22 | Programme en liste et chronologie de plusieurs jours | fait | `(site)/e/[slug]/schedule` | `State/Schedule/ScheduleProvider.php` | `Schedule/PublicScheduleTest` |
| 23 | Badges PDF des bénévoles | fait | `(manage)/manage/events/[id]/badges/[typeId]` | `State/Badge/BadgePdfProcessor.php` | `Badge/BadgeRendererTest` |
| 24 | Badges différents pour les animateurs | fait | `(manage)/manage/events/[id]/badges` | `State/Badge/BadgePeople.php` | `Badge/BadgeApiTest` |
| 25 | Listes libres (staff, sécurité, infos, presse…) | fait | `lib/badges/TypeForm.svelte` | `State/Badge/BadgeEntryProcessor.php` | `Badge/BadgeApiTest` |
| 26 | Plan : image de fond et variantes | fait | `lib/maps/MapForm.svelte` | `State/Venue/MapProcessor.php` | `Venue/MapTest` |
| 27 | Marqueurs et polygones | partiel (9) | `lib/maps/MapEditor.svelte` | `State/Venue/MapElementProcessor.php` | `Venue/MapTest` |
| 28 | Plan interactif menant au planning de la salle | partiel (2) | `(site)/e/[slug]/maps` | `State/Venue/MapProvider.php` | `Venue/MapTest` |
| 29 | Liste des éléments visibles | fait | `lib/maps/MapView.svelte` | `State/Venue/MapProvider.php` | `lib/maps/legend.test.ts` |
| 30 | Export PNG | partiel (10) | `lib/maps/export-png.ts` | sans objet | `lib/maps/export-png.test.ts` |
| 31 | Numéros automatiques, renumérotation | fait | `lib/maps/RenumberModal.svelte` | `State/Venue/MapElementProcessor.php` | `Venue/Unit/MapNumberingTest` |
| 32 | Numéro manuel sans doublon | fait | `lib/maps/MapEditor.svelte` | `State/Venue/MapElementProcessor.php` | `Concurrency/MapNumbersTest` |
| 33 | Aucun paiement | fait | lien externe de billetterie seulement | sans objet | sans objet |
| 34 | Carbon et présentation SvelteAdmin | fait | `lib/manage/layout/ManageLayout.svelte` | sans objet | `ManageLayout.svelte.test.ts` |
| 35 | Site complet et API faciles à héberger | fait | `docs/INSTANCES.md` | `compose.prod.yaml` | `Security/CheckDeploymentCommandTest` |
| 36 | Application reliée à une instance par son adresse | fait | `lib/instances/AddInstance.svelte` | `State/Instance/InstanceProvider.php` | `lib/instances/instances.svelte.test.ts` |
| 37 | Mêmes fonctions sur mobile | partiel (9, 10) | `frontend/src-tauri` | la même | e2e `mobile` |
| 38 | Hors ligne : réseau d'abord, puis cache | partiel (2) | `lib/offline/cache.ts` | sans objet | `lib/offline/cache.svelte.test.ts` |
| 39 | Bandeau hors ligne, modifications interdites | fait | `lib/offline/OfflineBanner.svelte` | sans objet | `lib/offline/network.test.ts` |
| 40 | Même chose dans le navigateur | non vérifiable | `lib/offline/service-worker.ts` | sans objet | e2e `offline` |
| 41 | API séparée (Symfony, API Platform) | fait | client généré | `backend/` | `Contract/ApiContractTest` |
| 42 | Spécification OpenAPI partagée | fait | `frontend/openapi.json` | la même | `Contract/ApiContractTest` |
| 43 | Plus d'application entièrement locale | fait | `lib/instances` | sans objet | sans objet |
| 44 | Données d'exemple | fait | sans objet | `backend/src/DataFixtures` | `Demo/ExampleDataTest` |
| 45 | Démonstration remise à zéro toutes les 24 h | non vérifiable (code fait) | `lib/site/DemoLink.svelte` | `Security/Demo/DemoSchedule.php` | `Demo/DemoResetTest` |
| 46 | Ajouter ses propres pages au site public | fait | `docs/CUSTOMIZING.md`, `lib/site/example` | sans objet | e2e `public-custom` |

Bilan : 34 faites, 9 partielles, 1 contredite, 0 absente, 2 non vérifiables.

## 5. Spécifications de la première livraison

193 exigences (149 fonctions et 44 règles ; tout ce qui est marqué R2 est exclu).

| État | Nombre | Identifiants |
|---|---|---|
| Contredit | 4 | BEN-01, BENO-R4, EVT-14, RT-01 |
| Partiel | 17 | A11Y-02, BEN-03, BEN-04, BENO-12, EVT-03, EVT-06, HL-05, INS-04, PLAN-05, PLAN-10, PROP-04, PROP-07, PROP-09, PUB-02, RT-03, RT-06, RT-08 |
| Absent | 0 | |
| Non vérifiable sans navigateur ou serveur en ligne | 5 | A11Y-03, A11Y-07, A11Y-09, DEMO-02, HL-06 |
| Fait, d'après la lecture | 167 | les autres |
