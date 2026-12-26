# QUIRKS-2 : nouveau test en direct de QUIRKS-1 + nouvelles bizarreries introduites par les correctifs

> **Archive.** Ce document décrit une version de Conventionist dont le code a été supprimé du dépôt
> (dernier état : commit `bef2e56`). Il ne décrit pas l'application actuelle : voir
> `docs/FUNCTIONAL-SPECS.md`, `docs/ARCHITECTURE.md` et `docs/API-CONTRACT.md`.

Date : 2026-12-15. Périmètre : retester dans un navigateur chaque point de `QUIRKS-1.md` (Q-01..Q-36),
puis traquer les nouveaux comportements étranges introduits par les correctifs. Comme QUIRKS-1, il
s'agit d'une revue UX/comportement, pas d'une revue de conformité. Aucun code applicatif n'a été
modifié.

## Méthode

- Reconstruit d'abord : `pnpm build:demo` (code de sortie 0, « Wrote site to build-demo ») et
  `pnpm build:web` (code de sortie 0, adapter-node « done »). `pnpm check/lint/test` et cargo n'ont
  **pas** été relancés ici (signalés au vert par les développeurs, non observés par moi).
- `build-demo/` servi par le serveur statique de QUIRKS-1 (résolution `.html` + repli sur
  `index.html`) sur `127.0.0.1:4810`.
- `build-web/` lancé avec `ORIGIN=http://127.0.0.1:4811 PORT=4811 HOST=127.0.0.1 NODE_ENV=production
  DATABASE_SEED=demo BODY_SIZE_LIMIT=8M RATE_LIMIT_MAX=200 RATE_LIMIT_IP_MAX=1000
  DATABASE_PATH=<scratch>/web2.db node scripts/serve-web.js`. Mailer console lu dans le journal du
  serveur.
- Playwright-core + Chromium headless (chrome-headless-shell 1255), locale du navigateur `en-US` sauf
  mention contraire, largeurs 1440 px et 390 px. Slug de l'évènement de fixture `tdc`, URL publique
  `/event/tdc` / `/evenement/tdc`.
- Captures d'écran : `/tmp/claude-1000/s/986408069684/scratchpad/q/shots2/` (46 fichiers, cités par
  nom de fichier ci-dessous). Scripts : `.../scratchpad/q/t1.mjs` .. `t27.mjs`.
- Les deux serveurs ont été arrêtés à la fin (les ports 4810/4811 ne répondent plus).

**Légende des statuts** : **corrigé** / **partiellement** (le symptôme principal ou une partie
subsiste) / **non corrigé** / **régression**. Les nouveaux points utilisent le format de QUIRKS-1 avec
une sévérité haute / moyenne / basse et les étiquettes **[live]** / **[code]**.

---

## 1. Statut de Q-01..Q-36

