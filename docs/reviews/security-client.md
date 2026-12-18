# Revue de sécurité indépendante du client web et de l'application Tauri

Revue faite sur l'arbre de travail de la branche `sveltekit-tauri`, sans navigateur, sans émulateur
et sans instance déployée. Aucun code applicatif n'a été modifié. L'API a sa propre revue
(`docs/reviews/security.md`).

Les preuves sont dans `frontend/src/lib/security-review/`, `frontend/src-tauri/src/tests/` et
`frontend/e2e/security-client.spec.ts`. Chaque test énonce le comportement attendu.

**État après correction.** Les quinze défauts et les quatre observations sont corrigés ; la partie 6
dit comment. Les parties 1 à 5 décrivent l'état **avant** correction.

**Bilan.** Aucun défaut critique ni élevé. 6 moyens, 9 faibles. Aucune exécution de script, aucun vol
de jeton de session et aucun mélange de sessions entre instances n'a été trouvé.

## 1. Défauts

« Test » : prouvé par un test qui échoue. « Test et lecture » : le test s'appuie en partie sur la
lecture d'un fichier source. « Lecture » : raisonnement sur le code, sans exécution.

### Moyens

#### CLI-02 — Un lien `mailto:` mal encodé casse la page qui l'affiche

- **Où** : `frontend/src/lib/session/sanitize.ts:73` (`decodeURIComponent` sans protection).
- **Scénario** : une personne propose une activité dont la description contient
  `<a href="mailto:%ZZ">`. `misleadingTarget` lève `URIError` pendant le rendu de `RichText`, et aucun
  `<svelte:boundary>` ne l'arrête. Sont touchées la fiche publique, la proposition à modérer et la
  liste des demandes de modification (`proposals/requests`) : un seul texte y bloque les autres.
- **Preuve** : test, sur `mailto:%ZZ` et sur `mailto:a%E9@x.example` (saisie de bonne foi en
  Latin-1). Côté serveur, l'assainisseur Symfony, configuré à l'identique dans un script, laisse
  passer ces liens ; l'envoi par l'API elle-même n'a pas été rejoué.
- **Correction** : protéger le décodage et, en cas d'échec, afficher l'adresse brute. Refuser aussi
  ces liens dans `safeHref`.

#### CLI-03 — Un paramètre de route peut changer l'opération d'API appelée

- **Où** : client généré (182 chemins construits sans `encodeURIComponent`), `frontend/orval.config.ts`,
  et l'absence de contrôle d'identifiant dans `frontend/src/params.ts`.
- **Scénario** : SvelteKit décode `/fr/account/activities/..%2Fvenues%2F42` en `../venues/42`. La
  requête part alors vers `/api/venues/42`, avec la session de la victime, en lecture comme en
  écriture. `?` et `#` encodés permettent aussi de couper la fin du chemin. Dans l'application,
  `new URL` normalise `..` avant le contrôle de la coquille Rust, qui ne voit rien.
- **Preuve** : test ; `deleteActivity('../venues/42')` vise `/api/venues/42`. **Aucun enchaînement
  complet et dommageable n'a été démontré** : la page doit d'abord afficher l'objet détourné, puis la
  victime doit cliquer et souvent confirmer. L'API garde ses contrôles de droits.
- **Correction** : encoder les paramètres dans le client généré (option `urlEncodeParameters` d'orval,
  à vérifier pour la version utilisée) et ajouter un contrôleur `uuid` aux routes `[id]`.

#### CLI-04 — Une déconnexion refusée par le serveur est présentée comme réussie

- **Où** : `frontend/src/lib/session/api-gateway.ts` (`logout`) et `session.svelte.ts`
  (`sendPendingLogout`).
- **Scénario** : sur un ordinateur partagé, `POST /api/auth/logout` répond 503, 429 ou 403. Le client
  généré ne lève pas d'erreur, le statut n'est pas lu et le drapeau de révocation différée est effacé.
  L'écran montre « déconnecté », mais le cookie reste valable : recharger la page rouvre la session.
- **Preuve** : test, pour les trois statuts. Site web seulement : l'application efface son jeton.
- **Correction** : ne tenir pour réussis que 2xx et 401 ; sinon garder le drapeau, réessayer et le dire.

