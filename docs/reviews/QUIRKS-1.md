# QUIRKS-1 : chasse aux comportements bizarres / maladroits

> **Archive.** Ce document décrit une version de Conventionist dont le code a été supprimé du dépôt
> (dernier état : commit `bef2e56`). Il ne décrit pas l'application actuelle : voir
> `docs/FUNCTIONAL-SPECS.md`, `docs/ARCHITECTURE.md` et `docs/API-CONTRACT.md`.

Date : 2026-12-15. Périmètre : UX et comportements étranges, surprenants, incohérents ou agaçants pour
un utilisateur réel, **y compris les comportements conformes à la spec**. Ce n'est pas une revue de
conformité.

## Méthode

- Builds utilisés tels que trouvés dans `app/` (construits le 2026-12-15 à 08:49, aucun fichier source
  plus récent que les builds).
- `build-demo/` servi par un petit serveur statique (résolution `.html` + repli sur `index.html`) sur
  `127.0.0.1:4810`.
- `build-web/` lancé avec `ORIGIN=http://127.0.0.1:4811 NODE_ENV=production DATABASE_SEED=demo
  BODY_SIZE_LIMIT=8M RATE_LIMIT_MAX=40 RATE_LIMIT_IP_MAX=200 node scripts/serve-web.js` et un
  `DATABASE_PATH` temporaire. Sortie du mailer console lue dans le journal du serveur.
- Piloté avec Playwright-core + Chromium headless (chrome-headless-shell 1255), locale du navigateur
  `en-US` sauf mention contraire, largeurs 1440 px et 390 px.
- Captures d'écran : `/tmp/claude-1000/s/986408069684/scratchpad/q/shots/` (91 fichiers ; celles
  citées ci-dessous sont désignées par leur nom de fichier dans ce répertoire).
- Les deux serveurs ont été arrêtés à la fin.

**Légende** : **[live]** = reproduit dans un navigateur pendant cette session ; **[code]** = déduit
du code source uniquement. Sévérité : haute / moyenne / basse.

---

## A. Site public

### Q-01 Les visiteurs anglophones arrivent toujours sur le site français — haute [live]
- **Ce qui se passe** (demo + web, tauri aussi) : profil de navigateur vierge avec `navigator.languages =
  ["en-US"]` (essayé aussi avec `de-DE`), ouverture de `/` → redirection vers `/fr`. `localStorage`
  contient déjà `conventionist:locale = "fr"` avant que la redirection ne soit calculée.
- **Pourquoi c'est bizarre** : la branche « préférence du navigateur » de `preferredLocale()` ne peut
  jamais s'exécuter, donc chaque première visite est en français quoi que dise le navigateur.
- **Preuve** : sortie d'exécution `en-US http://127.0.0.1:4810/fr [["en-US"],{"conventionist:locale":"fr"}]` ;
  cause `src/lib/i18n/index.ts:25-29` : `locale = writable(loadLocale())` (par défaut `fr`), et son
  callback `subscribe` s'exécute immédiatement et écrit la valeur par défaut dans `localStorage`.
  `preferredLocale()` (`index.ts:75-91`) lit ensuite cette valeur stockée en premier.
- **Correctif** : ne persister la locale que lorsque l'utilisateur en choisit une (LocaleMenu) ou
  lorsqu'une page localisée est visitée, jamais la valeur initiale par défaut ; ou faire en sorte que
  `preferredLocale()` ignore une valeur qu'elle n'a pas stockée.

### Q-02 Clés de traduction brutes sur le formulaire « Submit activity » en anglais — haute [live]
- **Ce qui se passe** (toutes les cibles, en) : `/register/slot/{id}` affiche les deux en-têtes
  d'accordéon sous la forme `__event.activity.submit_activity.select_existing_activity` et
  `__event.activity.submit_activity.create_new_activity` (web : la seconde, également utilisée comme
  `<legend>`).
- **Pourquoi c'est bizarre** : c'est le principal formulaire d'appel à l'action public, et en anglais
  il affiche des placeholders de développeur.