| Id | Titre (court) | Statut | Preuve / remarque |
|---|---|---|---|
| Q-01 | Les visiteurs anglophones arrivent sur le site français | **corrigé** | `en-US` → `/en` (demo + web), `de-DE`/`fr-FR` → `/fr` ; localStorage reste vide jusqu'à ce que l'utilisateur choisisse une locale, puis `conventionist:locale-choice=fr` et `/` → `/fr` (t1, t22). |
| Q-02 | Clés brutes `__event.activity...` | **corrigé** | « Select one of my activities » / « Create a new activity » (`demo-propose.png`) ; plus aucune valeur `"__` dans `en.json`/`fr.json`. |
| Q-03 | « Register » encore proposé après inscription | **corrigé** | Après l'inscription, la page de l'évènement affiche « You are registered! » au lieu du lien (demo + web, `demo-event-after-register.png`, `web-event-after-register.png`). Une URL directe redirige toujours avec le toast « déjà inscrit » (correct). |
| Q-04 | Soft 404 en web | **corrigé** | curl : `/event/nope`, `/evenement/nope`, `/register/slot/nope`, `/register/activity/nope` → 404 ; avec une session admin `/fr/admin/events/<unknown uuid>`, `/en/admin/activities/<unknown>/edit` → 404. Les URL admin anonymes renvoient toujours 200 + redirection client vers la connexion (acceptable, voir Q-35). Voir N-10 pour l'apparence de la page 404. |
| Q-05 | Titres de page | **corrigé** | `TDC · Conventionist`, `Submit activity · TDC · Conventionist`, `Edit · CPC · Event venues · Administration · Conventionist`, `TDC · Calendar · Administration · Conventionist`, `Sign up · Conventionist`... |
| Q-06 | « TDC 2025 » en 2027 | **corrigé** | L'évènement de fixture est « TDC » (`demo-home-1440.png`, `web-home-1440.png`). |
| Q-07 | Les comptes sans mot de passe sont une impasse | **corrigé** | Proposition anonyme avec `newbie@example.com` → e-mail « Please confirm your e-mail and choose your password » ; le lien affiche « Choose the password of your account "newbie"… » + les règles ; après un mot de passe valide → `/en/admin`, toast « Your e-mail address has been verified: you are logged in. », proposition passée en `pending_review` (`web-newbie-verify.png`, `web-newbie-after.png`). Le message « le compte existe déjà » renvoie désormais vers « Log in » et « Forgot your password? » (`web-existing-account.png`). Le chemin alternatif « Forgot your password? » pour un compte sans mot de passe fonctionne aussi et confirme l'e-mail (t22). |
| Q-08 | Règles de mot de passe différentes / une par une | **corrigé** | Même liste de contrôle (min. 12 + robustesse) affichée d'emblée à l'inscription, à la vérification (définition du mot de passe), à la réinitialisation et dans le formulaire utilisateur admin ; ✓ en direct pendant la saisie ; `secret123` renvoie les deux violations d'un coup (`web-register-weak.png`, `web-newbie-weak.png`). Client et serveur utilisent le même `estimateStrength` (`src/lib/backend/password-rules.ts`). |
| Q-09 | Lien de réinitialisation utilisé/expiré : aucune explication | **corrigé** | Lien réutilisé → `/password/request-reset?error=invalid` avec l'alerte « There was a problem validating your password reset request: the link is invalid or has expired… » ; `/password/reset` sans session → alerte `?error=no_session` (`web-reset-reuse.png`, `web-reset-direct.png`). |
| Q-10 | La déconnexion depuis l'admin mène à la connexion | **corrigé** | Menu utilisateur → « Log out » → `/en` avec le toast « You have been logged out. » |
| Q-11 | Reconnexion obligatoire après confirmation de l'e-mail | **corrigé** | La vérification (dans les deux modes) ouvre une session et arrive sur `/en/admin` avec « …you are logged in. » |
| Q-12 | Mélange de formulations (Sign out / Login instead / Title Case) | **corrigé** | Barre de navigation « Sign up / Log in / Log out », « Already have an account? Log in instead. » ; plus aucun libellé en Title Case dans `en.json` (analyse par script). |
| Q-13 | L'enregistrement d'un lieu échoue en bloc | **corrigé** | Suppression de RDC (utilisé) + « 1e étage » (inutilisé) + téléversement d'un plan → enregistré ; toasts `Successfully updated "CPC"!` et `One removed item was kept because time slots use it: • CPC - RDC (used by 9 time slots)` ; en base : « 1e étage » supprimé, RDC conservé, plan stocké (3302 caractères). Le texte de confirmation dit désormais « …unless time slots use it (then it is kept) ». |
| Q-14 | Colonne Creators toujours « None » | **corrigé** | `visitor (visitor@test.localhost)`, `newbie (newbie@example.com)` affichés (`web-admin-activities-1440.png`). |
| Q-15 | Page/tri/recherche de liste perdus au retour arrière / rechargement | **partiellement** | Le rechargement, les liens partagés et les liens côté client restaurent page/tri/recherche (`?page=2`, `?sort=name&direction=desc`, `?q=bulk+1`), les paramètres hors limites/fantaisistes sont normalisés. **Mais le scénario du rapport initial échoue toujours** : page 2 → ouvrir un élément → Retour du navigateur → l'URL est `?page=2` alors que la liste affiche « 1–20 of 29 » ; idem avec la recherche : URL `?q=concert`, liste non filtrée et champ de recherche vide (`web-list-back-page2.png`, t8/t9, demo et web). L'URL et la vue ne concordent plus, et l'interaction suivante écrase l'URL. Le lien « Activities » du fil d'Ariane sur une page de détail mène aussi à la liste nue. Voir les détails ci-dessous. |
| Q-16 | Recherche à plusieurs mots, accents | **corrigé** | `bulk 1` → 12 résultats (AND des termes) ; `activite` et `ACTIVITÉ` trouvent « Activité de jeu ». |
| Q-17 | Débordement de la barre d'outils des activités programmées à 390 | **corrigé** | scrollWidth 390 sur chaque liste ; « Add new » à x=262 (`web-admin-scheduled-activities-390.png`). |
| Q-18 | Lignes des créneaux indiscernables à 390 | **corrigé** | Les lignes affichent « Hall principal - Table face pôle JdR 1 » ; champ de recherche présent, `Hall jeux` → 4 résultats (`web-admin-time-slots-390.png`). |
| Q-19 | Modifications non enregistrées perdues sans avertissement | **corrigé** (avec les nouvelles bizarreries N-01, N-02) | Lien de la barre latérale sur un formulaire modifié → modale « This form has unsaved changes. Leave the page and lose them? » avec le focus sur Annuler ; rechargement → `beforeunload` natif ; aucune demande après une création ou une modification réussie, ni sur un formulaire d'édition intact (t11, t23, `demo-unsaved-modal.png`). |
| Q-20 | Les boîtes de confirmation donnent le focus au bouton rouge | **corrigé** | Suppression, suppression groupée, acceptation, réinitialisation de la démo : focus sur Annuler. |
| Q-21 | Messages de validation incohérents | **corrigé** | Formulaire d'évènement vide : « Please enter a name », « Please select a value. », « Please enter a date and time. » ×2 (`web-new-event-errors.png`). |
| Q-22 | Créateurs uniquement par nom d'utilisateur exact | **corrigé** (avec N-04) | Combobox : 2 caractères minimum, suggestions, ↑/↓ + `aria-activedescendant`, Entrée sélectionne, Échap ferme, « No user matches "zzznope". » ; Entrée tapée avant le debounce ajoute quand même la correspondance exacte. |
| Q-23 | Retour de suppression groupée | **corrigé** (avec N-03) | `"Activité de jeu" was not deleted: it is still used by 2 scheduled activities.` + `Successfully deleted 2 items!` ; sélection conservée entre les pages (« 3 selected » avec des éléments des pages 1 et 2). |
| Q-24 | L'acceptation rejette silencieusement les concurrentes | **corrigé** | La confirmation liste « The 3 other proposals of this time slot will be rejected (this cannot be undone): Activité de jeu (by admin), Activité de jeu (by admin), Visitor activity (by visitor) » ; toast `"My board game" was accepted; the 3 other proposals of the time slot were rejected.` (`web-cal-accept-confirm.png`). |
| Q-25 | Calendrier illisible en mode sombre | **corrigé** | Sombre : grille `#031633`, libellés `rgb(222,226,230)`, lisible (`demo-cal-dark.png`). Voir N-06 pour les créneaux libres en mode sombre. |
| Q-26 | Noms d'activité tronqués | **corrigé** (avec N-06, N-07) | 128 px par heure, la case n'affiche que le nom de l'activité, infobulle `title` « nom / état / plage horaire » (`web-cal-tdc-1440.png`). |
| Q-27 | Évènement fantôme après enregistrement d'un créneau dessiné | **corrigé** (avec N-05) | Après enregistrement, le calendrier affiche exactement les créneaux de la base, aucun évènement parasite (dump t16 vs base). |
| Q-28 | Aucune action pour accepté/rejeté | **corrigé** | Les modales acceptée et rejetée affichent « View » → `/en/admin/scheduled-activities/<id>`. |
| Q-29 | Double confirmation pour les brouillons | **corrigé** | « Save » dans la modale du brouillon enregistre directement (toast « Successfully created new time slot! ») ; « Remove » retire sans confirmation. |
| Q-30 | Le calendrier mobile affiche ~2 heures | **partiellement** | Colonne des ressources de 129 px, ~3 heures visibles, aucun débordement de page. Mais les libellés de ressources sont maintenant tronqués au même texte : « Hall jeux… » ×5, « Table face … » ×2, « Table pro… » ×2, donc les lignes sont indiscernables sur un téléphone (l'infobulle `title` n'existe pas en tactile) (`demo-cal-390.png`). |
| Q-31 | Pas de bouton de réinitialisation dans la démo | **corrigé** | Lien dans le bandeau + carte du tableau de bord « Reset demo data » ; confirmation (focus sur Annuler) → toast « The demo data was restored. » ; données créées disparues. |
| Q-32 | Le tableau de bord de la démo compte les utilisateurs | **corrigé** | Aucun compteur « Users » dans le tableau de bord de la démo. |
| Q-33 | Admin local prérempli dans les formulaires publics | **corrigé** | Demo : pas de champ e-mail sur « Submit activity », nom vide sur « Register to activity » (`demo-propose.png`). |
| Q-34 | « local-admin » dans la base web | **corrigé** | La base web initialisée ne contient que admin, ash, visitor, unvalidated. |
| Q-35 | Habillage admin avant la redirection vers la connexion ; apparition tardive de la barre de navigation | **partiellement** | `/en/admin/events` en anonyme n'affiche plus la barre latérale (le corps SSR est un placeholder neutre `aria-busy` ; la capture avant hydratation est vide ; `web-anon-admin-prehydration.png`), puis redirection client vers `/login?target=…`. Mais le serveur n'utilise toujours pas la session : pour un utilisateur connecté, la barre de navigation SSR n'a ni « Administration » ni « Log out » (avant hydratation : « Conventionist Events English » ; après : « … Administration Log out English », `web-loggedin-home-prehydration.png`), et les requêtes admin anonymes répondent 200 au lieu d'une redirection serveur. Les spinners de chargement sont désormais différés (aucun à 100 ms, affiché à 600 ms avec une API lente). |
| Q-36 | Les formats de date diffèrent | **corrigé** | Public et admin utilisent tous deux « Mar 25, 2027, 9:00 AM » ; plus de libellés emoji. Résidu (ne mérite pas un point) : les plages publiques s'affichent « 9:00 AM - 10:00 AM », les plages admin « 9:00 – 10:00 AM ». |