#### CLI-05 — Le serveur web remplace la CSP des fichiers posée par l'API

- **Où** : `docker/php/Caddyfile:23-31`, contre `backend/src/State/Common/FileProvider.php:53`.
- **Scénario** : `-Server` et `-X-Powered-By` diffèrent tout le bloc `header` de Caddy. Au moment
  d'écrire la réponse, `Content-Security-Policy "frame-ancestors 'none'"` écrase
  `default-src 'none'; sandbox`. La protection exigée par SEC-10 n'existe donc pas en production.
  L'effet est limité par le réencodage des images et par `nosniff`.
- **Preuve** : test et lecture (le test lit le Caddyfile ; l'effet du différé vient du code source de
  Caddy, `modules/caddyhttp/headers`). Non observé sur une instance déployée.
- **Correction** : exclure les réponses de l'API qui portent déjà une CSP, ou poser celle du site
  seulement hors `/api`. Ajouter le contrôle d'un fichier à `docker/check-headers.sh`.

#### CLI-06 — Une lecture en cours est rangée dans le cache du compte suivant

- **Où** : `frontend/src/lib/api/http.ts` (`updateCache`).
- **Scénario** : la partition est choisie à l'arrivée de la réponse, pas au départ de la requête. Une
  lecture lancée par A, terminée après la connexion de B, est écrite dans la partition de B, qui la
  relira hors ligne. Il faut que B ait activé le cache (« appareil personnel » ou application). Par
  lecture seulement : un 401 tardif de A déconnecte B de la même façon.
- **Preuve** : test, avec un témoin sans changement de compte.
- **Correction** : figer partition et compte à l'envoi ; ne rien écrire et ignorer le 401 s'ils ont
  changé. Annuler les lectures en cours à la déconnexion.

#### CLI-12 — Un autre onglet garde l'ancien compte après un changement de compte

- **Où** : `frontend/src/lib/session/session.svelte.ts` ; aucun écouteur `storage` ni
  `BroadcastChannel` dans `frontend/src`.
- **Scénario** : deux onglets ouverts par A, avec cache actif. Dans le premier, A se déconnecte et B se
  connecte sans choisir « appareil personnel ». Le second affiche toujours A mais envoie le cookie de
  B : les données de B sont écrites sur le disque, dans la partition de A, sans son accord (SEC-15).
- **Preuve** : lecture. **Correction** : prévenir les autres onglets et y relire `/api/me`.

### Faibles

| Réf. | Défaut et scénario | Où | Preuve | Correction |
|---|---|---|---|---|
| CLI-01 | La garde de routes recopie le fragment dans `?returnTo=` : `/account/volunteering#token=…`, ouvert sans session, met le jeton dans l'historique et dans le référent des appels à l'API. **Latent** : la page lit ce fragment, mais aucun e-mail actuel ne produit ce lien. | `RouteGuard.svelte:39` | Test et lecture | Retirer `url.hash` |
| CLI-07 | Le jeton retiré de l'adresse y revient par le lien de langue : `history.replaceState` natif ne met pas à jour `page.url`. Il reste ensuite dans la barre d'adresse et l'historique. | `site/link.svelte.ts:36-40`, `i18n/index.ts:131-136` ; même motif dans les pages `invitation` et `volunteering` | Test et lecture | `goto(…, { shallow: true, replace: true })`, et ne pas garder `#token` dans `switchLocalePath` |
| CLI-08 | `safeReturnPath('/a/..//evil.example')` rend `//evil.example`. **Pas de redirection** : `goto` de SvelteKit 3.7 refuse une origine externe ; la personne reste bloquée sur la page de connexion. | `return-path.ts:32-40` | Test | Revalider le chemin normalisé |
| CLI-09 | Caractères bidirectionnels ou invisibles gardés dans le nom de fichier (`rapport<RLO>fdp.exe`) et U+061C dans le nom d'instance. Le nettoyage JavaScript retire déjà U+202A–202E et U+2066–2069, pas U+200B–200F ni U+061C. | `save.rs:34-50`, `instance_info.rs:36`, `api/files.ts` | Test Rust | Même liste d'exclusion partout |
| CLI-10 | L'avertissement de lien trompeur ignore un texte avec espace invisible ou un domaine accentué. | `sanitize.ts:63-82` | Test | Retirer les invisibles, accepter Unicode |
| CLI-11 | Script anti-encadrement absent, exigé par SEC-27 pour la variante à origines séparées. Le déploiement fourni est protégé par ses en-têtes. | `src/app.html` | Test et lecture | Ajouter le script |
| CLI-13 | Données laissées à la personne suivante : brouillon de proposition (`localStorage`, 7 jours), jeton d'invitation (`sessionStorage`), noms des évènements gérés (mémoire, jusqu'au rechargement). L'invitation reste liée à l'adresse du destinataire. | `activities/draft.ts`, `account/invitation-memo.ts`, `manage-context.svelte.ts` | Lecture | Les effacer à la déconnexion et au changement de compte |
| CLI-14 | `login` ne porte pas l'identifiant de l'instance affichée, contrairement à `api_request` : si l'instance active change entre-temps, les identifiants partent vers une autre. | `tauri-transport.ts:102`, `app.rs:88`, `shell.rs` (`login`) | Lecture | Passer `instanceId` et refuser l'écart |
| CLI-15 | Si l'Android Keystore est défaillant, le jeton est gardé en clair dans `no_backup/` sans que la personne le sache. SEC-11 admet ce minimum. | `keyring_store.rs:93-104` | Lecture | Le signaler dans l'interface |

