# Back-office de Conventionist sur SvelteAdmin — contrat d'intégration

> **Archive.** Ce document décrit une version de Conventionist dont le code a été supprimé du dépôt
> (dernier état : commit `bef2e56`). Il ne décrit pas l'application actuelle : voir
> `docs/FUNCTIONAL-SPECS.md`, `docs/ARCHITECTURE.md` et `docs/API-CONTRACT.md`.

État : en cours (2026-12-15). Travail local uniquement : aucun commit, aucune publication de `@orbitale/svelte-admin`.

Le back-office de Conventionist (`/{locale}/admin/...`) est reconstruit au-dessus de
[SvelteAdmin](../../SvelteAdmin) (`/home/pierstoval/work/SvelteAdmin`, paquet
`@orbitale/svelte-admin`), consommé **depuis sa compilation locale** (`dist/`, produit par
`pnpm run prepack` dans SvelteAdmin) au moyen d'une dépendance `link:`.

Trois chantiers avancent en parallèle et doivent respecter ce contrat. Si un chantier a besoin d'une
modification du contrat, il la demande au coordinateur (la session principale) au lieu de diverger
en silence.

| Chantier | Dépôt | Périmètre |
|---|---|---|
| **SA-CORE** | SvelteAdmin | API du cœur (`src/lib/*.ts`), nouvelles classes de champs, composants Carbon des nouveaux champs, tests, démo de la testApp |
| **SA-BOOTSTRAP** | SvelteAdmin | nouveau thème Bootstrap 5 `src/lib/themes/svelte/bootstrap/` (toutes les clés de `ThemeConfig`, nouveaux champs compris), tests, export |
| **CV** | Conventionist (racine du dépôt) | remplacer l'administration écrite à la main par des cruds SvelteAdmin, conserver tous les comportements de SPEC/QUIRKS |

## 0. Règles de base (tous les chantiers)

- L'arbre de travail de SvelteAdmin contient déjà du **travail indexé et non commité** provenant
  d'une autre session. Ne jamais exécuter `git stash`, `git reset`, `git checkout -- …`,
  `git restore`, `git add`, `git commit`, `git push`, `npm publish`/`pnpm publish`, et ne jamais
  annuler des modifications que vous n'avez pas faites.
- Runes Svelte 5 uniquement, TypeScript strict, configuration Prettier de chaque dépôt ; `pnpm check`,
  `pnpm lint` et `pnpm test` au vert dans le dépôt modifié.
- Aucun accès à `window`/`document` au niveau du module ou à l'initialisation : les composants
  doivent supporter le SSR (Conventionist rend les pages d'administration côté serveur sur la cible
  web et prérend les cibles statiques).
- Après une modification de SvelteAdmin dont le consommateur a besoin, recompiler le paquet :
  `cd /home/pierstoval/work/SvelteAdmin && pnpm run prepack` (vide et réécrit `dist/`).
- Le serveur de développement de SvelteAdmin (port 5173) et celui de Conventionist (port 1420)
  tournent ; les agents peuvent les redémarrer en arrière-plan après des modifications structurelles
  (dépendances, configurations).

## 1. Empaquetage (SA-CORE)

- `exports` de `package.json` : ajouter `"./themes/svelte/bootstrap": { "types": …, "svelte": "./dist/themes/svelte/bootstrap/index.js" }`.
  Le thème bootstrap ne doit rien importer de `carbon-components-svelte`/`carbon-icons-svelte`.
- `carbon-components-svelte` et `carbon-icons-svelte` deviennent des peers **optionnels**
  (`peerDependenciesMeta`) ; `svelte-i18n` (utilisé à l'exécution) devient une peer dependency
  (conservée aussi dans les devDependencies). Le cœur (export `.`) ne doit pas non plus importer
  Carbon.
- `bootstrap` n'est **pas** une dépendance : le thème bootstrap ne fait qu'émettre du balisage et des
  classes Bootstrap 5.3 ; l'application hôte charge le CSS de Bootstrap (et aucun JS Bootstrap n'est
  nécessaire).

## 2. Ajouts à l'API du cœur (SA-CORE)