- **Preuve** : `demo-propose.png` ; `src/lib/i18n/locales/en.json:267-268` (copiées telles quelles
  depuis l'ancien `translations/messages.en.yaml:72`, qui n'a jamais été traduit). Ce sont les seules
  valeurs préfixées par `__` dans le fichier.
- **Correctif** : les traduire (« Select one of my activities », « Create a new activity ») et ajouter
  un test qui échoue sur toute valeur de locale commençant par `__`.

### Q-03 « Register to this activity » est encore proposé après l'inscription, et renvoie en arrière — basse [live]
- **Ce qui se passe** (demo, et web une fois connecté) : s'inscrire à une activité, puis cliquer de
  nouveau sur « Register to this activity » sur la page de l'évènement → redirection immédiate vers
  l'évènement avec le toast « You have already registered for this activity! ».
- **Pourquoi c'est bizarre** : la page propose une action puis la refuse. Rien sur la page de
  l'évènement n'indique « vous êtes inscrit ».
- **Preuve** : sortie d'exécution `.../event/tdc-2025 [ 'You have already registered for this activity!' ] 1`
  (le lien est toujours présent).
- **Correctif** : faire en sorte que `get_public_event` signale les activités auxquelles l'utilisateur
  courant est inscrit, et afficher un badge « Inscrit » à la place du lien.

### Q-04 Les URL d'évènement / d'élément inconnues répondent HTTP 200 (soft 404) en web — basse [live]
- **Ce qui se passe** (web) : `GET /event/nope`, `/register/slot/nope`,
  `/fr/admin/events/<unknown uuid>` renvoient **200**. La page affiche ensuite « Not found » / « The
  requested item does not exist. » côté client. `/en/nope` renvoie correctement 404.
- **Pourquoi c'est bizarre** : les robots d'indexation et les vérificateurs de liens voient des pages
  valides, et l'entrée d'historique du navigateur est une page « réussie ».
- **Preuve** : tableau des statuts curl pendant la session ; capture `web-edge_event_nope.png`.
- **Correctif** : sur la cible web, charger l'entité dans un `load` universel et faire `error(404)`
  lorsqu'elle est absente, afin que le SSR renvoie 404.

### Q-05 Les titres de page n'identifient pas la page — basse [live]
- **Ce qui se passe** : le `<title>` de la page publique d'un évènement est simplement
  « Conventionist » (sans nom d'évènement). Toutes les pages du back-office (liste, détail, édition,
  calendrier) ont pour titre « Administration · Conventionist ».
- **Pourquoi c'est bizarre** : onglets, historique et favoris sont indiscernables, et les liens
  partagés n'ont pas de titre significatif.