## 2. Observations

- L'échéance connue d'une session n'est contrôlée qu'au démarrage hors ligne : une application laissée
  ouverte hors ligne continue d'afficher les données après cette échéance.
- La protection contre les sauvegardes Android dépend de `scripts/android-post-init.mjs`, lancé à la
  main. Le projet `gen/android` présent est conforme : sauvegarde et trafic en clair désactivés en
  version publiée, `FileProvider` non exporté. Son `file_paths.xml` reste très large (modèle Tauri).
- La CI lance `composer audit` et `pnpm audit`, mais aucun audit des dépendances Rust.
- `eslint.config.js` interdit `{@html}` hors de `RichText`, mais pas `innerHTML`.

## 3. Attaques tentées sans succès

Par lecture, sauf mention contraire.

- HTML injecté : `{@html}` n'existe que dans `RichText`, dont l'arbre est reconstruit par liste blanche.
- Éditeur de texte : collage en texte seul, valeur assainie, adresse de lien échappée.
- `returnTo` : `//hôte`, `/\hôte`, schémas et encodages multiples refusés (tests existants verts).
- Service worker : `/api/` n'est jamais intercepté.
- Écriture hors ligne : refusée avant l'appel au transport.
- Garde de routes : contenu non rendu sans session ; `QueryView` masque les données après une erreur.
- Jeton de session : cookie `HttpOnly` sur le web ; dans l'application, jamais rendu à la vue.
- CSRF : `X-Conventionist-Client` et type JSON posés sur chaque écriture.
- `api_request` : `..`, `%2e`, `%2f`, `%5c`, `//`, `?`, `#` et redirections externes refusés par la
  coquille ; en-têtes limités à une liste (tests Rust existants verts). Voir toutefois CLI-03.
- `/api/auth/login` avec suffixe de format : la route n'existe pas, le jeton ne peut pas revenir ainsi.
- `save_file` : chemins et fichiers cachés neutralisés (tests existants verts).
- Ouverture de liens : `intent:`, `file:`, `content:`, `javascript:` et `data:` refusés (tests verts).
- Pages personnalisées : dossier `(custom)/` vide, et exclu de la construction de l'application.
- Simulations MSW : aucune trace dans `frontend/build`.

## 4. Non vérifié

- Tout comportement réel dans un navigateur ou sur Android et iOS : affichage, historique, CSP
  appliquée, purge d'IndexedDB, Keystore.
- Les en-têtes d'une instance déployée.
- Les vulnérabilités connues des dépendances Rust : `cargo audit` n'est pas installé.
- La signature de l'application publiée : aucune configuration dans le dépôt.

## 5. Commandes