**Totaux** : corrigés 33, partiellement 3 (Q-15, Q-30, Q-35), non corrigés 0, régressions 0.

### Détails de Q-15 (partiellement)

- **Ce qui se passe** (demo + web, [live]) : `/en/admin/activities?page=2` (21–29 of 29) → clic sur
  une ligne → Retour du navigateur → URL `/en/admin/activities?page=2`, tableau « 1–20 of 29 ». Avec
  une recherche : URL `?q=concert`, tableau « 1–3 of 3 » non filtré, champ de recherche vide. Un
  rechargement sur la même URL affiche la bonne page. Les liens côté client vers `?page=2&q=bulk`
  (depuis une autre page ou depuis la même liste) fonctionnent.
- **Pourquoi c'est important** : c'était la plainte centrale de Q-15 (parcourir élément par élément et
  revenir), et l'URL ment désormais sur ce qui est affiché ; le clic de tri/recherche suivant réécrit
  l'URL à partir du mauvais état.
- **Preuve** : `web-list-back-page2.png` ; sortie t8 `back /en/admin/activities?page=2 | 1–20 of 29` ;
  sortie t9 `back /en/admin/activities?q=concert | 1–3 of 3 | search box value ''`.
- **Cause probable** [code] : `src/lib/components/crud/CrudTable.svelte:63-147`. Lors d'une navigation
  popstate, l'état est lu une seule fois au montage (`initial = readListQuery(urlParams(), …)`), puis
  l'effet état→URL (`:104-127`) définit `syncedSearch` *avant* son `goto(…, { replace: true })`, dont
  l'échec est avalé par `.catch(() => {})` ; l'effet URL→état (`:130-147`) voit alors
  `query === syncedSearch` et ne relit jamais l'URL. (`goto` n'a pas d'option `shallow` ; le routage
  shallow se fait avec `replaceState` de `$app/navigation`.)