- **Preuve** : sortie d'exécution `title=Conventionist` pour `/event/tdc-2025`, `title=Administration ·
  Conventionist` pour `/fr/admin/events/...` et `/en/admin/users`.
- **Correctif** : définir `<svelte:head><title>` pour chaque page (nom de l'évènement, « Events ·
  Administration », « Edit 'CPC' · Venues »...).

### Q-06 La fixture de démo « TDC 2025 » se déroule en 2027 — basse [live]
- **Ce qui se passe** : la page d'accueil liste « TDC 2025 » daté du 25–26 mars 2027.
- **Pourquoi c'est bizarre** : c'est la première chose que voit un visiteur de la démo, et ça
  ressemble à un bug.
- **Preuve** : `demo-home-1440.png`, `web-home-1440.png`.
- **Correctif** : renommer l'évènement de la fixture (par exemple « TDC ») ou dériver son nom de ses
  dates.

## B. Comptes et authentification (cible web)

### Q-07 Les comptes créés par les formulaires publics sont une impasse — haute [live]
- **Ce qui se passe** (web) : un visiteur anonyme soumet une activité avec `newbie@example.com`. Un
  utilisateur est créé avec le mot de passe inutilisable `!` et reçoit « Please confirm your e-mail ».
  Le lien ouvre un formulaire demandant **nom d'utilisateur et mot de passe**, que le visiteur n'a
  jamais choisis. Plus tard, le même visiteur s'inscrivant comme participant avec cet e-mail obtient
  « An account already uses this e-mail address: please log in to continue. » Il ne peut pas non plus
  se connecter. La seule issue est « Forgot your password? », et rien n'y renvoie.
- **Pourquoi c'est bizarre** : trois écrans d'affilée demandent quelque chose que l'utilisateur ne
  peut pas avoir. Sa proposition reste dans l'état `created` (« Freshly created, not yet submitted for
  review ») pour les organisateurs jusqu'à ce que l'e-mail soit confirmé.
- **Preuve** : `web-verify-newbie.png` ; ligne en base `newbie|newbie@example.com|[]||!` ; activité
  programmée `newbie|created|My board game` ; sortie d'exécution de la seconde inscription de
  participant. Cause : `src/lib/backend/commands/public.ts:430-432` (ancien OQ-019).
- **Correctif** : pour les comptes sans mot de passe, faire de l'e-mail de vérification un lien
  « définissez votre mot de passe » (flux de réinitialisation qui confirme aussi l'e-mail). Dans le
  message « le compte existe déjà », mettre un lien vers la page de réinitialisation du mot de passe.

### Q-08 Les règles de mot de passe diffèrent entre inscription et réinitialisation, et apparaissent une par une — moyenne [live]
- **Ce qui se passe** (web) : l'inscription accepte `secret123` (min. 6). Le formulaire de
  réinitialisation rejette ensuite successivement : non-concordance (côté client), puis « at least 12
  characters », puis « The password strength is too low ». Chaque règle n'apparaît qu'une fois la
  précédente corrigée, sans indication préalable.
- **Pourquoi c'est bizarre** : un mot de passe suffisant pour s'inscrire est « trop faible » pour une
  réinitialisation. L'utilisateur doit faire trois allers-retours pour découvrir les règles.
- **Preuve** : sorties d'exécution de `s10`/`s11` (trois messages d'erreur successifs) ; SPEC BR-041.
- **Correctif** : afficher les règles en texte d'aide sous le champ et renvoyer toutes les violations
  d'un coup. Envisager d'aligner l'inscription sur les règles de réinitialisation (nécessite une
  décision produit, puisque c'est un comportement hérité).

### Q-09 Ouvrir un lien de réinitialisation déjà utilisé ou expiré ne donne aucune explication — moyenne [live]
- **Ce qui se passe** (web) : après une réinitialisation réussie, rouvrir le même lien de l'e-mail →
  arrivée silencieuse sur « Reset your password » (formulaire de demande). Le toast « lien invalide »
  n'apparaît jamais (scruté pendant 3 s). Idem en ouvrant `/password/reset` sans session de
  réinitialisation.
- **Pourquoi c'est bizarre** : l'utilisateur ne sait pas si le lien a fonctionné, a expiré, ou si
  l'application est cassée.
- **Preuve** : `web-reset-reuse.png` ; deux appels `422 check_password_reset` dans la console. Le toast
  est poussé dans `src/lib/components/auth/reset-session.ts:28-31` depuis un `load` pendant
  l'hydratation, juste avant `redirect()`, et il est perdu.
- **Correctif** : transporter le message dans la redirection (par exemple `?error=invalid`) et
  l'afficher en alerte sur la page de demande, plutôt que de compter sur un toast mis en file pendant
  le chargement initial.

### Q-10 Se déconnecter depuis le back-office mène au formulaire de connexion, ciblant le back-office — moyenne [live]
- **Ce qui se passe** (web) : dans `/en/admin/events`, menu utilisateur → « Sign out » → l'URL est
  `/login?target=%2Fen%2Fadmin%2Fevents`, et non la page d'accueil.
- **Pourquoi c'est bizarre** : l'utilisateur vient de demander à partir et on lui demande de se
  reconnecter, avec une cible de retour vers l'endroit où il était.
- **Preuve** : sortie d'exécution `AFTER LOGOUT http://127.0.0.1:4811/login?target=%2Fen%2Fadmin%2Fevents`.
  Cause : situation de concurrence entre `logout.ts:9-10` (`session.user = null` puis `goto(home)`) et
  la garde du layout admin `src/routes/[locale=locale]/admin/+layout.svelte:32-33`, qui redirige vers
  la connexion dès que `session.user` est null.
- **Correctif** : naviguer d'abord vers l'accueil et vider la session ensuite, ou ajouter un indicateur
  « déconnexion en cours » que la garde respecte.