| Commande | Résultat |
|---|---|
| `make test-frontend-node AGENT=seccli` | Échec attendu : 16 échecs, 312 réussites. Tous les échecs sont dans `security-review/` |
| `make test-tauri AGENT=seccli` | Échec attendu : 2 échecs (`tests::review`), 62 réussites ; formatage et clippy sans erreur |
| `pnpm check` | 0 erreur, 0 avertissement |
| `pnpm audit` | 1 modérée : `esbuild` ≤ 0.24.2 par `svelte-i18n` (GHSA-67mh-4wv8-2f99), serveur de développement seulement |
| `cargo audit` | Non lancé : absent de la machine |

## 6. État après correction

| Réf. | Ce qui a changé | Preuve |
|---|---|---|
| CLI-01, CLI-07 | `withoutToken` (`site/link-token.ts`) vide tout fragment portant un jeton avant de le recopier, dans `loginPath` et dans `switchLocalePath`. Une ancre ordinaire reste. | Tests Node |
| CLI-02 | Décodage protégé ; `safeHref` refuse un `mailto:` mal encodé : le texte reste, sans lien. | Tests Node |
| CLI-03 | Paramètres encodés par orval (`urlEncodeParameters`) et dans les chemins écrits à la main ; `http()` refuse tout segment `.` ou `..` ; la mise en page `[locale]` rend 404 si un paramètre n'est pas un UUID. | Tests Node |
| CLI-04 | Seuls 2xx et 401 ferment la session. Sinon la révocation reste due, est réessayée (10 s à 5 min, retour du réseau, rechargement) et une bannière le dit, avec un bouton. Même règle dans l'application, par sa file native. | Tests Node, Rust et e2e (Chromium) |
| CLI-05 | `?Content-Security-Policy` : le serveur ne pose la sienne que si la réponse n'en a pas. `check-headers.sh` contrôle un fichier public. | FrankenPHP réel, avec une API factice |
| CLI-06 | Compte et partition figés à l'envoi, revérifiés dans la transaction d'écriture ; un 401 tardif de l'ancien compte est ignoré. | Tests Node |
| CLI-08 | Le chemin normalisé est revérifié. | Tests Node |
| CLI-09 | Une seule liste de caractères invisibles, la même en Rust et en JavaScript. | Tests Node et Rust |
| CLI-10 | Texte normalisé (NFKC), sans invisibles, examiné mot par mot ; domaines accentués comparés en punycode. | Tests Node |
| CLI-11 | `static/anti-frame.js`, chargé avant tout le reste, masque et arrête la page dans un cadre. | Tests Node et e2e (Chromium) |
| CLI-12 | Une marque aléatoire partagée (`api/identity.ts`) signale tout changement de session. Avant chaque requête de compte, un onglet en retard relit `/api/me`, puis se recharge ; si une saisie est en cours, il la garde, n'envoie plus rien et le dit. | Tests Node et e2e (Chromium) |
| CLI-13 | `personal-state.ts` efface brouillon, invitation, évènements gérés, document à partager et demande de mot de passe. Un visiteur qui se connecte garde les siens. | Tests Node |
| CLI-14 | `login` exige l'instance affichée ; tout écart est refusé avant l'envoi. | Tests Node et Rust |
| CLI-15 | Avertissement en français et en anglais sur l'écran des instances. | Vérification des types ; affichage non vu |
| Échéance | Contrôlée par minuterie et au retour sur la page. En ligne, le serveur tranche ; hors ligne, les données ne sont plus montrées. | Tests Node |
| `innerHTML` | Interdit par ESLint dans `src/`, comme ses équivalents. | Test Node |
| Audit Rust | `cargo audit` en CI. Aucune faille ; trois crates non maintenues signalées. | Commande lancée |
| Sauvegardes Android | `build.rs` refuse une construction publiée non protégée. | Test Rust ; construction réelle d'une copie altérée |

**Risques restants.**

- Un brouillon de proposition écrit par une personne connectée sur un appareil non personnel, dont la
  session expire navigateur fermé, reste lisible jusqu'à 7 jours : rien ne le distingue de celui
  d'un visiteur.
- La marque passe par `localStorage` : si le navigateur le refuse, les onglets ne se préviennent plus.
- Le contrôle Android lit le manifeste du projet, pas le manifeste fusionné de l'APK.
