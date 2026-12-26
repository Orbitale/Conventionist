# REVIEW-SVELTEADMIN : audit du back office migré sur SvelteAdmin

> **Archive.** Ce document décrit une version de Conventionist dont le code a été supprimé du dépôt
> (dernier état : commit `bef2e56`). Il ne décrit pas l'application actuelle : voir
> `docs/FUNCTIONAL-SPECS.md`, `docs/ARCHITECTURE.md` et `docs/API-CONTRACT.md`.

Date : 2026-12-15. Périmètre : back office Conventionist (`/{locale}/admin/...`) après la migration sur
SvelteAdmin (thème Bootstrap, `@orbitale/svelte-admin` en `link:../../SvelteAdmin`, `dist/` régénéré
à 13:30, aucun fichier de `src/lib` plus récent que `dist/index.js` sauf `Actions.test.ts`).
Références : `docs/SVELTEADMIN.md`, `docs/SPEC.md` (ADM-*, D-1..D-6), `docs/reviews/QUIRKS-1.md`,
`docs/reviews/QUIRKS-2.md`, copie de l'admin écrit à la main dans
`/tmp/claude-1000/s/986408069684/scratchpad/old-admin-routes/` (comparaison).

Revue en lecture seule : aucun code de production ni de test n'a été modifié, aucune opération git.

## 1. Méthode

- **Serveur isolé** (pour pouvoir créer, modifier et supprimer sans toucher la base partagée) :
  `VITE_APP_TARGET=web DATABASE_PATH=<scratch>/rev.db DATABASE_SEED=demo RATE_LIMIT_MAX=5000
  RATE_LIMIT_IP_MAX=50000 pnpm exec vite dev --port 4900 --strictPort --bypass-lock`, arrêté à la fin.
  Le serveur partagé `http://localhost:1420` n'a pas été redémarré. Contrôles anonymes uniquement
  (statuts 303 vers `/login` et `/connexion`, `/admin/venues` en 200 puis redirection côté client) :
  `admin`/`admin` y est refusé (base différente), je n'ai pas insisté pour ne pas déclencher le limiteur.
- **Démo statique** : `pnpm build:demo` (code de sortie 0, « Wrote site to "build-demo" ») servi par un
  petit serveur statique sur `127.0.0.1:4910` (arrêté à la fin).
- **Navigateur** : Playwright + chrome-headless-shell 1255, locale `en-US` (balayage FR en `fr-FR`),
  1280×900 et 390×844, thème clair et sombre. Comptes `admin`, `ash`, `visitor` (organisateurs non
  admin). 25 activités « Bulk activity NN » créées par l'API pour tester la pagination.
- Scripts : `/tmp/claude-1000/s/986408069684/scratchpad/review-sa/t01.mjs` … `t19.mjs`
  (`lib.mjs` = lancement et connexion). Captures (46 fichiers) :
  `/tmp/claude-1000/s/986408069684/scratchpad/review-sa/shots/`, citées par nom ci-dessous.

Sévérités : **P0** bloquant / violation de spec ou de sécurité, **P1** fonctionnalité manquante ou
régression visible, **P2** qualité. **[live]** = reproduit dans le navigateur, **[code]** = lu dans le code.

## 2. Synthèse

| | P0 | P1 | P2 | Total |
|---|---|---|---|---|
| Régressions par rapport à l'admin écrit à la main / QUIRKS | 0 | 2 | 9 | 11 |
| Intégration Conventionist (qualité / sécurité) | 0 | 2 | 4 | 6 |
| SvelteAdmin (cœur + thème Bootstrap) | 0 | 1 | 5 | 6 |
| **Total** | **0** | **5** | **18** | **23** |

(Les identifiants vont de SA-01 à SA-24 ; SA-18 n'est pas utilisé.)

Rien de bloquant côté sécurité : l'authz reste appliquée côté serveur (un organisateur qui ouvre l'URL
d'une entité d'un autre reçoit `forbidden`, les boutons de suppression et la case « tout
sélectionner » sont absents pour lui, le CRUD Users répond « You are not allowed to do this. »).
Les cinq P1 :

1. **SA-01** Changer de langue sur un formulaire modifié **efface la saisie sans avertir** (nouveau et
   édition). C'est une régression de N-01 et Q-19.
2. **SA-02** Chaque frappe dans un formulaire qui contient un `DynamicField` envoie une requête API
   (`list_venue_options` ×12 pour 12 caractères).