### 2.1 Props des composants de champ (communes à tous les thèmes)

Les composants de champ de formulaire reçoivent :

```ts
{
  field: FieldInterface<…>;
  operation: CrudOperation;
  theme: ThemeConfig;
  value: unknown;              // current value (typed: string, number, boolean, string[], object…)
  data: Record<string, unknown>; // whole entity
  errors?: Violation[];        // violations of this field (see 2.3), [] by default
  id?: string;                 // DOM id to use for the main input (default: `field-${field.name}`)
  onChange: (value: unknown) => void;
  onFieldChange?: (data: { key: string; value: unknown }) => void;
}
```

Chaque champ de formulaire doit être soumis au travers d'inputs natifs nommés `field.name` (valeurs
complexes : un input caché dont la valeur est `JSON.stringify(value)` ; valeurs multiples : inputs
répétés), et doit afficher son libellé, `help`, `required`, `disabled` et ses `errors`
(`aria-invalid`, `aria-describedby`).

Les composants de champ d'affichage reçoivent `{ field, operation, theme, value, data }`.

### 2.2 Données soumises typées

`BaseField` reçoit `parseSubmittedValue(raw: FormDataEntryValue | FormDataEntryValue[] | undefined): unknown`
(par défaut : la chaîne telle quelle). Surcharges intégrées : Number → `number | null`,
Checkbox/Toggle → `boolean`, Choice multiple / Autocomplete / CrudEntity multiple → `string[]`,
KeyValueObject / Image → JSON analysé, Columns/Tabs → récursion dans leurs enfants. Un utilitaire
`getTypedFormData(operation, submitted)` renvoie l'objet typé ; **les formulaires transmettent des
données typées au state processor** (`sanitizeFormData` continue de fonctionner par-dessus).

### 2.3 Erreurs de validation

```ts
export type Violation = { field: string | null; message: string; params?: Record<string, unknown> };
export class ValidationError extends Error { constructor(public readonly violations: Violation[], message?: string) }
```

Un `StateProcessor.process()` peut lever une `ValidationError` : les opérations New/Edit conservent
alors les valeurs typées saisies par l'utilisateur, affichent chaque violation sous son champ
(message traduit avec `$_(message, { values: params })`), et affichent dans une alerte au-dessus du
formulaire les violations dont le `field` vaut `null` ou ne correspond à aucun champ. Le focus va au
premier champ invalide. Toute autre erreur affiche une alerte d'erreur générique (traduction
`crud.form.error`) et est journalisée.