- **Correctif** : utiliser `replaceState(url, page.state)` pour état→URL, ne mettre à jour
  `syncedSearch` qu'après un changement effectif de l'URL, et relire la query dans un callback
  `afterNavigate`. Ajouter un test qui monte la liste avec `?page=2` via une navigation popstate.
  Éventuellement conserver la query de la liste dans le fil d'Ariane « Activities » des pages de
  détail/édition.
- **Responsable** : svelte-developer.

### Détails de Q-30 (partiellement)

- **Ce qui se passe** (390 px, [live]) : la colonne des ressources est plus étroite (129 px) et
  environ trois heures sont visibles, mais les libellés sont tronqués par des points de suspension au
  même endroit : « Hall jeux… » cinq fois, « Table face … » deux fois, « Table pro… » deux fois,
  « Salle mus… » deux fois.
- **Preuve** : `demo-cal-390.png` ; `EventCalendar.svelte:120-124` n'ajoute qu'une infobulle `title`,
  que les téléphones n'affichent jamais.
- **Correctif** : tronquer par le début ou par le milieu (garder le suffixe distinctif « …01 »),
  passer sur deux lignes, ou n'afficher que le nom du stand (la salle est déjà la ligne parente).
- **Responsable** : svelte-developer.

### Détails de Q-35 (partiellement)

