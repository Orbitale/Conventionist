# REVIEW-2 : suivi de REVIEW-1 après la série de corrections

> **Archive.** Ce document décrit une version de Conventionist dont le code a été supprimé du dépôt
> (dernier état : commit `bef2e56`). Il ne décrit pas l'application actuelle : voir
> `docs/FUNCTIONAL-SPECS.md`, `docs/ARCHITECTURE.md` et `docs/API-CONTRACT.md`.

- Date : 2026-12-15. Relecteur : responsable QA (spec-compliance-review, section B).
- Périmètre : tout ce que couvrait REVIEW-1 (`app/`, `docs/SPEC.md` y compris 7bis/7ter, `docs/COMMANDS.md`), plus le
  code ajouté lors de la série de corrections et `.github/workflows/app.yaml`.
- Méthode : chaque affirmation ci-dessous a été vérifiée en lisant le code et, quand c'était possible, à l'exécution sur le
  serveur web **buildé** (`node build-web`, fixtures de démo, bases de données temporaires dans le scratchpad). Les rapports
  de correction n'ont pas été pris pour argent comptant. Aucun autre agent ne travaillait pendant la revue.

## 0. Résumé

| | Nombre |
|---|---|
| Constats F-01..F-30 de REVIEW-1 | **corrigés 27**, **partiellement corrigés 3** (F-05, F-10, F-22), non corrigés 0, régressés 0 |
| P0 de REVIEW-1 (F-01, F-02, F-03) | les 3 **corrigés** et vérifiés à l'exécution ou par des tests DOM |
| Nouveaux constats (N-01..N-12) | **P0 : 0**, **P1 : 1** (N-01), **P2 : 11** |
| P1 ouverts au total | 3 : N-01 (contournement de la limitation de débit), F-05 (même cause), F-10 (shell Tauri toujours jamais compilé) |
| Éléments de la spec, cible web | done 92, deviates 6 (tous consignés dans la SPEC 7ter, en attente de confirmation du product owner), partial 0, missing 0, n/a 1 (REVIEW-1 : done 83, partial 9, deviates 5, missing 1) |
| Contrat des commandes | 64 commandes partagées, mêmes noms et mêmes contrôles d'accès en TS et en Rust ; 10 réservées au web ; les 74 dans COMMANDS.md. 110 scénarios de contrat partagés (68 commandes) passent sur node:sqlite, sql.js et Rust. |
| Vérification | check, lint, test (71 fichiers, 908 tests), couverture (89,19 % des instructions), 3 builds, smoke:web (34 vérifications), cargo fmt, clippy, test (61 + 1 contrat) : **tout passe**. `cargo clippy --features app` **ne peut toujours pas compiler ici** (pas de glib/WebKitGTK), et le workflow CI n'a jamais tourné. |

Principaux points encore ouverts :

1. **N-01 (P1, sécurité)** : le limiteur de débit est ignoré pour toute requête ayant une session valide. Un
   attaquant inscrit par lui-même peut attaquer `login` par force brute pour n'importe quel compte sans limite, et appeler `register`
   sans limite, ce qui envoie des e-mails de vérification à des adresses arbitraires. Reproduit à l'exécution (section 6).
2. **F-10 (P1)** : le shell Tauri (`--features app`, les nouveaux wrappers async, la CSP) n'a jamais été
   compilé ni lancé. La CI qui le prouverait (`app.yaml`) n'est pas suivie par git et n'a jamais tourné.
3. Les écarts de la SPEC 7ter (section 3) nécessitent une réponse du product owner avant que la réécriture puisse être déclarée
   à parité.

---

## 1. Statut des constats de REVIEW-1