### Q-11 Après confirmation de l'e-mail, l'utilisateur doit se reconnecter — basse [live]
- **Ce qui se passe** (web) : le lien de vérification demande nom d'utilisateur + mot de passe, puis
  redirige vers `/login` (non connecté) avec « Your email address has been verified. », donc les mêmes
  identifiants sont saisis deux fois de suite.
- **Pourquoi c'est bizarre** : conforme à la spec AUTH-008 (héritée), mais maladroit.
- **Preuve** : sortie d'exécution `AFTER VERIFY URL http://127.0.0.1:4811/login`.
- **Correctif** : ouvrir une session en cas de vérification réussie (le mot de passe vient d'être
  vérifié), puis rediriger vers la cible/l'admin.

### Q-12 Mélange de formulations : « Log in » / « Login instead » / « Sign out » / « Register instead » — basse [live]
- **Ce qui se passe** : la barre de navigation dit « Log in » mais le menu utilisateur dit « Sign
  out » ; la page d'inscription dit « Login instead » (nom employé comme verbe). Les libellés mélangent
  les styles de casse : « Max Number Of Participants », « Allow Activity Registration » (Title Case) à
  côté de « Enter a password » et « Number of attendees ».
- **Preuve** : textes des pages dans les sorties d'exécution (`s8`, `s9`, `s5`) ; `en.json` `sign_out`
  (ligne 437).
- **Correctif** : choisir « Log in / Log out » et la casse de phrase dans tout `en.json`.

## C. Back-office (CRUD)

### Q-13 L'enregistrement d'un lieu échoue en bloc lorsqu'un étage/salle/stand supprimé est utilisé — haute [live]
- **Ce qui se passe** (web) : éditer le lieu CPC, téléverser un plan, supprimer l'étage « RDC » (la
  confirmation dit *« It will be deleted when the form is saved. »*) et l'étage « 1e étage »,
  Enregistrer → HTTP 409, bandeau « This item cannot be deleted because other items depend on it. »
  **Rien** n'est enregistré (ni le plan ni la suppression de l'étage inutilisé « 1e étage »), le message
  n'indique pas quel élément est utilisé, et le formulaire garde RDC masqué, si bien que l'utilisateur
  ne peut pas voir ce qui bloque.
- **Pourquoi c'est bizarre** : l'aide de la section dit *« Items removed from this list are deleted
  when saving, unless time slots use them »*, ce qui laisse entendre que les éléments utilisés sont
  conservés et que le reste est enregistré.
- **Preuve** : `web-venue-after-save.png` ; console `409 POST /api/commands/update_venue` ; la base a
  toujours 4 étages et un plan vide ; chaîne d'aide `en.json:96`.
- **Correctif** : nommer le ou les éléments bloquants dans l'erreur et les restaurer dans le
  formulaire ; ou faire correspondre le comportement au texte d'aide (conserver les éléments utilisés
  et enregistrer le reste), et reformuler la boîte de confirmation.

### Q-14 La colonne « Creators » de la liste des activités vaut toujours « None » — moyenne [live]
- **Ce qui se passe** (web, admin) : `/en/admin/activities` affiche « Creators: None » pour chaque
  ligne, alors que `activity_creators` contient des lignes (par ex. « Visitor activity » → visitor,
  « My board game » → newbie).
- **Preuve** : `web-admin-activities-1440.png` ; cause `src/lib/backend/commands/activities.ts:91`
  `(row) => toActivity(row, [])`. La liste ne charge jamais les créateurs, seulement `creator_ids`.