- **Ce qui reste** (web, [live]) : le SSR n'utilise pas `locals.user`, donc chaque page d'un
  utilisateur connecté est servie avec une barre de navigation anonyme et les liens
  d'authentification apparaissent après l'hydratation ; les URL admin anonymes répondent 200 et sont
  redirigées par le client.
- **Preuve** : curl de `/en` avec un cookie admin : pas de « Log out »/« Administration » dans le
  HTML ; `web-loggedin-home-prehydration.png` (ressources retardées de 1,5 s).
- **Correctif** : comme dans QUIRKS-1 (`load` serveur qui expose la session, 303 pour les requêtes
  admin anonymes) si le flash compte ; sinon accepter et clore.
- **Responsable** : svelte-developer.

---

## 2. Nouvelles bizarreries introduites par les correctifs

### N-01 Changer de langue sur un formulaire modifié demande de « perdre » des modifications qui sont conservées, et Annuler laisse un état mixte — moyenne [live]
- **Ce qui se passe** (demo, web aussi) : saisir un nom dans « New activity », menu de langue →
  Français → la modale dit, déjà **en français**, « Ce formulaire contient des modifications non
  enregistrées. Quitter la page et les perdre ? ». « Quitter sans enregistrer » →
  `/fr/admin/activities/new` avec le nom saisi **toujours présent**. « Annuler » → l'URL reste
  `/en/admin/activities/new` mais toute l'interface (h1 « Nouvelle activité », `<html lang="fr">`) est
  en français ; le clic suivant dans la barre latérale redemande.