3. **SA-03** Entité interdite : « No element found with this identifier. » suivi de la clé brute
   `errors.forbidden`, en HTTP 200.
4. **SA-04** Paramètres de liste invalides : `?sort[foo]=ASC` affiche une erreur avec le message
   développeur, et `?page=99` affiche « Page 99 of 2 » et une liste vide. Régression de Q-15
   (« bogus params ignored, page clamp »).
5. **SA-19** (SvelteAdmin) `CrudView` et `CrudEdit` affichent toute erreur de chargement comme
   « introuvable », avec `error.message` brut. C'est la cause de SA-03.

Ce qui marche (vérifié en live) :
- **Listes** : tri, recherche (debounce, multi-mots, accents), pagination, filtres et état dans l'URL.
  Retour arrière depuis une fiche, rechargement et lien profond restaurent la liste : **le Q-15 est
  enfin corrigé** pour le scénario d'origine.
- **Sélection et suppressions** : la sélection survit à la recherche (« 20 items selected (18 not
  shown) ») et la confirmation nomme les éléments (N-03 corrigé). Batch delete avec refus expliqué.
  Suppression unitaire avec Cancel focalisé, et Entrée annule.
- **Accept/reject** : liste et fiche, avec l'aperçu des propositions rejetées (Q-24).
- **Garde « modifications non enregistrées »** : lien du menu, bouton Retour (sans entrée
  d'historique supplémentaire, N-02 corrigé), `beforeunload`.
- **Création depuis un créneau** : `?slot_id=` (créneau verrouillé, champ caché, retour au calendrier).
- **Fiches lieu** : copie de lieu, éditeur imbriqué étages/salles/stands, upload de plan (et rejet
  d'un faux PNG).
- **Utilisateurs** : règles de mot de passe et invitation sans mot de passe.
- **Pages, thème, langues** : titres de page (Q-05), mode sombre, FR complet (aucune clé brute dans
  les 23 pages balayées, hors SA-03), redirections des anciennes URL (308), démo statique
  (CRUD + persistance au rechargement).
- **Clavier** : lien d'évitement, focus piégé dans le tiroir mobile et Escape.

## 3. Constats

### 3.1 Régressions par rapport à l'admin précédent et aux corrections QUIRKS

#### SA-01 — P1 — Le changement de langue efface les modifications d'un formulaire, sans avertissement [live]
- **Reproduction** : `/en/admin/venues/edit?id=<CPC>`, nom → « Renamed venue unsaved », ville → « Lyon »,
  menu langue → Français. Résultat : URL `/fr/admin/venues/edit?id=…`, nom revenu à la valeur
  enregistrée et ville revenue à « Le Puy » (t08 : `name= Custom`, `city Paris` sur le lieu Custom).
  Même chose sur `/en/admin/activities/new` : nom et description vidés (t07 : `name=  desc ` après le
  changement). Aucune modale, car la garde laisse passer les changements de langue
  (`form-guard.svelte.ts:290-297`, `isLocaleSwitch`).
- **Pourquoi** : QUIRKS-2 N-01 avait été corrigé avec la règle « un changement de langue garde le
  formulaire ». Aujourd'hui, la garde suppose toujours que le formulaire survit, mais ce n'est plus
  vrai : la saisie est perdue en silence (Q-19 régressé pour ce chemin).
- **Cause [code]** : `getDashboard()` construit un `DashboardDefinition` **par locale**
  (`src/lib/admin/dashboard.ts:124-135`). La page de l'opération
  (`src/routes/[locale=locale]/admin/[crud]/[operation]/+page.svelte:17-31`) reçoit donc de
  nouveaux objets `crud`/`operation`. Le `{#key}` (`:103`) ne change pas, mais les opérations
  New/Edit du thème rappellent le state provider avec la nouvelle opération et réinitialisent
  les valeurs.
- **Correction** : un seul dashboard indépendant de la locale (les libellés sont déjà des clés
  traduites par `$_`) ou un cache des valeurs typées entre les deux instances. À défaut, ne plus
  exempter le changement de langue dans `guardNavigation` quand le formulaire est modifié. Ajouter un
  test de composant « switch locale keeps typed values ».
- **Responsable** : svelte-developer.

#### SA-04 — P1 — Paramètres de liste invalides : erreur ou page vide au lieu d'être ignorés [live]
- **Reproduction** : `/en/admin/activities/list?sort[foo]=ASC` affiche « An error occured when loading
  data. Invalid argument `sort`: expected one of name, max_number_of_participants, created_at »
  (`04-bogus-sort.png`) et produit un 400 dans la console. `?page=99` affiche « No results. » et
  « Page 99 of 2 (28 items) » sans aucune page active (`04-page99.png`). `?page=abc` est bien ignoré.
- **Pourquoi** : QUIRKS-2 avait validé « page clamp (`?page=99` → last page), bogus params ignored ».
  Un lien partagé ou ancien suffit à casser la liste, et le message expose le contrat interne.
- **Cause [code]** : `listQuery()` (`src/lib/admin/crud-api.ts:41-60`) accepte n'importe quel champ
  qui correspond à `/^[a-z_]+$/` au lieu de se limiter aux champs `sortable` du `List`. Le nombre de
  pages vient de la réponse sans borner `page` (`toPaginatedResults`, `:71-74`).
- **Correction** : filtrer `sort` sur les champs triables de l'opération, borner `page` à
  `[1, pages]` (ou refaire la requête avec la dernière page) et remplacer l'URL (`replace`).
- **Responsable** : svelte-developer (+ SA-CORE pour une validation générique dans `ListState`).

#### SA-05 — P2 — Tableaux plus larges que l'écran, même sur bureau [live]
- **Ce qui se passe** : à 1280 px, la colonne d'actions sort de l'écran sur Events
  (table 1303 px pour 976 px visibles), Booths (1042/976) et Scheduled activities (992/976, bouton
  « Calendar » coupé, `02-list-scheduled-activities.png`, `01-events-list.png`). À 390 px, les tables
  font de 1115 à 1416 px de large (`14-m-_fr_admin_events_list.png`) : il faut faire défiler
  1000 px pour atteindre « Accepter / Rejeter ». L'ancien admin masquait les colonnes secondaires
  par breakpoint (`old-admin-routes/events/+page.svelte:13-40`, `d-none d-md-table-cell`…), et la
  colonne « Time slot » de la programmation coupe chaque ligne sur 8 lignes.
- **Correction** : une option de colonne `class`/`responsive` dans SvelteAdmin (ou
  `attributes.class` sur le `th`/`td`) et la remise des classes de l'ancien admin. Libellé court du
  créneau en liste.
- **Responsable** : SA-BOOTSTRAP + svelte-developer.

#### SA-06 — P2 — Pages « introuvables » et opérations inexistantes en HTTP 200 [live]
- `/fr/admin/nope` (section inconnue), `/fr/admin/venues/nope/delete` et
  `/fr/admin/scheduled-activities/edit?id=<id>` (opération inexistante) répondent **200** avec une page
  404. Seuls les identifiants inconnus d'opérations existantes répondent 404
  (`/en/admin/events/view?id=00000000-…` → 404). C'est une régression partielle de Q-04.
- `/fr/admin/venues/delete` est pris pour un ancien identifiant et redirige (308) vers
  `/fr/admin/venues/view?id=delete` (`legacyAdminTarget`, `src/lib/admin/paths.ts:221-240` :
  `delete` n'est pas dans `ADMIN_OPERATIONS`).
- Un 403 (SA-03) est lui aussi servi en 200.
- **Correction** : `error(404)` dans `[crud]/+page.ts` et `[crud]/[operation]/+page.ts` quand la section
  ou l'opération n'existe pas pour cette crud, et ajouter les noms d'opérations de SvelteAdmin
  (`delete`) aux mots réservés.
- **Responsable** : svelte-developer.

#### SA-07 — P2 — Le bouton « Back to list » de la fiche oublie l'état de la liste [live]
- `/en/admin/activities/list?page=2&search=bulk`, puis ouvrir une ligne. Le bouton « Back to list »
  pointe vers `/en/admin/activities/list` (t15). Le fil d'Ariane, lui, utilise `withListQuery`
  (`src/lib/components/crud/Breadcrumb.svelte:21`). Le bouton vient de SvelteAdmin
  (`themes/svelte/bootstrap/Crud/CrudView.svelte:94-99`), comme « Cancel » sur les formulaires
  (`/en/admin/users/list`).
- **Correction** : un hook `listUrl()` sur le dashboard, ou une option de lien de retour, pour que
  l'hôte réinjecte la requête mémorisée.
- **Responsable** : SA-CORE + svelte-developer.

#### SA-08 — P2 — Filtres derrière un bouton puis « Filter results » [live]
- Avant, les selects de filtre (lieu, évènement, état) s'appliquaient au changement. Maintenant il
  faut ouvrir « Filters », choisir, puis valider avec « Filter results » (t05). Changer le select
  sans valider ne fait rien (`…/list` reste à 8 lignes). Pas faux, mais c'est deux clics de plus
  sur l'écran de programmation, le plus utilisé.
- **Correction** : option `autoSubmit` des filtres dans le thème (soumettre au `change`).
- **Responsable** : SA-BOOTSTRAP.

#### SA-09 — P2 — Libellés génériques : « Submit », « Create new Activity », « Créer Activité » [live]
- Le bouton de tous les formulaires est « Submit » / « Envoyer » (avant : enregistrer). Les titres
  sont « Create new Activity », « Update Venue », « View Event » (Title Case anglais, ce que Q-12
  avait supprimé) et, en français, « Créer Activité », « Modifier Lieu d'accueil »,
  « Créer Utilisateur/utilisatrice » (sans article, t16). Le `<title>` dit « Ajouter · Activités »
  alors que le h1 dit « Créer Activité ».
- **Correction** : clés de titre par crud (`admin.activity.new_title`…) ou une option `title`
  sur New/Edit (comme `List.title`), et un libellé de bouton « Save » / « Enregistrer ».
- **Responsable** : svelte-developer (+ SA-CORE pour l'option).

#### SA-10 — P2 — Validation native du navigateur au lieu des messages de l'application [live]
- Formulaire d'évènement vide, Submit : le navigateur bloque l'envoi (attributs `required`) et
  affiche sa propre bulle, dans **sa** langue, pas dans celle de l'URL. Q-21 avait harmonisé les
  messages (« Please enter a name », « Please enter a date and time. »). Ceux du serveur ne
  s'affichent plus que pour les règles métier (dates inversées, chevauchement : ceux-là s'affichent
  bien sous le champ, avec `aria-invalid` et le focus sur le premier champ, t06 et t15).
- **Correction** : `novalidate` sur le formulaire du thème (option), pour que les violations du
  serveur traduites s'affichent.
- **Responsable** : SA-BOOTSTRAP.

#### SA-11 — P2 — Mobile : deux boutons « hamburger » identiques, l'éditeur de lieu déborde [live]
- À 390 px, la barre du haut montre deux icônes ☰ identiques : à gauche le tiroir du menu latéral
  SvelteAdmin, à droite le repli de la barre (thème, langue, utilisateur). Le nom de l'application
  disparaît (`14-m-_fr_admin_events_list.png`).
- L'édition d'un lieu déborde horizontalement (`scrollWidth` 505 px, le bouton supprimer d'un stand
  finit à x=505, `19-m-venue-edit.png`). Les éditeurs imbriqués sont réutilisés tels quels dans une
  colonne Bootstrap plus étroite.
- **Responsable** : SA-BOOTSTRAP (barre), svelte-developer (`LayoutFloors`/`LayoutBooths`).

#### SA-12 — P2 — Focus perdu après un changement de page de la liste au clavier [live]
- Activer « 2 » dans la pagination au clavier : le focus retombe sur `<body>` (t15). Après un tri, il
  reste bien sur l'en-tête.
- **Correction** : déplacer le focus vers le tableau (`caption`/titre avec `tabindex=-1`) ou garder le
  lien de pagination actif.
- **Responsable** : SA-BOOTSTRAP.

#### SA-13 — P2 — Chaque fiche ou formulaire charge l'entité deux fois [live]
- Une fiche charge l'entité deux fois : `get_activity,get_activity`, `get_event,get_event`. Pour un lieu,
  `get_venue` + `list_floors,list_rooms,list_booths` deux fois de suite, à nouveau après
  l'enregistrement (t09). Un Edit fait `get_event` ×2, puis encore `get_event` juste avant
  `update_event` (`events.ts:99-105`).
- **Cause [code]** : l'effet `entityName` de `[crud]/[operation]/+page.svelte:39-55` rappelle
  `stateProvider.provide()` alors que l'opération le fait aussi.
- **Correction** : exposer le titre via la même promesse (SvelteAdmin pourrait transmettre l'entité
  chargée à l'hôte, `onLoaded`), ou un petit cache par `id`.
- **Responsable** : svelte-developer (+ SA-CORE).

### 3.2 Intégration Conventionist (`src/lib/admin/**`, `components/admin/**`, routes)

#### SA-02 — P1 — Une requête API par frappe dans les formulaires à `DynamicField` [live + code]
- **Reproduction** : `/en/admin/events/new`, taper « My new event » dans Nom : 12 requêtes
  `list_venue_options` (t06). Même chose à l'enregistrement (`list_venue_options,create_event,
  list_venue_options`). Concerne tous les champs `withCurrentChoice` : lieu d'un évènement, parent
  d'un étage ou d'une salle (`parentField`), salle d'un stand, évènement d'un créneau.
- **Cause [code]** : `DynamicFormField.svelte:30-34` recalcule `field.derive(data)` à chaque frappe.
  `withCurrentChoice()` (`cruds/common.ts:280-291`) renvoie une **nouvelle** fonction `choices` à
  chaque fois, que `ChoiceField` recharge. Le contournement par cache n'existe que pour les stands
  (`planning-cruds.ts:84-105`, `lastBoothChoices`, état mutable au niveau du module).
- **Impact** : charge serveur et latence sur le web, liste qui clignote pendant la saisie, et
  sélection éventuellement remise à zéro si une réponse arrive en retard.
- **Correction** : mémoriser le loader par `(field, valeur courante)` dans `DynamicField` (comme
  `boothChoices`, mais générique et sans état global), ou dériver seulement les options qui dépendent
  réellement de `data`.
- **Responsable** : svelte-developer.

#### SA-03 — P1 — Entité d'un autre organisateur : « introuvable » + clé brute `errors.forbidden`, HTTP 200 [live]
- **Reproduction** : connecté en `visitor`, `/en/admin/events/view?id=<TDC>` (même chose pour
  `/edit` et pour `/en/admin/venues/edit?id=<CPC>` en `ash`). Le titre est « View Event », l'alerte
  « No element found with this identifier. » avec en dessous `errors.forbidden`
  (`13-visitor-forbidden.png`), et le statut est 200.
- **Pourquoi** : le texte se contredit (introuvable / interdit) et la clé i18n n'est pas traduite.
  `SVELTEADMIN.md §4` demandait « `forbidden` → page d'erreur ».
- **Cause [code]** : `createProvider()` (`crud-api.ts:167-191`) ne relance que `not_found` → `null`,
  et les autres `ApiError` remontent avec `message` = clé i18n. Le thème les affiche via
  `String(loadError.message)` (SA-19). `forbidden()` (`cruds/common.ts:521-523`) n'est jamais
  utilisé.
- **Correction** : traduire les `ApiError` avant de les remonter (ou SvelteAdmin traduit `message`
  avec `$_`), afficher « You are not allowed to do this. », et répondre 403 côté serveur comme pour
  le 404 (`hooks.server.ts`, `missing-page.ts`).
- **Responsable** : svelte-developer (+ SA-CORE pour SA-19).

#### SA-14 — P2 — Message technique du backend affiché tel quel dans la liste [live]
- Voir SA-04 : « Invalid argument `sort`: expected one of … ». Les erreurs de commande des listes ne
  sont pas passées par `errorMessage()` comme dans le reste de l'app. Ce n'est pas une fuite de
  donnée sensible, mais c'est un message pour développeurs.
- **Responsable** : svelte-developer.

#### SA-15 — P2 — Dashboard dupliqué entre layout et page, cache global sans invalidation [code]
- `getDashboard({ locale, isAdmin, isWeb })` est calculé dans `+layout.svelte:45-53` **et** dans
  `[crud]/[operation]/+page.svelte:17-25`. Le cache `dashboards` (`dashboard.ts:124-135`) est un
  `Map` de module qui n'est jamais vidé. Sur le web (SSR), il vit dans le processus Node et il est
  partagé entre tous les utilisateurs d'un même rôle. Aujourd'hui sans risque (les cruds ne gardent
  pas de données d'utilisateur), mais fragile : tout état ajouté plus tard dans une crud
  (`lastBoothChoices` en est déjà un au niveau du module) fuirait entre sessions.
- **Correction** : construire le dashboard une seule fois dans le layout et le passer par contexte.
  Cache uniquement côté navigateur (`browser`).
- **Responsable** : svelte-developer.

#### SA-16 — P2 — `adminText()` devine si un message est une clé avec une regex [code]
- `dashboard.ts:44-55` : si la traduction Conventionist renvoie la clé et que la chaîne correspond à
  `^[\w-]+(\.[\w-]+)+$`, elle repasse par svelte-i18n, sinon elle est affichée telle quelle. Un message
  déjà traduit qui ressemble à une clé, comme un nom d'entité « v1.2 » dans un `successMessage`,
  serait retraduit. Deux systèmes i18n coexistent : `#lib/i18n` et svelte-i18n alimenté par
  `ADMIN_DICTIONARIES`.
- **Correction** : `notify`/`confirm` avec un champ explicite (`message` déjà traduit vs `key`).
- **Responsable** : svelte-developer + SA-CORE.

#### SA-17 — P2 — Les opérations `view`/`edit` et le fil d'Ariane recréent `PageTitle` sans état de chargement [code]
- `entityName` vaut `null` pendant le chargement, puis le nom arrive : le fil d'Ariane passe de
  « View » au nom, et le h1 « View Event » à « TDC ». Rien de grave. Sur un 404, le fil d'Ariane
  reste « Events / View » et le h1 « View Event » au-dessus de « No element found », ce qui se
  contredit un peu (`13-unknown-id.png`).
- **Responsable** : svelte-developer.

### 3.3 SvelteAdmin (cœur + thème Bootstrap)

#### SA-19 — P1 — `CrudView`/`CrudEdit` : toute erreur de chargement est affichée comme « introuvable » [code + live]
- `themes/svelte/bootstrap/Crud/CrudView.svelte:101-106` : le `{:catch}` affiche
  `error.crud.entity.not_found` puis `String(loadError.message)`. Une panne réseau, un 500 ou un
  `forbidden` deviennent tous « No element found with this identifier. » avec un message brut. Même
  logique dans `CrudEdit.svelte:29-45,59,85`. C'est la cause de SA-03.
- **Correction** : distinguer `null` (introuvable) et rejet (erreur générique traduite,
  `crud.form.error`), traduire `message` avec `$_` quand c'est une clé, et laisser l'hôte fournir
  un rendu d'erreur.
- **Responsable** : SA-CORE / SA-BOOTSTRAP.

#### SA-20 — P2 — `UrlAction.url()` : pas d'encodage, collisions de jetons, `?id=` ajouté à une URL qui a déjà une requête [code]
- `src/lib/Actions.ts:114-145` :
  - Les valeurs sont injectées **sans `encodeURIComponent`**. Un slug ou un nom avec `&`, `#`, `?` ou
    une espace casse l'URL.
  - `url.replace(':' + field, value)` dans l'ordre des clés de l'objet : un champ `event` remplacerait
    le début de `:event_id`, et `:id` se fait mordre par un champ `i` éventuel.
  - `?id=` est ajouté même si l'URL contient déjà `?`, ce qui donne `…?x=1?id=…`. Le motif `:id` est
    testé par `match(':id')`, donc `:identifier` compte aussi.

  Le point « Still open » de `SVELTEADMIN.md` (calendrier `…/calendar/{event}?id={schedule}`) ne se
  reproduit plus : le lien Calendar d'une fiche programmation est `/en/admin/calendar/<event>`
  (t10, option `appendIdentifier`).
- **Correction** : remplacement par regex `:(\w+)` avec encodage, et ajout de `id` avec
  `URL`/`URLSearchParams`.
- **Responsable** : SA-CORE.

#### SA-21 — P2 — Coquille et texte de chargement d'erreur [live]
- `src/lib/translations/en.ts:31` : « An error occured when loading data. » (→ « occurred »). Le détail
  `String(loadError.message)` est affiché sous le message (`DataTable.svelte:347-353`), voir SA-14.
- **Responsable** : SA-CORE.

#### SA-22 — P2 — Pagination : page hors bornes affichée telle quelle [live]
- `Pagination.svelte` affiche « Page 99 of 2 » et aucune page active quand `currentPage > numberOfPages`
  (`04-page99.png`). Le thème pourrait borner ou proposer « aller à la dernière page ».
- **Responsable** : SA-BOOTSTRAP (et SA-04 côté hôte).

#### SA-23 — P2 — Formulaire : pas de `novalidate`, bouton générique [code]
- Voir SA-10 et SA-09 : `CrudForm.svelte` laisse la validation native prendre la main et n'offre pas
  d'option de libellé du bouton par opération.
- **Responsable** : SA-BOOTSTRAP.

#### SA-24 — P2 — Barre mobile : deux bascules au même pictogramme [live]
- Voir SA-11. `Layout/AdminLayout.svelte` affiche `navbar-toggler-icon` pour le tiroir **et** pour le
  repli de la barre. Il faut une icône distincte (par exemple « ⋮ » ou l'icône utilisateur) et un
  `aria-label` différent pour la seconde.
- **Responsable** : SA-BOOTSTRAP.

## 4. Re-test des corrections QUIRKS concernées par la migration

| Id | Statut | Preuve |
|---|---|---|
| Q-05 titres | ok | `Events · Administration · Conventionist`, `TDC · Calendar · …`, `Modifier · TDC · Évènements · …` (t02, t16) |
| Q-13 lieu partiellement conservé | ok (non rejoué en entier) | enregistrement avec plan OK, toast BR-049 (t09) ; `flashKept` toujours appelé |
| Q-14 créateurs en liste | ok | `visitor (visitor@test.localhost)` (t02) |
| Q-15 état de liste | **corrigé** pour Retour/rechargement/lien profond (t03) ; **régressé** sur les paramètres invalides (SA-04) et le bouton « Back to list » (SA-07) | |
| Q-16 recherche | ok | `bulk 1` → 12, `activite` → 1 (t03) |
| Q-17 / Q-18 mobile | **régressé** | tables de 1100 à 1400 px à 390 px (SA-05) ; « Add new » reste visible |
| Q-19 garde | ok sauf changement de langue (SA-01) | menu, Retour, `beforeunload`, formulaire intact, ajout d'équipement (t07, t08) |
| Q-20 Cancel focalisé | ok | suppression, batch, accept (t05, t10) |
| Q-21 messages | **partiel** | validation native (SA-10) ; messages serveur OK |
| Q-22 créateurs | ok | suggestions à 2 caractères, ↓ + Entrée, liste fermée après Tab (N-04 ok) (t06) |
| Q-23 / N-03 batch | ok | « (18 not shown) », noms dans la confirmation, refus expliqué (t05) |
| Q-24 accept | ok | confirmation avec la liste des rejets, toast (t10) |
| Q-31 / Q-32 démo | ok | démo : pas de « Users », CRUD OK (t17) |
| N-01 langue sur formulaire modifié | **régressé** (SA-01) | |
| N-02 Retour sur formulaire modifié | ok | `history.length` inchangé (t07) |
| Q-04 404 | **partiel** (SA-06) | id inconnu 404, section ou opération inconnue 200 |
| Q-12 libellés | **régressé** (SA-09) | « Create new Activity », « Submit » |

ADM : ADM-001 (menu exact par rôle, Users réservé à l'admin, t12), ADM-002 (cartes et compteurs),
ADM-003/004/007..012, ADM-005 (copie → édition de la copie, t19), ADM-006 (upload et rejet d'un fichier
illisible), ADM-013/014 (liste et fiche), ADM-018 (`?slot_id=` → retour au calendrier, t11),
ADM-020 (mot de passe vide = invitation, règles affichées, nom et e-mail désactivés en édition),
ADM-022, ADM-023 (20/page, tri, recherche, batch delete admin seulement) : conformes en live sur la
cible web, sauf les écarts listés ci-dessus. Les pages calendrier (ADM-015..019) n'ont pas été
migrées : vérification limitée au sélecteur d'évènement, à la modale d'activité et à la redirection
« Évènement introuvable » d'un identifiant inconnu ou interdit.

## 5. Journal de vérification

| Commande | Résultat observé |
|---|---|
| `cd app && pnpm check` | exit 0 — `969 FILES 0 ERRORS 0 WARNINGS` |
| `cd app && pnpm lint` | exit 0 — « All matched files use Prettier code style! » |
| `cd app && pnpm test` | exit 0 — `Test Files 88 passed (88)`, `Tests 1068 passed (1068)` |
| `cd app && pnpm build:demo` | exit 0 — « Wrote site to "build-demo" » (aucun avertissement) |
| `cd SvelteAdmin && pnpm check` | exit 0 — `976 FILES 0 ERRORS 0 WARNINGS` |
| `cd SvelteAdmin && pnpm test` | exit 0 — `Test Files 39 passed (39)`, `Tests 229 passed (229)` |
| `cd SvelteAdmin && pnpm lint` | exit 0 (prettier + eslint) |

Non exécutés : `build:web`, `build:tauri`, `cargo test`/`clippy` (hors périmètre de cette revue
d'interface, aucun fichier Rust touché par la migration). Cible tauri non testée en live.

Les tests passent alors que SA-01, SA-02, SA-03 et SA-04 sont visibles : il manque des tests
« changer de langue conserve la saisie », « nombre de requêtes pendant la frappe », « forbidden
affiché traduit » et « paramètres de liste invalides ».

## 6. Plan d'action priorisé

| Prio | Id | Action | Responsable | Emplacement |
|---|---|---|---|---|
| P1 | SA-01 | Conserver la saisie lors d'un changement de langue (dashboard indépendant de la locale), sinon garder la confirmation | svelte-developer | `admin/dashboard.ts:124-135`, `[operation]/+page.svelte:17-31`, `form-guard.svelte.ts:290-297` |
| P1 | SA-02 | Mémoriser les loaders de `DynamicField` (plus de requête par frappe), supprimer l'état de module `lastBoothChoices` | svelte-developer | `components/admin/fields/DynamicFormField.svelte:30-34`, `cruds/common.ts:280-291`, `planning-cruds.ts:84-105` |
| P1 | SA-03 / SA-19 | Erreurs de chargement traduites et distinctes (forbidden ≠ not found), 403 serveur | svelte-developer + SA-CORE | `crud-api.ts:167-191`, SvelteAdmin `Crud/CrudView.svelte:101-106`, `CrudEdit.svelte` |
| P1 | SA-04 | Ignorer les tris inconnus, borner la page | svelte-developer (+ SA-CORE) | `crud-api.ts:41-74` |
| P2 | SA-05 / SA-11 / SA-24 | Colonnes responsives, éditeur de lieu à 390 px, barre mobile | SA-BOOTSTRAP + svelte-developer | thème `DataTable`, `AdminLayout`, `components/venues/Layout*.svelte` |
| P2 | SA-06 | 404 serveur pour section ou opération inconnue, `delete` réservé | svelte-developer | `[crud]/+page.ts`, `[crud]/[operation]/+page.ts`, `paths.ts:221-240` |
| P2 | SA-07 | « Back to list » / « Cancel » avec la requête mémorisée | SA-CORE + svelte-developer | `CrudView.svelte:94-99`, `list-memory.ts` |
| P2 | SA-08 | Filtres appliqués au changement (option) | SA-BOOTSTRAP | `DataTableToolbar.svelte:113-136` |
| P2 | SA-09 / SA-23 | Titres New/Edit et bouton « Enregistrer » configurables | SA-CORE + svelte-developer | `Operations.ts`, `CrudForm.svelte`, `en.json`/`fr.json` |
| P2 | SA-10 | `novalidate` + messages serveur traduits | SA-BOOTSTRAP | `CrudForm.svelte` |
| P2 | SA-12 | Focus après pagination | SA-BOOTSTRAP | `Pagination.svelte`, `DataTable.svelte` |
| P2 | SA-13 / SA-15 | Une seule instance de dashboard, pas de double `provide()` | svelte-developer | `+layout.svelte:45-53`, `[operation]/+page.svelte:39-55` |
| P2 | SA-14 / SA-21 | Messages d'erreur de liste traduits, coquille « occured » | svelte-developer + SA-CORE | `DataTable.svelte:347-353`, `translations/en.ts:31` |
| P2 | SA-16 | Séparer message traduit et clé dans `notify`/`confirm` | svelte-developer + SA-CORE | `dashboard.ts:44-55` |
| P2 | SA-17 | Titre et fil d'Ariane cohérents pendant le chargement et en 404 | svelte-developer | `[operation]/+page.svelte:80-98` |
| P2 | SA-20 | `UrlAction.url()` : encodage, jetons par regex, `?id=` via `URLSearchParams` | SA-CORE | `src/lib/Actions.ts:114-145` |
| P2 | SA-22 | Pagination hors bornes | SA-BOOTSTRAP | `Pagination.svelte` |
| P2 | tests | Tests de non-régression pour SA-01..SA-04 | qa-tests-developer | `cruds.svelte.test.ts`, `form-guard.svelte.test.ts` |