| # | Gravité | Statut | Preuve (code, test, exécution) |
|---|---|---|---|
| F-01 | P0 | **corrigé** | `src/lib/server/config.ts:31-53` (`resolvePublicOrigin` : `PUBLIC_URL`, puis `ORIGIN`, sinon `ConfigError` hors développement), `services.ts:16`, `server/commands/auth.ts:49-51` (plus aucun `url.origin` ; `grep url.origin src/lib/server` ne trouve rien). `init` de `hooks.server.ts:20-27` effectue la vérification au démarrage. **Exécution :** `node build-web` sans `ORIGIN`/`PUBLIC_URL` (pas de `NODE_ENV`) sort avec le code 1 et `ConfigError: PUBLIC_URL (or ORIGIN) must be set...` ; un `ORIGIN` invalide sort avec le code 1. `request_password_reset` envoyé avec `Host: evil.example` et `X-Forwarded-Host: evil2.example` a produit un lien `https://conv.example.com/en/reset-password?token=...` (le `PUBLIC_URL` configuré). Tests : `config.test.ts` « fails in production when nothing is configured », « refuses invalid values ». Le tableau des variables d'environnement du README le marque **obligatoire**. |
| F-02 | P0 | **corrigé** | TS `system.ts:26-30` `targets: LOCAL_TARGETS` ; Rust `mod.rs:154` `reset_demo_data: Admin [Tauri, Demo]` + `has_command` (`mod.rs:76-84`). Tests : `review-1.test.ts` « is not registered on the web target », Rust `system.rs` `reset_demo_data_is_local_only`, contrat `system.json`, smoke « reset_demo_data {} -> 404 unknown_command » en admin. **Balayage à l'exécution :** 404 `unknown_command` en anonyme et en visiteur. |
| F-03 | P0 | **corrigé** | `src/lib/modal-stack.ts` (z-index `1055 + 10 n`, Échap et Tab ne vont qu'à la modale du dessus), `Modal.svelte` (balisage `.modal` de Bootstrap), `ConfirmModal.svelte` et `CalendarModal.svelte` l'utilisent tous les deux. Le test `ModalStacking.svelte.test.ts` affiche les vrais `CalendarModal` et `ConfirmModal` : « draws the confirmation above the calendar modal and the sticky navbar » (z > calendrier > 1020) et « closes only the topmost modal on Escape ». Les parcours de `CalendarPage.svelte:54-101` sont inchangés et désormais utilisables. |
| F-04 | P1 | **corrigé** | TS `scheduled-activities.ts:204-258`, Rust `scheduled_activities.rs:229+`, même règle que `list_time_slot_options` (`options.rs:177`). Tests : `review-1.test.ts` « F-04 » (7 cas), contrat `activities.json`. **Exécution :** `create_scheduled_activity` en visiteur sur le créneau fermé `cf377cb5` donne désormais 422 `event.error.cannot_submit_activity_to_slot` (REVIEW-1 : 200 et une fuite d'information). |
| F-05 | P1 | **partiellement corrigé** | `rate-limit.ts` + `+server.ts:70-98` : 5 par compte et IP, 25 par IP, fenêtres de 60 s, `Retry-After`. **Exécution :** le 6e `login` anonyme échoué donne 429 avec `retry-after: 60` ; un `X-Forwarded-For` falsifié est ignoré quand `ADDRESS_HEADER` n'est pas défini. **Mais** la limitation ne s'applique que si `!locals.user` (`+server.ts:72`), donc tout client connecté la contourne (N-01). |
| F-06 | P1 | **corrigé** | `+server.ts:59-63` convertit le 413 de l'adaptateur en `errors.payload_too_large` ; `api.ts:78-81` convertit tout 413 ; `start:web` de `package.json` définit `BODY_SIZE_LIMIT=8M` par défaut ; `config.ts:93-98` avertit au démarrage s'il n'est pas défini ; tableau des variables d'environnement du README. **Exécution :** un corps de 9 Mo répond 413 `{"error":{"code":"invalid_params","message":"errors.payload_too_large"}}`, avec `Content-Length` comme en chunked. Tests : `rate-limit.test.ts` (route) « answers 413... », `api-errors.test.ts`. |
| F-07 | P1 | **corrigé** | `SubmitActivityPage.svelte:81`, `RegisterAttendeePage.svelte:70` envoient `locale: $locale` ; les tests de composants font référence à F-07. |
| F-08 | P1 | **corrigé** (avec un écart consigné) | `i18n/locales.ts:14-32` `unlocalizedPageLocale` (`?lang=`, puis la locale de l'utilisateur sur le web), `admin/+layout.svelte:29-39`, `routes/+page.ts` (`/?lang=en` mène à `/en`). Test `i18n.test.ts` « unlocalizedPageLocale (BR-048, AUTH-012) ». Les pages publiques gardent la locale de leur URL (SPEC 7ter BR-048). |
| F-09 | P1 | **corrigé** (non exécuté) | `tauri.conf.json:26-49` : `default-src 'self'`, `script-src 'self'` (Tauri calcule le hachage du script d'amorçage en ligne de `build/index.html`), `style-src 'self' 'unsafe-inline'` avec `dangerousDisableAssetCspModification: ["style-src"]` (nécessaire, sinon les nonces injectés désactiveraient `'unsafe-inline'`), `img-src 'self' data:` (plans et les 23 URL `data:image/svg+xml` de Bootstrap), `connect-src ipc: http://ipc.localhost`. Les polices Font Awesome sont émises sous forme de fichiers (`font-src 'self'` suffit). Jamais exécuté dans une webview, et il n'y a pas de `devCsp` (N-07). |
| F-10 | P1 | **partiellement corrigé** | Les icônes sont désormais présentes (`src-tauri/icons/icon.icns`, `icon.ico`, jeux Android/iOS). La CI `.github/workflows/app.yaml` exécute `cargo clippy --features app` et `tauri build --debug` sur 3 OS. Le fichier n'est pas suivi (`git status` : `?? .github/workflows/app.yaml`) et n'a jamais tourné. En local, `cargo clippy --all-targets --features app -D warnings` sort toujours avec le code 101 (`gio-2.0.pc` manquant). Le shell Tauri, les nouveaux wrappers de macro et la CSP restent donc **non vérifiés**. |
| F-11 | P1 | **corrigé** | `tests/contract/scenarios/*.json` : 110 scénarios sur 68 commandes, exécutés par `tests/contract/contract.test.ts` (TS, les deux pilotes) et `src-tauri/tests/contract.rs` (Rust, « contract_scenarios ... ok »). `known-failures.json` est vide pour les deux backends. |
| F-12 | P1 | **corrigé** | `Modal.svelte` (`aria-labelledby`/`aria-describedby`, focus initial sur `[data-autofocus]`), `modal-stack.ts` (piège et restauration du focus). Test « focuses the dialog on open, traps Tab and restores the focus on close ». |
| F-13 | P2 | **corrigé** | `config.ts:68-70` (Secure d'après l'origine configurée), `hooks.server.ts:50-53` (Max-Age renouvelé lors du rafraîchissement glissant), `session.ts:24-25` (purge en masse à la connexion), `session.ts:127-128` (effacement avec attributs correspondants). |
| F-14 | P2 | **corrigé** | `password.ts:6-8` N=2^17 ; `auth.ts:128-134` re-hachage à la connexion ; test `auth-hardening.test.ts` « rehashes a password... ». Coût mémoire : N-05. |
| F-15 | P2 | **corrigé** | `auth.ts:40-41` : hachage factice aléatoire créé à la demande avec les paramètres actuels. |
| F-16 | P2 | **corrigé** | `auth.ts:104-111,218-228` : le mail est envoyé en arrière-plan ; test « does not wait for the mail transport ». L'insertion du jeton n'a toujours lieu que pour les comptes existants (quelques écritures SQLite, négligeables à côté de scrypt et SMTP). |
| F-17 | P2 | **corrigé** | `components/auth/url-token.ts` (jeton retiré de l'URL et placé dans `sessionStorage`), les 6 routes de vérification/réinitialisation, en-têtes dans `hooks.server.ts:34-38`, CSP avec nonce dans `vite.config.js:36-55`. **Exécution :** `/fr` renvoie `content-security-policy: ... script-src 'self' 'nonce-...'`, `referrer-policy: no-referrer`, `x-content-type-options: nosniff`, `x-frame-options: DENY` ; le HTML contient un seul script en ligne, qui porte le nonce. Les ressources statiques ne reçoivent pas les en-têtes (N-11). |
| F-18 | P2 | **corrigé** | `public.ts:329+`, `public.rs:427-436` ; tests `review-1.test.ts` « F-18 », contrat `public.json`. **Exécution :** `get_public_scheduled_activity` sur une programmation `pending_review` donne 404 `not_found` (anonyme et visiteur). |
| F-19 | P2 | **corrigé** (documenté) | SPEC 7ter BR-005, en attente de confirmation du product owner (section 3). |
| F-20 | P2 | **corrigé** | a : `calendar.ts:106` + test « does not turn unexpected errors into not_found ». b : `public.rs:367-386` branche désormais sur `ctx.mode.is_local()`. c : `js_trim` de `validation.rs:29-33` traite U+FEFF comme un espace (+ test). d : `public.ts` F-20d + `validation.test.ts`. e/f : `mod.rs:103-146`, wrappers async sur `spawn_blocking`, et la base est atteinte via `AppHandle`, donc aucun paramètre ne peut entrer en conflit avec `state`. Non compilé ici (F-10). |
| F-21 | P2 | **corrigé** | `api.ts:92-131` branche sur `__APP_TARGET__`. `build/` (tauri) ne contient ni `sql-wasm`, ni `initSqlJs`, ni données de fixtures (`grep` vide) ; 1,6 Mo contre 2,4 Mo pour `build-demo/`. |
| F-22 | P2 | **partiellement corrigé** (acceptable) | Les modales utilisent désormais `.modal` de Bootstrap ; `src/app.css` contient les quelques règles sans utilitaire. Il reste 10 `style=` en ligne (19 auparavant) : `VenueDetail.svelte:99`, `admin/+layout.svelte:138`, `EventCalendar.svelte:101`, `VenueMap.svelte:25` (`width: auto; height: auto` pourrait devenir `w-auto h-auto`), `EquipmentField.svelte:41,42,61`, `CrudTable.svelte:132`, `ImageField.svelte:67`, `CreatorsField.svelte:87`. Ce sont des tailles sans utilitaire Bootstrap ; aucune action requise au-delà de `VenueMap`. |
| F-23 | P2 | **corrigé** | `Breadcrumb.svelte:11` `$t('common.breadcrumb')` ; `api.ts:112,131` `errors.wrong_backend` ; `Toasts.svelte` conserve deux régions live permanentes (test `Toasts.svelte.test.ts`). |
| F-24 | P2 | **corrigé** | `components/crud/CrudEditPage.svelte` (129 lignes) ; les 17 pages new/edit totalisent 366 lignes (705 auparavant). Remarques : N-09. |
| F-25 | P2 | **corrigé** (documenté) | SPEC 7ter ADM-001 et ADM-023, en attente de confirmation du product owner. |
| F-26 | P2 | **corrigé** | `validation.ts:58-70` et `validation.rs` (dot-atom, libellés LDH, limites de longueur) ; `a"b@x.y` est refusé (tests des deux côtés). L'expression régulière n'a pas de retour arrière catastrophique (quantificateurs de libellé bornés, longueur vérifiée en premier). |
| F-27 | P2 | **corrigé** | En-tête de COMMANDS.md (légende des statuts), règle Secure et limitation de débit au §9, tableau des variables d'environnement et section « Where things are » du README ; plus aucune référence obsolète à `venues.sqljs.test.ts` ni à `load_demo_data`. |
| F-28 | P2 | **corrigé** | `EventPage.svelte:28-34,94-121` : tabindex itinérant, Flèches/Début/Fin, `aria-controls` ; mise en page consignée dans la SPEC 7ter PUB-004. |
| F-29 | P2 | **corrigé** | `validation.ts:84-160` et `validation.rs:126-160` : les octets magiques doivent correspondre au type MIME, les dimensions de l'en-tête priment sur celles du client ; tests dans `venues.test.ts`, `venues.rs:592`, contrat `venues.json`. |
| F-30 | P2 | **corrigé** | TS : les vérifications sont relancées dans `db.transaction` (`time-slots.ts:258-259`, `scheduled-activities.ts:251-256`) ; les transactions sont en `BEGIN IMMEDIATE` derrière le verrou du pilote (`driver.ts:96-109`). Rust revérifie dans la transaction (`scheduled_activities.rs:296-297`) derrière le mutex de connexion. Tests `review-1.test.ts` « F-30 » (appels concurrents). |

### 1.1 Balayage d'autorisation à l'exécution (web, serveur buildé)

`node build-web` avec les fixtures de démo et `RATE_LIMIT_MAX=0`. Les 74 commandes web enregistrées ont été appelées
en HTTP, en anonyme et en `visitor` (non-propriétaire), avec des ids de ressources que le visiteur ne possède pas
(lieu CPC, son étage/sa salle/son stand, évènement TDC 2025 appartenant à `ash`, créneau `cf377cb5`, activité Concert,
programmation `449c8f33`, utilisateur `admin`). Le script et la sortie brute sont dans le scratchpad du relecteur (non commités).

| Groupe | Anonyme | Visiteur (non-propriétaire) |
|---|---|---|
| 49 commandes `user` | 401 `unauthenticated` (toutes) | `get_*`, `update_*`, `copy_venue`, `create_floor/room/booth/event/time_slot*` sur un parent étranger, `accept/reject_scheduled_activity` : 403 `forbidden`. `get_calendar_data` sur un évènement étranger : 404 `not_found`. Les listes et options sont restreintes (0 ligne étrangère ; `list_time_slot_options` renvoie les 6 créneaux ouverts de l'évènement publié TDC, conformément à F-04). `create_scheduled_activity` sur un créneau fermé : 422 (F-04 corrigé). |
| 12 commandes `admin` | 401 (toutes) | 403 `forbidden` (toutes), sauf `reset_demo_data` |
| `reset_demo_data` | 404 `unknown_command` | 404 `unknown_command` (également 404 en `admin` dans `smoke:web`) |
| 13 commandes `public` | `get_public_scheduled_activity` sur une programmation non acceptée : 404. Les autres : 200 ou 422 sur des charges utiles vides. | idem |

Aucune différence avec la matrice attendue. La seule faille trouvée est N-01 (limitation de débit, pas autorisation).

---

## 2. Matrice de conformité (mise à jour)

Légende identique à REVIEW-1. **Δ** marque un changement de statut depuis REVIEW-1. La colonne tauri repose toujours sur la parité
des commandes Rust, désormais étayée par les scénarios de contrat partagés (F-11). Le shell Tauri lui-même n'est pas
vérifié (F-10).

### 2.1 Règles métier

| Id | web | tauri | demo | Δ / preuve |
|---|---|---|---|---|
| BR-001..004 | done | done | done | inchangé |
| BR-005 | deviates (7ter) | deviates | deviates | désormais consigné dans la SPEC 7ter (F-19) ; en attente du product owner |
| BR-006..016 | done | done | done | inchangé ; concurrence BR-008/BR-009 résolue (F-30) |
| BR-017 | done | done | done | Δ le chemin back-office l'applique aussi désormais (F-04) |
| BR-018..026 | done | done/n/a | done/n/a | inchangé |
| BR-027 | done | n/a | n/a | Δ partial → done (F-07) |
| BR-028, BR-029 | done | n/a | n/a | inchangé |
| BR-030 | done | n/a | n/a | Δ partial → done : locale envoyée (F-07), limitation en anonyme (F-05). Contournement une fois connecté : N-01. |
| BR-031..039 | done | done | done | inchangé ; branche de mode Rust de BR-036 corrigée (F-20b) |
| BR-040 | done | done | done | Δ partial → done : 413 géré et documenté (F-06), dimensions et octets magiques vérifiés côté serveur (F-29) |
| BR-041..047 | done | done/n/a | done/n/a | inchangé ; temps de réponse de BR-042 (F-16) et hachage factice (F-15) corrigés |
| BR-048 | done (7ter) | done | done | Δ partial → done : `?lang=` et locale de l'utilisateur sur les pages non localisées ; périmètre consigné dans 7ter |
| BR-049..052 | done | done | done | inchangé |
| BR-053 | done | n/a | n/a | Max-Age désormais renouvelé (F-13) |
| BR-054 | done | done | done | inchangé |
| BR-055 | done | done | done | Δ désormais strict (F-26) |

### 2.2 Pages publiques

| Id | web | tauri | demo | Δ / preuve |
|---|---|---|---|---|
| PUB-001, PUB-002 | done | done | done | `/?lang=` géré dans `routes/+page.ts` |
| PUB-003 | done | done | done | Δ partial → done (`?lang=`, F-08) |
| PUB-004 | deviates (7ter) | deviates | deviates | les onglets suivent désormais le motif ARIA (F-28) ; mise en page consignée dans 7ter |
| PUB-005 | done | done | done | inchangé |
| PUB-006 | done | done | done | programmations non acceptées masquées (F-18) |
| PUB-007 | done | done | done | inchangé |

### 2.3 Back-office

| Id | web | tauri | demo | Δ / preuve |
|---|---|---|---|---|
| ADM-001 | deviates (7ter) | deviates | deviates | schéma d'URL consigné dans 7ter |
| ADM-002..005 | done | done | done | inchangé |
| ADM-006 | done | done | done | Δ partial → done sur le web (F-06) |
| ADM-007..016a | done | done | done | les pages new/edit passent désormais par `CrudEditPage` (F-24), comportement inchangé |
| ADM-017 | done | done | done | Δ partial → done (F-03) |
| ADM-018 | done | done | done | inchangé |
| ADM-019 | done | done | done | Δ partial → done (F-03) |
| ADM-020..022 | done | n/a/done | n/a/done | inchangé |
| ADM-023 | deviates (7ter) | deviates | deviates | Δ partial → deviates : pas de suppression par lot, consigné dans 7ter |

### 2.4 Authentification

| Id | web | tauri | demo | Δ / preuve |
|---|---|---|---|---|
| AUTH-001..006 | done | n/a | n/a | connexion désormais limitée pour les clients anonymes (F-05, N-01) |
| AUTH-007 | done | n/a | n/a | origine du lien corrigée (F-01) |
| AUTH-008 | deviates (7ter) | n/a | n/a | consigné dans 7ter |
| AUTH-009, AUTH-010 | done | n/a | n/a | inchangé |
| AUTH-011 | deviates (7ter) | n/a | n/a | jeton déplacé dans `sessionStorage` (F-17), consigné dans 7ter |
| AUTH-012 | done | n/a | n/a | Δ missing → done (back-office ; le site public garde la locale de l'URL, 7ter BR-048) |
| AUTH-013 | n/a | done | done | inchangé |

Totaux (web) : 99 éléments : done 92 (BR-048 compte comme done, son périmètre étant consigné dans 7ter), deviates 6
(BR-005, PUB-004, ADM-001, ADM-023, AUTH-008, AUTH-011, tous dans la SPEC 7ter), n/a 1. REVIEW-1 : done 83,
partial 9, deviates 5, missing 1.

---

## 3. SPEC 7ter : points pour le product owner

| Élément | Ce que fait la réécriture | Recommandation |
|---|---|---|
| BR-005 slug lors d'un renommage | Le slug est créé une fois et conservé quand l'évènement est renommé, donc les liens publics et les favoris restent valides. L'existant le régénérait. | **Accepter.** Des URL stables sont préférables. Si les éditeurs ont besoin d'un nouveau slug, ajouter plus tard un champ slug explicite. |
| PUB-004 onglets de jours | La page d'évènement affiche un onglet par jour (onglets accessibles au clavier) au lieu d'une colonne par jour. Tous les jours restent dans la page. | **Accepter pour le mobile.** Éventuellement, afficher les colonnes de l'existant sur les écrans larges (`lg` et plus). C'est un choix d'UX, pas un problème de données. |
| ADM-001 URL d'administration | Les URL du back-office sont `/admin/...` sans `/{locale}`. La langue vient de `?lang=`, puis de la locale enregistrée de l'utilisateur, puis du menu de langue. | **Accepter.** Le back-office n'est pas indexé et la langue reste sélectionnable. Les anciens favoris `/{locale}/admin` ne fonctionnent plus ; une redirection pourra être ajoutée si les utilisateurs le demandent. |
| ADM-023 suppression par lot | Il n'y a pas de suppression multi-sélection ; la suppression est réservée à l'admin, un élément à la fois, avec confirmation. | **Accepter.** La suppression est rare, réservée à l'admin et refusée quand des enfants existent (OQ-016), donc la suppression par lot apporte peu de valeur et plus de risque. |
| AUTH-008 lien de vérification | Le lien confirme l'e-mail à lui seul, sans demander le mot de passe. L'utilisateur n'est pas connecté. | **Accepter.** Le jeton est aléatoire, à usage unique et valide 1 h, et il n'ouvre pas de session, donc il n'y a pas de risque de prise de contrôle de compte. |
| AUTH-011 jeton de réinitialisation | La page de réinitialisation retire le jeton de la barre d'adresse et le conserve dans le `sessionStorage` de l'onglet. L'existant le stockait dans la session serveur. | **Accepter.** Le jeton reste hors de l'historique et du Referer ; la CSP stricte limite le risque de XSS. |
| BR-048 `?lang=` | `?lang=` ne s'applique qu'aux pages sans locale dans leur URL (back-office, `/`) ; `/?lang=en` redirige vers `/en`. Les URL publiques localisées priment toujours. | **Accepter.** Les locales d'URL sont canoniques sur le site public, et `?lang=` continue de fonctionner là où l'existant l'utilisait. |

---

## 4. Nouveaux constats introduits par (ou trouvés pendant) la série de corrections

| # | Gravité | Constat | Preuve | Responsable | Correction attendue |
|---|---|---|---|---|---|
| N-01 | **P1** | **La limitation de débit est contournée par tout client connecté.** `throttled = !locals.user` (`src/routes/api/commands/[command]/+server.ts:72-80`). `login`, `register` et `request_password_reset` n'exigent pas l'anonymat, donc un attaquant connecté avec un compte qu'il a lui-même créé peut attaquer n'importe quel mot de passe par force brute et créer des comptes (e-mails de vérification vers des adresses arbitraires) sans limite. Le test `rate-limit.test.ts` (route) « throttles anonymous account-creating public forms, not logged-in users » ne couvre que l'exemption, et COMMANDS.md §9 documente des « appels anonymes ». | **Exécution** (serveur buildé, limites par défaut) : avec le cookie `visitor`, 30 appels `login` échoués pour `admin` ont tous répondu 422 (aucun 429). 8 appels `register` ont répondu 200 et 8 mails de vérification ont été journalisés. En anonyme, le 6e appel répond 429. | svelte-developer | Toujours limiter `login`, `register` et `request_password_reset`, quelle que soit la session (ou refuser `register`/`login` quand on est déjà connecté). Ne garder l'exemption pour les utilisateurs connectés que pour `submit_activity_to_slot` et `register_attendee`, qui utilisent l'utilisateur de la session et ne créent aucun compte. Ajouter un test du point d'accès avec un cookie de session. Mettre à jour COMMANDS.md §9. |
| N-02 | P2 | Les clés par IP utilisent l'adresse complète. Un client IPv6 possède généralement un /64 et peut faire tourner ses adresses pour obtenir un nouveau budget à chaque tentative. La table des fenêtres n'a pas de plafond strict : elle n'est purgée des fenêtres expirées qu'une fois qu'elle atteint 10 000 entrées (`rate-limit.ts:162-166,209-218`). | code | svelte-developer | Indexer les clients IPv6 par /64 ; plafonner la taille de la table (supprimer les fenêtres les plus anciennes). |
| N-03 | P2 | Pièges de déploiement liés à l'IP du client. (a) Derrière un reverse proxy sans `ADDRESS_HEADER`, tous les clients ont l'IP du proxy, donc 25 tentatives anonymes par minute sont partagées par tout le site (DoS de la connexion). (b) Avec `ADDRESS_HEADER` défini et l'en-tête absent, adapter-node lève une exception, et `clientAddress` se rabat sur un seul compartiment partagé `'unknown'` sans rien journaliser (`+server.ts:32-38`). La gestion de XFF est par ailleurs correcte : l'en-tête est ignoré sauf si `ADDRESS_HEADER` est défini, et `XFF_DEPTH=1` prend l'adresse la plus à droite (une valeur la plus à gauche falsifiée a quand même été limitée au 6e appel). | exécution (section 6) et code | svelte-developer | Journaliser un avertissement une fois lors du repli sur `'unknown'`. Ajouter au README un exemple de déploiement « derrière un proxy » (`ADDRESS_HEADER`, `XFF_DEPTH`, `PROTOCOL_HEADER`). |
| N-04 | P2 | `RATE_LIMIT_IP_MAX=0` bloque tout appel limité (`count > 0`), alors que `RATE_LIMIT_MAX=0` désactive le limiteur. La sémantique est incohérente et non documentée. | `rate-limit.ts:126-136,175,188` | svelte-developer | Traiter `0` comme « pas de limite par IP », ou le documenter. |
| N-05 | P2 | scrypt N=2^17, r=8 utilise 128 Mio par hachage. libuv exécute 4 hachages à la fois, donc des connexions ou inscriptions concurrentes (y compris d'utilisateurs inconnus, via le hachage factice) peuvent utiliser environ 512 Mio. Combiné à N-01, c'est un vecteur peu coûteux de pression sur la mémoire et le CPU. | `password.ts:8,19` | svelte-developer | Documenter les besoins en mémoire (README) et envisager de plafonner les hachages concurrents (petit sémaphore). Corriger N-01 réduit l'exposition. |
| N-06 | P2 | Revue du workflow CI (`.github/workflows/app.yaml`). **Correct :** `defaults.run.working-directory: app` ; `working-directory: .` uniquement sur l'étape apt ; `pnpm/action-setup@v4` (pnpm 12, correspondant au 12.21.0 local et au lockfile v9) avant `setup-node` avec `cache: pnpm` et `cache-dependency-path: app/pnpm-lock.yaml` ; Node 24 (correspondant au v24.18.0 local ; `node:sqlite` nécessite ≥ 22.5) ; `Swatinem/rust-cache` avec `workspaces: app/src-tauri` ; la liste WebKitGTK correspond aux prérequis Linux de Tauri v2 ; `clippy --features app` s'exécute après `build:tauri` (requis par `generate_context!`) ; chemin d'artefact `app/src-tauri/target/debug/bundle/`. **Problèmes :** (a) `actions/checkout@v4` et `actions/setup-node@v4` tournent sur le runtime d'actions Node 20 déprécié ; le dépôt voisin PoS utilise déjà `checkout@v7` et `setup-node@v6`. (b) Le fichier n'est pas suivi et n'a jamais tourné, donc rien de son contenu n'est prouvé. (c) `smoke:web` et `test:coverage` ne sont pas exécutés. (d) `patchelf` n'est pas installé ; le guide de pipeline GitHub de Tauri v2 l'installe pour les bundles Linux (risque non vérifié pour AppImage). (e) L'émulateur de shell Windows n'est défini que via des variables d'environnement (`pnpm_config_shell_emulator`, `npm_config_shell_emulator`). Les développeurs Windows lançant `pnpm build:*` en local échouent toujours ; `shellEmulator: true` dans `app/pnpm-workspace.yaml` couvrirait les deux cas. (f) Pas de `timeout-minutes` ; `push` et `pull_request` se déclenchent tous deux sur les branches de PR (doubles exécutions). | `app.yaml:33,60-69,92-104,117-131,157-158` | orchestrateur / rust-tauri-developer | Monter les versions majeures des actions, ajouter `smoke:web` à `checks`, ajouter `patchelf`, déplacer l'émulateur de shell dans `pnpm-workspace.yaml`, définir des délais d'expiration, puis **le commiter et l'exécuter une fois** (cela clôt F-10). |
| N-07 | P2 | Pas de `devCsp` dans `tauri.conf.json`. `pnpm tauri dev` charge le serveur de dev Vite (websocket HMR, scripts en ligne du mode dev) sous la CSP de production ; cela n'a pas été essayé. | `tauri.conf.json:25-50` | rust-tauri-developer | Lancer `pnpm tauri dev` une fois. Si le HMR casse, ajouter un `devCsp` avec `connect-src ws://localhost:1421`. |
| N-08 | P2 | `Modal.svelte:57` contient `onkeydown={() => {}}`, une opération vide pour faire taire le lint a11y (préférer un commentaire `svelte-ignore` avec une justification). `modal-stack.ts:70-78` attribue `level = stack.length - 1` à l'ouverture et ne le recalcule jamais. Si une modale inférieure se ferme alors qu'une supérieure reste ouverte, la modale suivante reçoit le même z-index que la supérieure. | code | svelte-developer | Utiliser un commentaire `svelte-ignore` ; calculer le z-index à partir de la position actuelle dans la pile (ou d'un compteur monotone). |
| N-09 | P2 | `CrudEditPage.svelte:59` : un seul `FormState` par instance de composant. Quand la route passe de `/x/A/edit` à `/x/B/edit` (même composant), les violations de A restent affichées sur B. `EntityLoader.svelte:24-39` continue d'afficher l'élément précédent pendant le chargement du suivant. `users/new` et `users/[id]/edit` typent la charge utile en `unknown` au lieu d'un `UserPayload`. | code | svelte-developer | Réinitialiser le formulaire dans le bloc à clé (le créer dans `{#key item.id}`) ; vider `item` quand l'id change ; typer la charge utile des utilisateurs. |
| N-10 | P2 | Lacunes de couverture (`pnpm test:coverage`) : backend de démo `backend/browser/index.ts` et `persistence.ts` à 0 %, `EventCalendar.svelte` à 0 %, composants de détail des programmations à 0 %, `display/image.ts` à 8 %, `server/services.ts` à 71 % (le chemin `onUserAutoCreated`), `mailer.ts` à 55 %. | journal de couverture | qa-tests-developer | Ajouter un test du backend de démo (fake-indexeddb est déjà une dépendance) et des tests de composants pour les fichiers à 0 %. |
| N-11 | P2 | Les en-têtes de sécurité ne sont ajoutés que dans `handle`. Les fichiers statiques servis par adapter-node (`/_app/immutable/*.js`, `/theme-init.js`) n'ont pas de `X-Content-Type-Options: nosniff` (observé avec `curl -D -`). L'impact est faible car les types MIME sont corrects. | exécution | svelte-developer | Documenter la définition des en-têtes sur le reverse proxy, ou accepter. |
| N-12 | P2 | `Cargo.toml` ne déclare pas de `rust-version` alors que la macro utilise `Option::is_none_or` (Rust 1.82+, `mod.rs:80`). | `src-tauri/Cargo.toml:7` | rust-tauri-developer | Ajouter `rust-version = "1.82"` (ou plus). |

Relus et jugés corrects, sans constat : `config.ts` (résolution de l'origine, repli en développement, garde au
démarrage limitée au serveur web en cours d'exécution) ; gestion du 413 dans `+server.ts` ; branches de cible de `api.ts` ; la
CSP de la cible web (nonce sur l'unique script en ligne, `theme-init.js` externe, `img-src data:`
pour les plans) ; Échap/Tab/restauration du focus de `modal-stack.ts` ; balisage de `ConfirmModal`/`CalendarModal` ; les 17
pages `CrudEditPage` (noms, routes, redirections y compris `?slot_id=` vers `/admin/calendar/{event}`,
toutes les clés `admin.<entity>.list_title/new_title/edit_title` existent en en et fr ; `en.json`/`fr.json` ont tous deux
379 clés) ; la macro Rust `commands!` (cibles de `has_command`, ordre des contrôles d'`execute`, wrappers async
sur `spawn_blocking`, `AppHandle` au lieu de `State`, `tauri::generate_handler!`). À noter : les wrappers Rust
transforment un argument JSON `null` explicite en argument absent (`Option<Value>`) ; les `Args` TS
traitent les deux de la même façon, il n'y a donc pas de différence de comportement.

---

## 5. Parité du contrat (delta)

| Vérification | Résultat |
|---|---|
| Noms | Registre TS : 74 (64 partagées + 10 réservées au web). `commands!` Rust : 64, les mêmes noms (diff scripté). COMMANDS.md liste les 74. |
| Contrôles d'accès | Identiques pour les 64 commandes partagées (diff scripté). |
| Cibles | `reset_demo_data` uniquement local des deux côtés (`system.ts:30`, `mod.rs:154`). |
| Divergences F-20 a–f | Toutes closes (section 1). |
| Scénarios partagés | 110 scénarios (`activities` 17, `calendar` 5, `events` 10, `layout` 12, `options` 8, `public` 18, `shapes` 2, `system` 9, `time-slots` 10, `venues` 19), aucun échec connu sur l'un ou l'autre backend. Non couvertes par les scénarios : les commandes d'authentification réservées au web (couvertes par `auth.test.ts`, `auth-flows.test.ts`, `auth-hardening.test.ts`). |

---

## 6. Journal de vérification

Exécuté par le relecteur le 2026-12-15 depuis `/home/pierstoval/work/Conventionist/app`, séquentiellement, personne
d'autre ne travaillant.

| Commande | Résultat |
|---|---|
| `pnpm check` | exit 0 : `807 FILES 0 ERRORS 0 WARNINGS 0 FILES_WITH_PROBLEMS` |
| `pnpm lint` | exit 0 : « All matched files use Prettier code style! » |
| `pnpm test` | exit 0 : `Test Files 71 passed (71)`, `Tests 908 passed (908)` (REVIEW-1 : 46 / 520) |
| `pnpm test:coverage` | exit 0 : instructions 89,19 % (5289/5930), branches 81,13 %, fonctions 89,76 %, lignes 89,16 % |
| `pnpm build:tauri` | exit 0, « Wrote site to build » |
| `pnpm build:demo` | exit 0, « Wrote site to build-demo » |
| `pnpm build:web` | exit 0, adapter-node, `build-web/` |
| `pnpm smoke:web` | exit 0 : « smoke-web: 34 checks passed » (pages, CSP et autres en-têtes, login/logout, `reset_demo_data` 404 en admin, statuts 401/403/415/400) |
| `cargo fmt --check` | exit 0 |
| `cargo clippy --all-targets -- -D warnings` | exit 0 |
| `cargo clippy --all-targets --features app -- -D warnings` | **exit 101** : `gio-2.0.pc` / `glib-2.0` introuvables (l'environnement n'a pas WebKitGTK). Le shell Tauri n'est pas vérifié. |
| `cargo test` | exit 0 : lib `61 passed`, `tests/contract.rs` `contract_scenarios ... ok`, 0 doc-tests |
| Analyse du bundle statique (`build/`, `build-demo/`) : `node:crypto`, `nodemailer`, `DUMMY_HASH`, `process.env` | aucune correspondance. `build/` ne contient ni `sql-wasm` ni `initSqlJs` (F-21). |
| Démarrage sans `ORIGIN`/`PUBLIC_URL`, sans `NODE_ENV` | exit 1, `ConfigError: PUBLIC_URL (or ORIGIN) must be set ...` |
| Démarrage avec `NODE_ENV=production ORIGIN=notaurl` | exit 1 |
| Démarrage avec seulement `PUBLIC_URL` | démarre ; avertit que `BODY_SIZE_LIMIT` n'est pas défini |
| Empoisonnement de Host : `request_password_reset` avec `Host: evil.example`, `X-Forwarded-Host: evil2.example` | le lien du mail utilise `https://conv.example.com` (`PUBLIC_URL`) |
| `login` anonyme ×7, même utilisateur | `422 ×5, 429, 429` ; `retry-after: 60` |
| `login` anonyme ×7 avec un `X-Forwarded-For` falsifié différent à chaque fois, `ADDRESS_HEADER` non défini | `422 ×5, 429, 429` (en-tête ignoré) |
| `ADDRESS_HEADER=x-forwarded-for XFF_DEPTH=1`, sans proxy, XFF falsifié variable | `422 ×7`. Attendu : l'opérateur a déclaré l'en-tête comme fiable, il ne doit donc être défini que derrière un proxy. |
| Idem, avec valeur la plus à gauche falsifiée + valeur la plus à droite constante (ajoutée par le proxy) | `422 ×5, 429, 429` (adresse la plus à droite utilisée) |
| Idem, sans aucun en-tête XFF | 422 ; l'IP du client se rabat sur le compartiment partagé `'unknown'` (N-03) |
| **`login` connecté (`visitor`) ×30 contre `admin`** | **`422 ×30`, jamais 429 (N-01)** |
| **`register` connecté ×8 avec des e-mails arbitraires** | **`200 ×8`, 8 mails de vérification envoyés (N-01)** |
| Corps de 9 Mo vers `update_venue`, `BODY_SIZE_LIMIT=8M`, avec et sans `Content-Length` | 413 `{"error":{"code":"invalid_params","message":"errors.payload_too_large"}}` |
| En-têtes de `/fr` | CSP avec `'nonce-…'`, `referrer-policy`, `nosniff`, `x-frame-options: DENY` ; l'unique `<script>` en ligne porte le nonce |
| En-têtes d'une ressource JS statique | pas de `nosniff` (N-11) |
| Balayage d'autorisation (section 1.1) | conforme aux attentes pour les 74 commandes |

---

## 7. Verdict et travail restant par priorité

### Prêt à remplacer l'application existante ?

| Cible | Verdict |
|---|---|
| **web** | **Pas encore, mais presque.** Fonctionnellement à parité (aucun élément de spec manquant ou partiel), tous les P0 de REVIEW-1 corrigés et confirmés à l'exécution. La mise en production nécessite la correction de N-01 (force brute de mot de passe par tout utilisateur inscrit), les réponses 7ter et une check-list de déploiement (`ORIGIN`/`PUBLIC_URL`, `BODY_SIZE_LIMIT=8M`, `ADDRESS_HEADER` derrière un proxy). |
| **demo** | **Prête**, sous réserve des réponses 7ter. Elle partage le backend TS avec le web (scénarios de contrat sur sql.js) et n'a pas de surface de sécurité côté serveur. Le backend navigateur de démo lui-même a 0 % de couverture de tests (N-10). |
| **tauri** | **Pas prête.** Le backend Rust est à parité (64 commandes, 110 scénarios partagés au vert), mais le shell desktop/mobile, les nouveaux wrappers async et la CSP n'ont jamais été compilés, empaquetés ni lancés (F-10). Il faut une exécution CI au vert sur les 3 OS et un test smoke manuel de l'application. |

### Actions restantes

| Prio | Élément | Responsable |
|---|---|---|
| P1 | N-01 / F-05 : limiter `login`, `register` et `request_password_reset` quelle que soit la session ; ajouter un test du point d'accès avec un cookie | svelte-developer |
| P1 | F-10 + N-06 : corriger le workflow (versions majeures des actions, `patchelf`, `smoke:web`), le commiter, obtenir une exécution au vert incluant `clippy --features app` et `tauri build --debug` sur 3 OS ; puis lancer l'application une fois (CSP, IPC, calendrier) | orchestrateur + rust-tauri-developer |
| P1 | SPEC 7ter : obtenir les réponses du product owner pour les 7 points (section 3) | orchestrateur |
| P2 | N-02, N-03, N-04, N-05 : durcissement du limiteur de débit et documentation de déploiement | svelte-developer |
| P2 | N-07 : essayer `pnpm tauri dev` sous la CSP, ajouter un `devCsp` si nécessaire | rust-tauri-developer |
| P2 | N-08, N-09 : calcul du niveau des modales, opération vide pour le lint, réinitialisation de l'état du formulaire dans `CrudEditPage`, charge utile des utilisateurs typée | svelte-developer |
| P2 | N-10 : tests pour le backend de démo, `EventCalendar`, détails des programmations | qa-tests-developer |
| P2 | N-11 (en-têtes sur les ressources statiques, ou documenter le proxy), N-12 (`rust-version`), reliquat de F-22 (`VenueMap` `w-auto h-auto`) | svelte-developer, rust-tauri-developer |