`StateProcessor.process()` peut désormais se résoudre en une valeur (par exemple l'entité créée) :
`Promise<unknown>` (les callbacks de `CallbackStateProcessor` peuvent être asynchrones et sont
attendus).

### 2.4 Navigation, redirections, notifications

`AdminConfig` reçoit :

```ts
navigate?: (url: string, options?: { replace?: boolean }) => void | Promise<void>; // default: location.assign / location.replace
notify?: (notification: { kind: 'success' | 'error' | 'info' | 'warning'; message: string; params?: Record<string, unknown> }) => void;
confirm?: (request: { title: string; message: string; params?: Record<string, unknown>; danger?: boolean }) => Promise<boolean>; // default: the theme's modal
```

Solutions de repli (décision du coordinateur) : clés optionnelles `confirmModal` et `notifications`
de `ThemeConfig` ; les utilitaires du cœur `resolveConfirm(dashboard)` / `resolveNotify(dashboard)`
renvoient les callbacks d'`adminConfig` s'ils sont définis, sinon un service du cœur (store/runes)
rendu par les composants du thème, que l'`AdminLayout` de chaque thème monte. Les utilitaires
partagés `submitOperation(...)` (traitement + `ValidationError` → violations + erreurs génériques)
et `handleOperationSuccess(dashboard, crud, operation, result, data)` (notification + redirection)
sont utilisés par chaque thème au lieu de réimplémenter le flux.

Les opérations New/Edit/Delete acceptent une option
`redirectTo?: Action | ((result: unknown, operation: CrudOperation, data: unknown) => string)`
(par défaut : l'URL de l'opération par défaut du crud — et non `getFirstActionUrl()` du dashboard)
et une option `successMessage?: string`. Après un succès, elles appellent `notify` puis `navigate`.
Un utilitaire `dashboard.operationUrl(crudName, operationName, params?)` construit les URL à partir
de `rootUrl`.

### 2.5 Opération List

- État dans l'URL : la page, le tri, les filtres par champ et la recherche globale sont lus depuis
  `requestParameters` (c'est-à-dire l'URL) et chaque changement appelle
  `adminConfig.navigate(url, { replace: true })` avec la nouvelle query string
  (`?page=2&sort[name]=ASC&search=foo&filters[x]=…`). Aucun état caché dans les composants :
  rechargement/précédent/suivant restaurent la liste à l'identique.
- Options de `List` : `search?: boolean | { placeholder?: string }` (champ de recherche globale,
  `requestParameters.search`), `emptyMessage?: string`, `rowLink?: Action` (la ligne entière / la
  première cellule renvoie vers l'élément) ; les `batchActions` reçoivent les éléments sélectionnés
  et le thème demande d'abord `confirm` lorsque l'action a `options.confirm` (`{ title, message }`,
  le message peut utiliser `{count}` et `{items}` = libellés des lignes sélectionnées, fournis par
  l'option `itemLabel?: (item) => string` de `List`). La sélection est vidée dès que l'ensemble des
  résultats change.
- Les callbacks de `CallbackAction` peuvent renvoyer une promesse ; une fois une action de ligne ou
  de lot résolue, la liste est rechargée (option `refresh?: boolean`, vrai par défaut).

### 2.6 Nouveaux champs

| Classe | Clé du thème (formulaire/affichage) | Options | Valeur |
|---|---|---|---|
| `ChoiceField` | `choice` | `choices: Choice[] \| (() => Promise<Choice[]>)`, `multiple?`, `expanded?` (boutons radio/cases à cocher), `placeholder?` | `string \| null` ou `string[]` |
| `PasswordField` | `password` | `autocomplete?` (`new-password`…), `minLength?` ; l'affichage ne montre jamais la valeur | `string` |
| `DateTimeField` | `datetime` | `min?`, `max?` (`YYYY-MM-DDTHH:mm`), `step?` ; affichage : `formatter?` ou `Intl.DateTimeFormat(locale, {dateStyle:'medium', timeStyle:'short'})` | `string` `YYYY-MM-DDTHH:mm` |
| `HiddenField` | `hidden` | — (affichage : ne rend rien) | `string` |
| `ImageField` | `image` | `accept?` (par défaut `image/jpeg,image/png,image/gif`), `maxBytes?`, `removable?`, `previewMaxHeight?` | `{ dataUrl: string; width: number; height: number } \| string (url) \| null` |
| `AutocompleteField` | `autocomplete` | `search: (query: string) => Promise<Choice[]>`, `multiple?` (étiquettes), `allowCreate?`, `minChars?` (1 par défaut), `initialChoices?: Choice[]` | `string \| null` ou `string[]` (valeurs ; celles créées = le texte saisi) |

`type Choice = { value: string; label: string; disabled?: boolean }`.

Champs existants étendus :
- `CrudEntityField` : `multiple?: boolean` (valeur `string[]`).
- `KeyValueObjectField` : `valueType?: 'string' | 'number'`, `keyLabel?`, `valueLabel?`,
  `addLabel?` ; ajout/suppression de lignes ; clés vides ignorées, clés en double : la dernière
  l'emporte.
- `NumberField` : `step?`.
- `CheckboxField`/`ToggleField` : `switch?` (case à cocher rendue comme un interrupteur).
- `DateField` : `min?`, `max?`.
- Tous les champs : `formatter?: (value: unknown, entity: Record<string, unknown>) => string`, utilisé
  par les composants de liste/d'affichage s'il est défini, et `attributes?: Record<string, string>`
  appliqués sur l'input principal.

Chaque nouvelle clé est ajoutée à `ThemeConfig['formFields']` et `['viewFields']` en tant que clé
**obligatoire** et implémentée dans les **deux** thèmes (SA-CORE s'occupe de Carbon, SA-BOOTSTRAP de
Bootstrap).

### 2.7 Opérations personnalisées

```ts
new CustomOperation(name: string, label: string, component: Component, options?: Record<string, unknown>, fields?: FieldInterface[])
```

Le dashboard rend `operation.component` (au lieu de `theme.crudActions[displayComponentName]`) avec
les props `{ dashboard, crud, operation, requestParameters }`. Utilisé par Conventionist pour le
calendrier, l'agencement des lieux et les actions d'acceptation/refus des activités programmées.

### 2.8 i18n

Conserver `svelte-i18n`. Exporter `setAdminLocale(locale: string)` pour changer de langue à
l'exécution (dictionnaires déjà ajoutés). Chaque chaîne visible par l'utilisateur dans les deux
thèmes passe par `$_` avec des clés présentes en `en` et en `fr` (`src/lib/translations/*`). Les
libellés fournis par l'hôte sont eux aussi traduits avec `$_` (l'hôte enregistre ses dictionnaires
via `localeDictionaries`).

## 3. Thème Bootstrap (SA-BOOTSTRAP)

- Répertoire `src/lib/themes/svelte/bootstrap/`, même structure et mêmes noms de fichiers que
  `carbon/`, `index.ts` exportant `bootstrap` (le `ThemeConfig`) et réexporté par
  `src/lib/themes/svelte/index.ts` ; point d'entrée autonome `./themes/svelte/bootstrap` (voir 1).
- Classes Bootstrap 5.3 uniquement, compatible avec `data-bs-theme="dark"` (aucune couleur codée en
  dur), responsive (menu latéral dans un tiroir de type offcanvas en dessous de `lg`, implémenté en
  Svelte, sans JS Bootstrap), accessible (libellés, `invalid-feedback`, `aria-*`, gestion du focus
  dans les modales, `Escape` ferme).
- Composants : AdminLayout (accepte les snippets optionnels `brand`, `topRight`, `beforeContent` pour
  que l'hôte puisse injecter les éléments de sa barre de navigation ; l'hôte peut aussi remplacer
  entièrement `adminLayout`), Dashboard, menus (latéral, haut-gauche, haut-droite, `Submenu`,
  `Divider`), DataTable (table-responsive, en-têtes triables avec `aria-sort`, cases de sélection,
  barre d'outils avec recherche + filtres + actions globales + actions de lot, état vide, état de
  chargement avec `spinner-border`, pagination avec `.pagination`), Crud New/Edit/View/Delete/List,
  formulaire (groupes `.mb-3`, `.form-label`, `.form-control`, `.form-select`, `.form-check`,
  `.form-switch`, `.is-invalid`), champs d'affichage (`dl.row`), filtres, Tabs (`.nav-tabs`), Columns
  (grille de 12 colonnes `.row`/`.col-md-{size}`), une modale de confirmation (`.modal.d-block` +
  fond) utilisée comme `confirm` par défaut, notifications de repli (conteneur `.toast`) utilisées
  quand l'hôte ne fournit pas de `notify`.
- Icônes : les chaînes `ActionIcon` sont rendues sous la forme `<i class="{icon}">` lorsqu'elles
  ressemblent à des classes CSS (par exemple `fa-solid fa-pen`), sinon comme du texte ; les
  composants sont rendus comme des composants.
- Tests unitaires et de composants calqués sur ceux de Carbon ; la testApp reçoit un moyen de passer
  au thème bootstrap (par exemple une route `/admin-bootstrap/[crud]/[operation]` chargeant le CSS de
  Bootstrap depuis la devDependency `bootstrap`) pour le vérifier en direct sur
  http://localhost:5173/.

## 4. Migration de Conventionist (CV)

- Dépendance `"@orbitale/svelte-admin": "link:../../SvelteAdmin"` + `svelte-i18n` ;
  `resolve.dedupe: ['svelte', 'svelte-i18n']` de Vite (et `ssr.noExternal` si nécessaire) afin
  qu'un seul runtime Svelte soit utilisé.
- `src/lib/admin/dashboard.ts` : un `DashboardDefinition` (thème = bootstrap, éventuellement avec un
  `adminLayout` propre à Conventionist conservant la barre de navigation d'administration actuelle et
  les menus de langue et de thème), un `CrudDefinition` par ressource : venues, floors, rooms,
  booths, events, time-slots, activities, scheduled-activities, users. Les state providers/processors
  appellent `api_call` (les trois cibles), convertissent `validation_failed` en `ValidationError`,
  `not_found` en page introuvable, `forbidden` en page d'erreur.
- Routes : `/{locale}/admin` (tableau de bord d'accueil), `/{locale}/admin/[crud]/[operation]/[[id]]`,
  calendrier en tant que `CustomOperation` (ou page enfant du dashboard) conservant ses
  fonctionnalités. Les anciennes URL (`/{locale}/admin/venues/{id}/edit`, `/admin/...`) redirigent
  vers les nouvelles. Les cibles statiques prérendent les squelettes des nouvelles routes
  (`entries()`).
- Comportements à conserver (SPEC ADM-*, D-1…D-6, corrections QUIRKS-1/2) : visibilité selon le rôle
  (les organisateurs ne voient que leurs propres données), état de la liste dans l'URL, dialogues de
  confirmation nommant les éléments, protection contre les modifications non enregistrées, toasts,
  FR/EN, mode sombre, autocomplétion des créateurs, éditeur d'équipement, téléversement de l'image du
  plan, règles de mot de passe, pages d'agencement des lieux, acceptation/refus des propositions
  avec le dialogue d'aperçu.
- Supprimer les composants d'administration écrits à la main que SvelteAdmin remplace ; porter ou
  adapter leurs tests ; mettre à jour `scripts/smoke-web.sh`, `README.md`, `docs/TEST-MAPPING.md`.

### État (CV, 2026-12-15)

**Terminé.** Le back-office tourne sur SvelteAdmin (thème bootstrap) sur les cibles web, demo et
tauri.

- `src/lib/admin/dashboard.ts` : `DashboardDefinition` par langue/rôle/cible (mis en cache) ; menu
  latéral = sections de `nav.ts` sous forme de `Submenu` ; `adminConfig.navigate` = `goto` de
  SvelteKit (`replace`/`reset: false`, efface l'indicateur de modifications non enregistrées),
  `notify` = toasts de Conventionist, `confirm` = `ConfirmModal` de Conventionist ; svelte-i18n
  alimenté avec les dictionnaires de Conventionist (`i18n.ts`), `setAdminLocale` suit la langue de
  l'URL.
- `src/lib/admin/cruds/*.ts` : les 9 `CrudDefinition`. `crud-api.ts` : `createProvider` /
  `createProcessor` au-dessus d'`api_call` (`list_*` avec page/`sort[field]`/search/`filters[...]`,
  `not_found` → `null`, `validation_failed` → `ValidationError` avec `payload.` retiré et les chemins
  d'agencement imbriqués déplacés vers le champ d'agencement avec `params.path`).
- Composants de champ personnalisés (`theme.ts`, `src/lib/components/admin/fields/`) : `cv_layout`
  (éditeurs imbriqués étages/salles/stands de l'ancienne administration), `cv_dynamic` (choix et état
  désactivé dérivés de l'entité), `cv_password` (règles de mot de passe), filtre `cv_choice`, et
  widgets d'affichage (liens, états, participants, rôles, équipement...).
- Routes : `/{locale}/admin/[crud]/[operation=operation]/[[id]]` (tour 5 : l'id est un segment du
  chemin), anciennes `/{locale}/admin/{crud}[/{id}[/edit]]` → 308 vers les nouvelles URL, 404 Q-04
  pour les id inconnus (`missing-page.ts`), pages du calendrier inchangées, les cibles statiques
  prérendent chaque squelette crud/opération.
- Pages d'affichage : `View` de SvelteAdmin avec `{ title, actions }` (`viewOperation()` : titre =
  nom de l'entité ; actions : copier le lieu, accepter/refuser, calendrier, page publique, ajouter un
  enfant...). Pages de création : `CrudNew` du thème, données initiales issues des providers du crud.
- Protection contre les modifications non enregistrées (Q-19, N-01, N-02) : `form-guard.svelte.ts`
  autour des formulaires SvelteAdmin.
- Supprimés : `components/crud/{CrudIndex,CrudTable,CrudForm,CrudEditPage,EntityLoader,types}`, les
  formulaires d'entité (`EventForm`, `VenueForm`, `FloorForm`, `RoomForm`, `BoothForm`,
  `ActivityForm`, `TimeSlotForm`, `ScheduledActivityForm`, `UserForm`), `VenueDetail`,
  `ScheduledActivityDetail`, `AdminSidebar`, `fields/{CreatorsField,ImageField,TextareaField,image}`,
  `display/DetailList`, `admin/{save,list-query}.ts`, les routes d'administration par entité et leurs
  harnais de test ; tests portés dans `cruds.svelte.test.ts`, `LayoutFormField.svelte.test.ts`,
  `form-guard.svelte.test.ts`.

**Demandes à SvelteAdmin (tour 1) : toutes closes** (SA-CORE/SA-BOOTSTRAP tour 2), contournements
supprimés :

1. `CrudNew` lit le state provider (`fetchFormDefaults`) : les valeurs par défaut BR-051, les
   préréglages `?venue=` / `?floor=` / `?room=` / `?event=` et le créneau du calendrier
   (`?slot_id=`) proviennent des providers du crud ; `CrudNewPage.svelte` supprimé.
2. `ActionOptions.visible(item)` : accepter/refuser uniquement sur les propositions en attente de
   décision (liste et affichage), « page publique » uniquement pour les évènements publiés,
   « programmer une activité » uniquement sur les créneaux ouverts.
3. La sélection de la liste survit aux changements de page/tri/recherche (« N sélectionnés (M non
   affichés) »).
4. Les boutons d'action de ligne et d'affichage sont nommés d'après l'élément (`List.itemLabel`,
   « Supprimer « CPC » »).
5. Fonctions `successMessage` : `savedMessage()` de `cruds/common.ts` nomme l'entité enregistrée
   (BR-049) ; la sentinelle `SILENT_SUCCESS` a disparu. L'avertissement d'agencement conservé (Q-13)
   est toujours affiché en flash par les processors.
6. `View(fields, { actions, title })` : `viewOperation()` de `cruds/view-actions.ts` (titre = nom de
   l'entité, actions avec jetons d'URL `:field` et `visible`) ; `CrudViewPage.svelte` supprimé. Le
   fil d'Ariane et le `<title>` (Q-05) restent dans la page de route du crud.
7. État actif du menu latéral (`activeMatch: 'crud'`) : « Venues » est actif sur `/venues/edit/…`.
8. Valeurs de formulaire en direct : la liste déroulante des stands du créneau est un `DynamicField`
   qui recharge `list_event_booth_options` quand l'évènement change ; `cv_event_booth` supprimé.
9. `title` de la liste : le nom de la section (« Programmation », et non « Liste des
   Programmation »).
10. `Dashboard` transmet `brand` / `topRight` (utilisés par le layout d'administration).

**Tour 4 (revue `docs/reviews/REVIEW-SVELTEADMIN.md`, côté Conventionist) :**

- SA-01 / N-01 : un changement de langue sur un formulaire modifié conserve les valeurs saisies :
  `carry-over.ts` les capture (`getTypedFormData`) dans le `beforeNavigate` de la page de route du
  crud, et les providers du crud (`createProvider`) les fusionnent dans les données New/Edit de la
  même page dans l'autre langue (`__carried` ; l'éditeur d'agencement soumet les agencements reportés
  comme des modifications). La protection ne pose pas de question.
- SA-02 : `DynamicField(base, derive, { dependsOn })` : `DynamicFormField` dérive les options une
  fois, puis uniquement quand une valeur de `dependsOn` change (aucun rechargement des choix pendant
  la saisie) ; la mémoïsation du chargeur de stands au niveau du module a disparu.
- SA-03 / SA-19 : les providers lèvent les `NotFoundError` / `ForbiddenError` de SvelteAdmin
  (messages traduits par l'`EntityLoader` du thème) ; `hooks.server.ts` répond 403 sur les pages
  d'affichage/de modification des entités que l'utilisateur ne peut pas voir (`entityPageStatus()`
  de `missing-page.ts`, qui exécute la commande `get_*` de la page avec le contexte de
  l'utilisateur).
- SA-04 : les providers n'envoient que les colonnes triables ; le thème ignore les tris inconnus et
  borne la page (`sanitizeListState`, `clampListPage`, URL remplacée).
- SA-06 : les sections inconnues, les opérations inconnues d'un crud (`ADMIN_CRUD_OPERATIONS` de
  `paths.ts`, par exemple `scheduled-activities/edit`) et des mots comme `/venues/delete` sont de
  vraies 404 (`error(404)`, `+error.svelte` de l'administration) ; seuls les segments ressemblant à
  un id sont des redirections historiques.
- SA-05 : `hideBelow` sur les colonnes secondaires des listes (points de rupture de l'ancienne
  administration ; indicateurs d'évènement en dessous de `xxl`). SA-11 : l'éditeur d'agencement des
  lieux tient dans 390 px (colonnes rétrécissables, légende de l'équipement non flottante).
- SA-09 / SA-10 : `title` de New/Edit (`admin.<entity>.new_title` / `edit_heading`), `submitLabel`
  (`common.create` / `common.save`), `novalidate: true` (`formOptions()` de `cruds/common.ts`).
- SA-13 / SA-17 : le fil d'Ariane et le `<title>` obtiennent le nom de l'entité via
  `AdminConfig.onEntityLoaded` (`loaded-entity.svelte.ts`), sans seconde requête.
- SA-15 : un seul dashboard par page, partagé par le layout d'administration via un contexte
  Svelte ; le cache ne vit que dans le navigateur (le SSR construit un dashboard par requête).
- SA-16 : `notify`/`confirm` respectent `translated` ; les messages de succès sont affichés en toast
  par les cruds (`savedMessage()` renvoie `null`), sans deviner par regex entre clés et messages.
- SA-07, SA-08, SA-12, SA-14, SA-20 à SA-24 : SvelteAdmin / thème (dist du tour 4).

**Tour 5 : les id dans le chemin.** Les URL du back-office sont `/{locale}/admin/{crud}/{list|new}`
et `/{locale}/admin/{crud}/{operation}/{id}` pour les opérations sur un élément (affichage,
modification et toute opération personnalisée nécessitant un id), jamais `?id=` :

- Route `src/routes/[locale=locale]/admin/[crud]/[operation=operation]/[[id]]/` (matcher
  `operation` de `src/params.ts`, listes de `src/lib/admin/operations.ts`), afin qu'elle n'entre
  jamais en collision avec les anciennes URL `[crud]/[id]/[action]`. Son `load` répond 404 pour un
  crud ou une opération inconnus, une opération d'élément sans id, ou une URL list/new qui en a un.
- Redirections 308, query string conservée : `…/{crud}/{op}?id=X&…` → `…/{crud}/{op}/X?…`
  (`idQueryTarget`), `…/{crud}/{id}` → `…/view/{id}` et `…/{crud}/{id}/edit` → `…/edit/{id}`
  (`legacyAdminTarget`).
- Constructeurs d'URL : `adminUrl(locale, crud, op, { id, … })` place l'id dans le chemin (encodé),
  les autres paramètres dans la query string ; `adminItemUrl(locale, crud, op)` = `…/{op}/:id` pour
  les `UrlAction` (actions de ligne, liens de ligne, bouton de modification ; SvelteAdmin remplace et
  encode `:id` et n'ajoute rien). Le calendrier (`/{locale}/admin/calendar/{eventId}`) avait déjà
  cette forme.
- Serveur : `missing-page.ts` / `entityPageStatus()` vérifient `…/{view|edit}/{id}` (403/404, Q-04,
  SA-03).
- Cibles statiques : seuls les squelettes list/new sont prérendus ; les pages d'élément utilisent le
  fallback SPA.
- SvelteAdmin place toujours l'identifiant dans le chemin (`identifierLocation` a été supprimé) : ses
  propres URL (`operationUrl`, redirections par défaut, actions par défaut) suivent le même schéma.