- **Correctif** : charger les références des créateurs dans la requête de liste (GROUP_CONCAT des noms
  d'utilisateur ou un `loadCreators` groupé), comme le fait la page de détail.

### Q-15 Page, tri et recherche de la liste sont perdus au retour arrière et au rechargement — moyenne [live]
- **Ce qui se passe** (toutes les cibles) : liste des activités, aller en page 2, ouvrir un élément,
  bouton Retour du navigateur → de nouveau page 1. Saisir une recherche, recharger → recherche effacée.
  Le tri est également perdu.
- **Pourquoi c'est bizarre** : parcourir une longue liste élément par élément oblige à repaginer après
  chaque visite. Les liens vers une liste filtrée ne peuvent pas être partagés.
- **Preuve** : sortie d'exécution `page2 … 21–29 of 29` puis `back from detail … 1–20 of 29` ; l'état
  est local au composant dans `src/lib/components/crud/CrudTable.svelte:48-56`. Les sélecteurs de
  filtre (lieu, évènement, état) ne sont pas non plus dans l'URL.
- **Correctif** : stocker `page`, `sort`, `direction`, `search` et les filtres dans la query string
  (`replaceState`) et les relire au chargement.

### Q-16 La recherche à plusieurs mots ne trouve rien ; les accents ne sont pas normalisés — basse [live + code]
- **Ce qui se passe** : rechercher `bulk 1` renvoie « No results. » alors que « Bulk activity 01..19 »
  existent. Toute la chaîne forme un seul `LIKE '%…%'`. Le `LIKE` de SQLite n'est insensible à la casse
  que pour l'ASCII, donc « activite » ne correspond pas à « Activité » [code].
- **Preuve** : sortie d'exécution `search bulk 1 … No results.` ; `src/lib/backend/common.ts:33-35`.
- **Correctif** : découper la recherche sur les espaces et combiner les termes par AND (comportement
  d'EasyAdmin). Éventuellement normaliser les accents dans une colonne de recherche.

### Q-17 Mobile : la barre d'outils des activités programmées déborde, « Add new » est hors écran — moyenne [live]
- **Ce qui se passe** (390 px) : les deux sélecteurs de filtre + « Add new » ne passent pas à la
  ligne, la page fait donc 688 px de large et nécessite un défilement horizontal. Toutes les autres
  listes tiennent (scrollWidth 390).
- **Preuve** : `web-admin-scheduled-activities-390.png`.
- **Correctif** : laisser la barre d'outils passer à la ligne (`flex-wrap`, sélecteurs `w-100` sous
  `sm`), comme le fait la liste des créneaux.

### Q-18 Mobile : les lignes des créneaux sont indiscernables — basse [live]
- **Ce qui se passe** (390 px) : seules les colonnes « Starts at » et « Event » restent, donc trois
  lignes affichent « Mar 26, 2027, 3:00 PM / TDC 2025 » sans stand. La liste des créneaux est aussi la
  seule liste sans champ de recherche (`searchable={false}`).
- **Preuve** : `web-admin-time-slots-390.png` ;
  `src/routes/[locale=locale]/admin/time-slots/+page.svelte:76`.
- **Correctif** : afficher le stand (libellé court) sur petit écran à la place de l'évènement, et
  ajouter une recherche sur les noms de stand/salle.

### Q-19 Les modifications de formulaire non enregistrées sont perdues sans avertissement lors de la navigation — moyenne [live + code]
- **Ce qui se passe** (toutes les cibles) : saisir un nom et une description dans « New activity »,
  cliquer sur « Floors » dans la barre latérale → aucun avertissement ; Retour → le formulaire est vide.
  Il en va de même pour le long éditeur de lieu.
- **Preuve** : sortie d'exécution `navigated away without warning … back: name = ""` ; aucun
  `beforeNavigate`/`beforeunload` nulle part dans `src/`.
- **Correctif** : une garde `beforeNavigate` + `beforeunload` dans `CrudForm` lorsque le formulaire est
  modifié.

### Q-20 Les boîtes de confirmation donnent le focus au bouton rouge « Confirm » — moyenne [live]
- **Ce qui se passe** : cliquer sur Supprimer d'une ligne → la boîte s'ouvre avec le focus sur
  **Confirm** (style `btn-danger`), donc un appui malencontreux sur Entrée supprime. Le même bouton
  rouge est utilisé pour des confirmations non destructives (« Accept this schedule? », « Save this
  time slot? »).
- **Preuve** : sortie d'exécution `focused in confirm: Confirm` puis Entrée a déclenché la
  suppression ; `src/lib/components/ConfirmModal.svelte:19-24`.
- **Correctif** : donner le focus à Annuler pour les confirmations destructives, et passer une
  variante (`danger` / `primary`) à chaque appel.

### Q-21 Messages de validation incohérents ; les dates vides disent « date invalide » — basse [live]
- **Ce qui se passe** : les champs obligatoires vides donnent « Please enter a name » pour les noms,
  « This value should not be blank. » pour les sélecteurs, et « This value is not a valid date and
  time. » pour les champs de date vides.
- **Preuve** : `web-new-events-errors.png`, sortie d'exécution `s20`.
- **Correctif** : signaler une date vide comme vide, et utiliser un seul style de message (« Please
  select a venue », « Please enter a start date »).

### Q-22 Les « Creators » ne peuvent être ajoutés qu'en saisissant un nom d'utilisateur ou un e-mail exact — basse [live]
- **Ce qui se passe** : le widget des créateurs est une zone de texte libre « Exact username or e-mail
  address » + « Add », sans suggestions.
- **Preuve** : `web-new-events-errors.png`, `web-venue-edit-1440.png`.
- **Correctif** : une autocomplétion sur les utilisateurs (admin) ou au moins un message « utilisateur
  introuvable ».

### Q-23 Retour de suppression groupée : « item(s) » et un « depends on it » générique — basse [live]
- **Ce qui se passe** : supprimer 3 activités (dont une utilisée) affiche deux toasts : `"Activité de
  jeu" was not deleted: This item cannot be deleted because other items depend on it.` et
  `Successfully deleted 2 item(s)!`. La sélection est aussi effacée au changement de page.
- **Preuve** : sortie d'exécution `s19`.
- **Correctif** : de vraies formes plurielles, et indiquer ce qui en dépend (« utilisée par 3
  activités programmées »).

## D. Calendrier

### Q-24 Accepter une proposition rejette silencieusement toutes les propositions concurrentes — moyenne [live]
- **Ce qui se passe** (web) : le créneau de 9:00 de « Table face pôle JdR 1 » a 4 propositions.
  Accepter « Visitor activity » → confirmation « Accept this schedule? » → les trois autres passent au
  rouge (rejetées), sans avertissement avant ni toast après.
- **Pourquoi c'est bizarre** : conforme à BR-013, mais l'utilisateur n'est pas informé d'un effet de
  bord irréversible (le rejet est définitif).
- **Preuve** : sortie d'exécution `s17` (couleurs avant/après) ; `web-cal-after-accept.png`.
- **Correctif** : lister dans le texte de confirmation les propositions qui seront rejetées, et les
  mentionner dans le toast de succès.

### Q-25 Le calendrier est illisible en mode sombre — moyenne [live]
- **Ce qui se passe** (demo/web, thème Dark) : la frise garde un fond blanc/cyan clair tandis que les
  noms de ressources et les libellés d'heure deviennent gris clair, donc presque invisibles.
- **Preuve** : `demo-cal-dark.png`.
- **Correctif** : associer les variables CSS de @event-calendar à `--bs-body-bg` / `--bs-body-color`
  de Bootstrap sous `[data-bs-theme=dark]`, et utiliser une couleur de surbrillance adaptée au thème.

### Q-26 Les noms d'activité sont tronqués en moignons illisibles — moyenne [live]
- **Ce qui se passe** (1440 px) : les colonnes d'une heure font environ 64 px de large, donc les
  évènements affichent « 9:00 AM / », « 10:00 A… » ; le nom de l'activité n'est jamais lisible, et les
  libellés d'en-tête sont coupés (« 10:00 … »). Quatre propositions qui se chevauchent s'empilent en
  barres jaunes/grises identiques.
- **Preuve** : `web-cal-tdc-1440.png`.
- **Correctif** : définir un `slotWidth` plus large (ou un contrôle de zoom), masquer l'heure dans le
  corps de l'évènement (elle est déjà donnée par la position), et ajouter une infobulle `title` avec le
  nom et l'état de l'activité.

### Q-27 Un évènement fantôme apparaît après l'enregistrement d'un créneau dessiné — basse [live]
- **Ce qui se passe** (web) : dessiner un créneau sur « Table face pôle JdR 2 », Enregistrer →
  confirmer → le calendrier se recharge et un évènement sans style « 12… » apparaît sur la ligne
  « Salle musique », où aucun créneau n'existe en base. Il disparaît après un rechargement complet.
- **Preuve** : `web-cal-after-save.png` ; la base n'a aucun créneau sur ce stand. Le rechargement
  remplace tout l'objet `options` (`EventCalendar.svelte` `calendarOptions = $derived(options())`)
  alors que des évènements temporaires ont été ajoutés de façon impérative.
- **Correctif** : ne mettre à jour que `events`/`resources` via l'API du calendrier après un
  enregistrement (ou remonter le calendrier avec `{#key}`).

### Q-28 La modale du calendrier pour les activités acceptées/rejetées n'a aucune action — basse [live]
- **Ce qui se passe** : cliquer sur une activité rejetée ou acceptée → la modale n'affiche que le titre
  et les horaires. Le lien « View » n'est rendu que lorsque l'activité peut encore être
  acceptée/rejetée.
- **Preuve** : sortie d'exécution `REJECTED modal: Activity / Visitor activity / Starts at… / Ends at…` ;
  `src/lib/components/calendar/CalendarModal.svelte` (le lien View est à l'intérieur de
  `{#if selection.kind === 'activity' && selection.canBeValidated}`).
- **Correctif** : toujours afficher « View » pour les activités.

### Q-29 Double confirmation pour enregistrer un créneau dessiné ; confirmation pour retirer un brouillon non enregistré — basse [live]
- **Ce qui se passe** : dessiner → cliquer sur le brouillon → modale → « Save » → une seconde boîte
  « Save this time slot? ». Retirer un brouillon jamais enregistré demande aussi une confirmation.
- **Preuve** : `web-cal-draft-modal.png`, `web-cal-save-confirm.png` ; `CalendarPage.svelte`
  `saveSlot` / `removeSlot`.
- **Correctif** : supprimer ces confirmations. Le bouton Save de la modale est déjà la confirmation, et
  un brouillon ne coûte rien à redessiner.

### Q-30 Le calendrier mobile affiche environ deux heures à la fois — basse [live]
- **Ce qui se passe** (390 px) : la colonne des ressources occupe les deux tiers de la largeur. La
  grille affiche 6:00–7:00 et nécessite un défilement horizontal dans le conteneur. Dessiner un créneau
  par glisser tactile est peu praticable.
- **Preuve** : `demo-cal-390.png`.
- **Correctif** : colonne des ressources plus étroite sur petit écran (`resourceLabelContent` avec
  troncature), ou une vue liste de repli pour les téléphones.

## E. Cibles demo / locales

### Q-31 La démo dit que les données « peuvent être réinitialisées à tout moment » mais il n'y a pas de bouton de réinitialisation — moyenne [live + code]
- **Ce qui se passe** (demo, et tauri) : le bandeau indique « Demo mode: data is stored in your
  browser only and can be reset at any time. » Le menu utilisateur ne contient que « Back to
  website ». Aucune interface n'appelle `reset_demo_data`, donc la seule façon de réinitialiser est
  d'effacer les données du site dans le navigateur.
- **Preuve** : sortie d'exécution `menu: local-admin (…) Back to website` ; `grep reset_demo_data` ne
  trouve la commande que dans `src/lib/backend/commands/system.ts:30`.
- **Correctif** : ajouter « Réinitialiser les données de démo » (avec confirmation) dans le menu
  utilisateur ou le tableau de bord des cibles locales.

### Q-32 Le tableau de bord de la démo compte « Users: 5 » mais la gestion des utilisateurs n'y existe pas — basse [live]
- **Ce qui se passe** (demo) : le pied du tableau de bord affiche « Users: 5 ». `/en/admin/users` dit
  « User management only exists in the web version. »
- **Preuve** : `demo-admin-dark.png` ; `src/lib/backend/commands/dashboard.ts:57-58` compte les
  utilisateurs pour tout admin ; `Dashboard.svelte:93-94`.
- **Correctif** : renvoyer `users: null` hors de la cible web.

### Q-33 Les cibles locales préremplissent les formulaires publics avec « local-admin@conventionist.localhost » — basse [live]
- **Ce qui se passe** (demo) : « Submit activity » affiche un champ e-mail désactivé
  `local-admin@conventionist.localhost`. « Register to activity » préremplit le nom « local-admin ».
  Voulu (D-4), mais pour un visiteur de la démo cela ressemble à des données de test qui ont fuité.
- **Preuve** : `demo-propose.png`, sortie d'exécution `s27` (`register-name:text=local-admin`).
- **Correctif** : dans les cibles locales, masquer le champ e-mail et laisser le nom vide (ou utiliser
  un nom d'affichage convivial comme « Organisateur »).

### Q-34 La base web initialisée avec `DATABASE_SEED=demo` contient un compte « local-admin » — basse [live]
- **Ce qui se passe** (web) : la liste des utilisateurs affiche `local-admin /
  local-admin@conventionist.localhost / Admin`, un compte auquel personne ne peut se connecter (mot de
  passe `!`).
- **Preuve** : texte de la liste des utilisateurs dans `admin-web.txt` ;
  `src/lib/server/db/index.ts:18-20` appelle `ensureLocalUser` sur la cible web.
- **Correctif** : ne pas créer l'utilisateur local sur la cible web (les fixtures qui y font référence
  peuvent utiliser `admin`).

## F. Transverse

### Q-35 Les visiteurs anonymes voient l'habillage de l'admin avant d'être redirigés vers la connexion (web) — basse [live]
- **Ce qui se passe** (web) : le rendu serveur de `/en/admin/events` pour un utilisateur anonyme
  contient toute la barre latérale de l'admin plus un spinner, puis le client redirige vers
  `/login?target=…`. Les utilisateurs connectés voient la barre de navigation publique faire apparaître
  ses liens d'authentification (« Administration », « Sign out ») après l'hydratation, et chaque page
  affiche d'abord « Loading… » alors que le serveur connaît déjà la session.
- **Preuve** : `web-anon-admin-flash.png`, `web-admin-home-ssr.png` (ressources retardées de 800 ms
  pour rendre visible l'état avant hydratation) ; curl du HTML SSR.
- **Correctif** : sur la cible web, résoudre la session dans un `load` serveur (`locals.user`) et
  rediriger les requêtes admin anonymes avec un 303 côté serveur. Rendre la barre de navigation à
  partir de ces données.

### Q-36 Les formats de date diffèrent entre site public et back-office — basse [live]
- **Ce qui se passe** : le site public affiche « Mar 25, 2027 9:00 AM » (sans virgule) ; le
  back-office affiche « Mar 25, 2027, 9:00 AM ». Les libellés de créneau utilisent le format emoji
  « ⏲ … ➡ … ».
- **Preuve** : sorties d'exécution `s5` vs `admin-web.txt`.
- **Correctif** : un formateur partagé unique dans `#lib/utils/format.ts` pour tous les affichages de
  date-heure.

---

## Synthèse

| Domaine | Haute | Moyenne | Basse | Total |
|---|---|---|---|---|
| A. Site public | 2 | 0 | 4 | 6 |
| B. Authentification | 1 | 3 | 2 | 6 |
| C. Back-office | 1 | 5 | 5 | 11 |
| D. Calendrier | 0 | 3 | 4 | 7 |
| E. Demo / local | 0 | 1 | 3 | 4 |
| F. Transverse | 0 | 0 | 2 | 2 |
| **Total** | **4** | **12** | **20** | **36** |

Les 36 points ont tous été observés en direct. Trois d'entre eux reposent en partie sur le code : la
moitié « accents » de Q-16, la partie « aucune garde nulle part » de Q-19 et la partie « aucun
appelant » de Q-31.

Vérifié sans rien trouver de bizarre : persistance du thème et absence de flash de thème au
rechargement (theme-init), le changement de locale conserve la même page (chemins publics localisés et
admin) et conserve la saisie des formulaires, un double clic sur un bouton d'envoi n'envoie qu'une
requête, persistance de la démo entre rechargements, retour/avance et rechargement sur le calendrier,
les liens profonds vers `/admin/...` redirigent vers le back-office localisé, page 404 pour les chemins
inconnus, les pages réservées au web sont en 404 dans la démo.