- **Pourquoi c'est bizarre** : l'avertissement est faux (QUIRKS-1 notait déjà qu'un changement de
  locale conserve la saisie du formulaire), et Annuler produit une URL anglaise avec une page
  française.
- **Preuve** : `demo-unsaved-locale-modal.png`, `demo-unsaved-locale-cancel.png` ; t11 étape 2 et t12
  (`cancel -> /en/admin/activities/new h1= Nouvelle activité html lang fr`). Cause :
  `LocaleMenu.svelte:32-34` appelle `chooseLocale(code)` avant la navigation que
  `CrudForm.svelte:46-65` (`beforeNavigate`) annule ensuite.
- **Correctif** : faire en sorte que la garde ignore les navigations qui ne changent que le segment de
  locale de la même route (le formulaire survit), ou n'appliquer `chooseLocale` dans `afterNavigate`
  que si la navigation n'a pas été annulée.
- **Responsable** : svelte-developer.

### N-02 Quitter un formulaire modifié avec le bouton Retour du navigateur ajoute une entrée d'historique — basse [live]
- **Ce qui se passe** : liste → « Add new » → saisie → Retour du navigateur → modale → « Leave without
  saving » → liste (longueur de l'historique 10 → 11). Un nouveau Retour ramène au formulaire « New
  activity » **vide** au lieu de la page précédant la liste ; Avancer revient à la liste.
- **Preuve** : t11 étape 5 (`after leave /en/admin/activities hist 11`, `back again ->
  /en/admin/activities/new`). Cause : `CrudForm.svelte:51-63` annule la navigation popstate et la
  rejoue avec `goto(target.href)` (un push).
- **Correctif** : pour `navigation.type === 'popstate'`, rejouer avec `history.go(navigation.delta)`
  (ou `goto(…, { replace: true })`) après la confirmation.
- **Responsable** : svelte-developer.

### N-03 La sélection groupée survit à une recherche : « Delete selected 20 » agit sur des lignes non affichées — moyenne [live]
- **Ce qui se passe** (web, Activités) : cocher la case d'en-tête (20 sélectionnés), puis rechercher
  `bulk 2` : le tableau affiche 7 lignes mais la barre d'outils indique toujours « 20 selected / Delete
  selected 20 ». La confirmation dit seulement « Do you really want to delete the 20 selected items? »
  sans les nommer.
- **Pourquoi c'est bizarre** : conserver la sélection entre les pages était la demande de Q-23, mais
  combiné à un filtre, l'utilisateur ne peut pas voir ce qu'il s'apprête à supprimer.
- **Preuve** : t14 (`select all: 20 selected` → `after search filter, sel: 20 selected | 1–7 of 7`) ;
  `CrudTable.svelte:220-230`.
- **Correctif** : vider la sélection quand la recherche/les filtres changent, ou afficher « 20
  sélectionnés (13 non affichés) » et lister les noms dans la boîte de confirmation.
- **Responsable** : svelte-developer.

### N-04 La liste de suggestions des créateurs reste ouverte après avoir quitté le champ — basse [live]
- **Ce qui se passe** : saisir `ash` dans la combobox des créateurs, appuyer sur Tab → le focus passe
  sur « Add », la liste de suggestions en position absolue reste ouverte par-dessus les champs suivants
  jusqu'à Échap ou une sélection.
- **Preuve** : `web-creators-after-tab.png` ; t13 `after Tab, list visible: 1`. Aucun gestionnaire
  blur/focusout dans `src/lib/components/fields/CreatorsField.svelte:185-250`.
- **Correctif** : fermer la liste sur `focusout` du groupe de champs (quand le focus quitte à la fois
  l'input et la liste).
- **Responsable** : svelte-developer.

### N-05 Le calendrier revient à 8:00 après chaque enregistrement ou acceptation — moyenne [live]
- **Ce qui se passe** (1440 px) : faire défiler la frise jusqu'à l'après-midi, dessiner un créneau à
  1:00 PM, Enregistrer → le calendrier est recréé et revient à sa position initiale (scrollLeft
  1400 → 1024, c'est-à-dire le matin). Même mécanisme après acceptation/rejet.
- **Pourquoi c'est bizarre** : planifier un après-midi oblige à refaire défiler après chaque action.
  Effet de bord du correctif de Q-27 (remontage `{#key}`).
- **Preuve** : `web-cal-after-save-scrolled.png` ; t24 (`after scroll ec-main:1400` → `after save
  scroll ec-main:1024`) ; `EventCalendar.svelte:84-86` (options construites une fois par montage, la
  page change sa clé).
- **Correctif** : mémoriser `scrollLeft`/`scrollTop` de `.ec-main` (et la date affichée) avant le
  changement de clé et les restaurer après le montage, ou mettre à jour `events` via l'API du
  calendrier au lieu de remonter le composant.
- **Responsable** : svelte-developer.

### N-06 Les créneaux libres sont des barres noires sans libellé, presque invisibles en mode sombre — basse [live]
- **Ce qui se passe** : depuis que Q-26 a retiré l'heure du corps de l'évènement, un créneau libre
  (sans activité) est une case noire pleine sans texte ; en mode sombre, c'est du noir sur `#031633`.
  Sa signification n'apparaît que dans l'infobulle au survol (« Free time slot »).
- **Preuve** : `web-cal-after-accept.png` (créneau de 10:00 sur « Table face pôle JdR 1 », 2:00 PM sur
  « Hall jeux 01 »), `demo-cal-dark.png` ; le titre de l'évènement est `''` pour les créneaux libres
  (dump t15).
- **Correctif** : donner un libellé aux créneaux libres (« Free » / « Libre ») et un style en contour
  adapté au thème.
- **Responsable** : svelte-developer.

### N-07 Thème clair : lignes horaires de la grille invisibles les jours d'évènement — basse [live]
- **Ce qui se passe** : les jours d'évènement sont surlignés avec `--ec-highlight-color: #cfe2ff` sur
  toute la grille ; en mode clair, les lignes horaires disparaissent (elles sont visibles en mode
  sombre et l'étaient dans QUIRKS-1), il est donc difficile de voir où commence une heure.
- **Preuve** : `web-cal-zoom.png`, `web-cal-tdc-1440.png` vs `demo-cal-dark.png` ;
  `EventCalendar.svelte:102` (`highlightedDates`), valeur calculée `--ec-highlight-color=#cfe2ff`.
- **Correctif** : un surlignage plus léger (`--bs-primary-bg-subtle` avec une opacité réduite) ou une
  couleur de bordure suffisamment contrastée dessus.
- **Responsable** : svelte-developer.

### N-08 Un lien de vérification invalide/expiré ne propose que « Sign up » — basse [live]
- **Ce qui se passe** (web) : `/verify-email?token=<used or expired>` affiche « This link is invalid
  or has expired. » et un unique bouton « Sign up », y compris quand l'utilisateur est connecté. Pour
  un compte sans mot de passe (Q-07) dont le lien a expiré, « Sign up » échoue (« e-mail déjà
  utilisé ») ; l'issue (« Forgot your password? », qui confirme bien l'e-mail) n'est pas proposée.
- **Preuve** : t5 (`reuse verify … This link is invalid or has expired. Sign up`), t25 ;
  `VerifyEmailPage.svelte:135-143`.
- **Correctif** : proposer « Log in » et « Forgot your password? » (ou « Envoyer un nouveau lien ») ;
  masquer « Sign up » pour un utilisateur connecté.
- **Responsable** : svelte-developer.

### N-09 Le message « le compte existe déjà » répète l'invitation à se connecter — basse [live]
- **Ce qui se passe** (web, Register to activity, anonyme, e-mail existant) : sous le champ e-mail :
  « An account already uses this e-mail address: please log in to continue. » + « Log in » + « Forgot
  your password? », et juste en dessous l'indication permanente « You can also log in to associate
  this registration to your account. » avec un autre lien « log in » vers la même URL.
- **Preuve** : `web-existing-account.png` ; liste des liens t5 (deux liens vers
  `/login?target=%2Fregister%2Factivity%2F…`).
- **Correctif** : masquer l'indication générique tant que l'erreur « le compte existe » est affichée.
- **Responsable** : svelte-developer.

### N-10 Les pages 404 publiques ont perdu l'habillage du site (web) — basse [live]
- **Ce qui se passe** : maintenant que `/event/nope`, `/register/slot/nope` renvoient une vraie 404
  (Q-04), la page est la page d'erreur racine nue : « 404 This page does not exist. Go back to
  homepage », sans barre de navigation, sans menu de langue/thème. Les 404 de l'admin conservent le
  layout admin. La formulation des 404 de l'admin diffère aussi entre web (« This page does not
  exist. ») et demo (« Not found / The requested item does not exist. »).
- **Preuve** : t27 (`web /event/nope 404 … | 404 This page does not exist. Go back to homepage`).
- **Correctif** : rendre les erreurs publiques à l'intérieur du layout `(public)` (`+error.svelte` dans
  `(public)`), et utiliser un seul message pour « élément inconnu ».
- **Responsable** : svelte-developer.

---

## 3. Vérifié sans rien trouver de nouveau

Persistance de la locale uniquement sur choix explicite (visiter `/evenement/tdc` ne fige pas le
français, c'est voulu), liste de contrôle du mot de passe en direct conforme aux règles du serveur,
vérification → définition du mot de passe → session, la réinitialisation confirme aussi l'e-mail d'un
compte sans mot de passe, message de connexion pour un compte non validé, toast de déconnexion, garde
non déclenchée après l'enregistrement d'une création/modification ni sur un formulaire intact ni après
un envoi vide échoué, `beforeunload` au rechargement, debounce de la recherche (une seule requête
`list_activities` pour 15 caractères saisis, aucune entrée d'historique ajoutée), aller-retour du tri
dans l'URL, borne de page (`?page=99` → dernière page), paramètres fantaisistes ignorés, filtres du
calendrier conservés dans l'URL (`?filter_state=…`) au rechargement et au changement de locale, erreur
de chevauchement à l'enregistrement d'un brouillon sur un créneau existant, Remove d'un brouillon sans
confirmation, réinitialisation de la démo (bandeau + tableau de bord), toutes les listes et pages
publiques tiennent en 390 px, titres par page en demo et en web, spinners différés (aucun à 100 ms).

## 4. Synthèse

| | Haute | Moyenne | Basse | Total |
|---|---|---|---|---|
| Points de QUIRKS-1 encore ouverts (partiellement) | 0 | 1 (Q-15) | 2 (Q-30, Q-35) | 3 |
| Nouveaux points N-01..N-10 | 0 | 3 (N-01, N-03, N-05) | 7 | 10 |

Q-01..Q-36 : **33 corrigés, 3 partiellement (Q-15, Q-30, Q-35), 0 non corrigé, 0 régression.** Les 4
anciens points de sévérité « haute » (Q-01, Q-02, Q-07, Q-13) sont corrigés. Toutes les observations
sont [live] ; les pistes de cause racine pour Q-15, N-01, N-02, N-05 sont [code].

Points prioritaires à corriger ensuite : Q-15 (le Retour depuis une page de détail affiche la mauvaise
page/recherche alors que l'URL est juste), N-03 (la suppression groupée agit sur des lignes masquées
après une recherche), N-01 (changement de locale sur un formulaire modifié), N-05 (réinitialisation du
défilement du calendrier après chaque action).
