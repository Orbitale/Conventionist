# Conventionist — coquille Tauri 2 (`frontend/src-tauri`)

Coquille **minimale** de l'application mobile et de bureau (ARCHITECTURE §4.5) : la même
construction statique que le site, plus cinq services natifs. Aucune logique métier, aucune base
de données : toute donnée vit sur une instance serveur.

1. **Registre des instances** — URL de base normalisée, nom, logo, versions (FS MOB-02, MOB-03).
2. **Jeton de session par instance** — côté natif, jamais rendu au JavaScript (SEC-11, SEC-20 b).
3. **Requêtes HTTP** — `api_request`, vers l'instance active uniquement (SEC-20 b).
4. **Fichiers** — `save_file` (enregistrer) et `share_file` (feuille de partage d'Android) (FS MOB-05).
5. **Appareil** — liens externes confiés au navigateur, impression, couleur des barres du système.

```
src/base_url.rs       normalisation de l'URL de base, origine, URL des requêtes       (SEC-20 b, f)
src/instance_info.rs  lecture de GET /api/instance, données inertes                    (SEC-20 c)
src/version.rs        compatibilité application ↔ instance                             (MOB-04)
src/registry.rs       instances.json (aucun jeton), écriture atomique
src/token_store.rs    Secret, stockages (fichier privé, mémoire), coffre par origine   (SEC-11)
src/keyring_store.rs  trousseau du système, Android Keystore (fonctionnalité `app`)
src/auth_contract.rs  contrat de connexion / déconnexion — seul module lié au chantier C1
src/http.rs           client reqwest + rustls, redirections, délais, corps
src/shell.rs          les services, sans Tauri (testés par `cargo test`)
src/save.rs           partie pure de save_file
src/navigation.rs     où mène un lien : application, navigateur, ou refus              (SEC-20 d)
src/device.rs         liens externes, partage, impression, barres (fonctionnalité `app`)
src/app.rs            commandes Tauri, modules dialog, fs et opener (fonctionnalité `app`)
src/tests/            tests du cœur, dont un serveur HTTP local
android/              sources Kotlin copiées dans le projet généré (écran, partage, impression)
capabilities/main.json  les commandes, fenêtre locale seulement
scripts/              prepare-dist.mjs, android-post-init.mjs
```

Le cœur ne dépend pas de Tauri : `cargo test` et `cargo clippy` tournent sans WebKitGTK. La
fonctionnalité Cargo **`app`** ajoute la vue web, les commandes et le trousseau ; `tauri.conf.json`
l'active (`build.features`).

## Contrat des commandes

Côté TypeScript : `src/lib/api/tauri-transport.ts` (requêtes, connexion, déconnexion) et
`src/lib/instances/native.ts` (tout le reste). Aucun autre module n'appelle `invoke`.

Appel : `invoke('<commande>', { …paramètres en camelCase })` de `@tauri-apps/api/core`. Tous les
objets rendus sont en **camelCase**. Une commande rejetée lève un objet `ShellError`. **Aucune
commande ne rend un jeton**, sous aucune forme.

| Commande | Paramètres | Résultat |
|---|---|---|
| `probe_instance` | `url: string` | `InstanceProbe` — lit l'instance, n'enregistre rien |
| `add_instance` | `url: string` | `InstanceView` — relit l'instance puis l'enregistre |
| `list_instances` | — | `InstancesState` |
| `select_instance` | `instanceId: string` | `InstancesState` |
| `rename_instance` | `instanceId: string`, `name: string` (vide = nom de l'instance) | `InstanceView` |
| `refresh_instance` | `instanceId?: string` (défaut : active) | `InstanceView` — relit nom, logo, versions |
| `remove_instance` | `instanceId: string` | `InstancesState` — purge le jeton de l'instance |
| `login` | `credentials: { email, password, totpCode? }`, `instanceId: string` (instance affichée) | `LoginResponse` ; `instance_changed` si absent ou différent de l'active |
| `logout` | `instanceId?: string` (défaut : active) | `LogoutOutcome` — purge locale immédiate |
| `session_state` | — | `SessionState` |
| `flush_pending_revocations` | — | `RevocationReport` |
| `api_request` | `method`, `path`, `query?`, `body?`, `headers?`, `timeoutMs?`, `instanceId?` | `ApiResponse` |
| `save_file` | `fileName: string`, `mimeType?: string`, `dataBase64: string` | `{ saved: boolean }` |
| `share_file` | comme `save_file` | — ; Android seulement (`internal` ailleurs) |
| `print_page` | `title: string` | — |
| `set_bars` | `dark: boolean` | — ; sans effet hors d'Android |
| `instance_logo` | `instanceId: string` | `InlineImage \| null` — sans jeton, 2 Mo au plus |

```ts
type Compatibility = 'compatible' | 'client_too_old' | 'instance_too_old';

interface InstanceInfo {
	name: string; // texte inerte, 100 caractères au plus
	apiVersion: string;
	minClientVersion: string;
	locales: string[];
	demo: boolean;
	logoPath: string | null; // chemin sous /api/, à lire par api_request (réponse binaire)
	registrationOpen: boolean | null;
}

interface InstanceProbe {
	baseUrl: string; // normalisée, ex. "https://asso.example:443/conv"
	origin: string; // "https://asso.example:443"
	host: string; // à afficher : "asso.example" (ou "asso.example:8443")
	info: InstanceInfo;
	compatibility: Compatibility;
	registeredId: string | null; // instance de même origine déjà enregistrée
	logo: InlineImage | null;
}

interface InlineImage {
	mimeType: string; // png, jpeg, webp, gif ou svg : à afficher par <img>, jamais en ligne
	base64: string;
}

interface InstanceView {
	id: string; // UUID local à l'appareil
	name: string; // nom à afficher (label, sinon instanceName) — TEXTE, jamais {@html}
	instanceName: string; // nom annoncé par l'instance
	label: string | null; // nom choisi par l'utilisateur
	baseUrl: string;
	origin: string; // clé de partition du cache hors ligne (SEC-15)
	host: string; // à afficher en permanence à côté du nom (SEC-20 c)
	logoPath: string | null;
	apiVersion: string;
	minClientVersion: string;
	locales: string[];
	demo: boolean;
	registrationOpen: boolean | null;
	compatibility: Compatibility; // recalculée à chaque lecture avec la version de l'application
	active: boolean;
	loggedIn: boolean;
	createdAt: number; // secondes Unix
	refreshedAt: number; // dernière lecture réussie de /api/instance
}

interface InstancesState {
	activeId: string | null; // null : écran de choix d'instance (MOB-02)
	instances: InstanceView[]; // dans l'ordre d'ajout
	clientVersion: string;
}

interface SessionState {
	instanceId: string | null;
	origin: string | null;
	loggedIn: boolean;
	storage: 'keyring' | 'private_file' | 'memory';
	persistent: boolean; // false : la session ne survit pas à la fermeture (storage = memory)
	pendingRevocations: number;
}

type ApiBody =
	| { kind: 'json'; value: unknown } // envoyé en application/json
	| { kind: 'multipart'; parts: ApiPart[] }; // envoi de fichier
type ApiPart =
	| { name: string; value: string }
	| { name: string; dataBase64: string; fileName?: string; contentType?: string };

interface ApiResponse {
	status: number; // tout statut HTTP, 4xx et 5xx compris
	headers: Record<string, string>; // noms en minuscules, liste fermée (ci-dessous)
	body: { kind: 'empty' } | { kind: 'json'; value: unknown } | { kind: 'binary'; base64: string };
	sessionEnded: boolean; // 401 reçu avec le jeton : jeton purgé → purger la partition de cache
}

interface LoginResponse {
	loggedIn: boolean; // un jeton a été délivré et rangé côté natif
	response: ApiResponse; // réponse de l'instance SANS le jeton (erreurs, étape TOTP, 429…)
}
interface LogoutOutcome {
	wasLoggedIn: boolean;
	pendingRevocations: number;
}
interface RevocationReport {
	revoked: number;
	pending: number;
}

interface ShellError {
	code: string; // ci-dessous
	message: string; // diagnostic en anglais, à ne pas afficher : traduire à partir de `code`
	details?: unknown;
}
```

### `api_request`

- `method` : `GET`, `HEAD`, `POST`, `PUT`, `DELETE` (pas de `PATCH` dans l'API).
- `path` : chemin absolu **sous `/api/`**, relatif à l'URL de base de l'instance active, sans
  requête ni fragment : `/api/events/…`. Refusés (`foreign_origin`) : URL complète, `//hôte`, `\`,
  segments `.` et `..` (même encodés `%2e`), `%2f`, `%5c`, `?`, `#`, espaces, caractères de contrôle.
- `query` : `[clé, valeur][]` (clés répétées admises), encodé côté natif.
- `body` : absent pour `GET` / `HEAD` (`invalid_params` sinon).
- `headers` : seulement `Accept`, `Accept-Language`, `If-Match`, `If-None-Match`,
  `If-Modified-Since` (tout autre nom : `invalid_params`). `Accept` vaut par défaut
  `application/ld+json, application/problem+json, application/json;q=0.9, */*;q=0.5`.
- Ajoutés côté natif, jamais à la main de la vue : `Authorization: Bearer <jeton de l'instance
  active>` s'il y en a un, `X-Conventionist-Client: app`, `User-Agent: Conventionist-App/<version>`.
  Ni cookie, ni `Origin`, ni `Referer`.
- En-têtes de réponse transmis : `content-type`, `content-disposition`, `content-language`,
  `x-offline-cache`, `retry-after`, `etag`, `last-modified`, `cache-control`, `link`.
- Corps : `json` si le type est `application/json` ou `…+json` **et** lisible ; sinon `binary`
  (PDF, PNG, CSV, HTML d'erreur…) ; `empty` si vide. Plafond : 50 Mo (`too_large`).
- `instanceId` : instance affichée par la vue ; si elle n'est plus l'active → `instance_changed`.
- Délais : pas d'en-tête de réponse sous `timeoutMs` (défaut **8 s**, 60 s pour un envoi
  `multipart` ; borné entre 1 et 180 s) → `timeout` ;
  8 s sans octet pendant la lecture du corps, 120 s au total.
- **Réponse HTTP ≠ erreur réseau** : toute réponse, quel que soit son statut, résout la promesse ;
  la promesse n'est rejetée que s'il n'y a pas de réponse exploitable (`network`, `timeout`,
  `foreign_redirect`, `too_large`) ou si la requête est refusée avant l'envoi.
- Redirections : suivies seulement vers la **même origine** (5 au plus ; au-delà, la réponse 3xx
  est rendue telle quelle) ; vers une autre origine → `foreign_redirect`, rien n'est envoyé.
- `/api/auth/login` et `/api/auth/logout` (et leurs sous-chemins, formes encodées comprises) sont réservés
  aux commandes `login` et `logout` → `reserved_path`.
- Instance incompatible (`compatibility ≠ compatible`) : toute méthode autre que `GET` / `HEAD`, et
  `login`, sont refusées avant l'envoi → `incompatible_instance` (MOB-04). Les lectures et `logout`
  restent possibles.
- **Hors ligne** : la coquille ne décide pas de l'état `online` ; c'est la couche réseau TS qui
  rejette les écritures (`OfflineError`, HL-04) sans appeler le transport.

### Session

- `login` appelle l'API de connexion de l'instance **active**, range le jeton côté natif et rend la
  réponse sans lui, si `instanceId` est bien cette instance : un mot de passe ne part jamais vers une
  autre que celle du formulaire (il reste `expiresAt` et `userId`, utiles à la partition du cache). Une session déjà ouverte sur la même instance est remplacée (l'ancienne est
  révoquée).
- `logout` purge **immédiatement** le jeton local, même hors ligne, et met la révocation en file.
  La file est envoyée en arrière-plan : au démarrage, après `logout`, `login`, `remove_instance`,
  et après toute réponse à `api_request`. `flush_pending_revocations` la déclenche à la demande —
  à appeler au retour du réseau ; elle attend un envoi déjà en cours, son bilan est donc à jour.
  `session_state().revocationPending` dit si la session de l'instance active reste ouverte sur son
  serveur : la vue l'annonce et réessaie. **La purge du cache hors ligne reste à la charge de la vue**
  (SEC-15) : sur `logout`, sur `sessionEnded`, au changement de compte.
- `sessionEnded: true` : l'instance a répondu 401 à une requête portant le jeton ; il est purgé —
  sauf si le code dit que ce sont les identifiants saisis qui sont faux (`invalid_credentials`,
  `totp_required`, `invalid_totp`, lors d'une ré-authentification).

### `save_file`

Ouvre la boîte de dialogue d'enregistrement du système avec `fileName` proposé (assaini : ni
chemin, ni caractère réservé, ni fichier caché), puis écrit le contenu depuis Rust. `saved: false`
si l'utilisateur annule. Plafond : 25 Mo. La vue ne reçoit ni chemin ni accès au système de
fichiers. À brancher sur le point d'extension `saveFile` de `src/lib/api/`.

### Codes d'erreur

| `code` | Sens |
|---|---|
| `invalid_params` | paramètre invalide (méthode, en-tête, corps, base64, nom trop long…) |
| `invalid_url` | l'URL saisie n'est pas une URL de base acceptable (identifiants, fragment, requête, schéma…) |
| `insecure_url` | `http` refusé (`https` obligatoire) |
| `network` | pas de réponse : DNS, connexion, TLS |
| `timeout` | pas de réponse dans le délai |
| `not_an_instance` | l'URL répond, mais pas comme `GET /api/instance` d'une instance (`details.status`) |
| `client_too_old` / `instance_too_old` | incompatibilité à l'ajout (`details` : `clientVersion`, `apiVersion`, `minClientVersion`) |
| `duplicate_instance` | origine déjà enregistrée (`details.instanceId`) |
| `not_found` | instance inconnue |
| `no_active_instance` | aucune instance active |
| `instance_changed` | l'instance active n'est plus celle de `instanceId` |
| `foreign_origin` | la requête sortirait de l'instance active |
| `foreign_redirect` | l'instance redirigeait vers une autre origine |
| `reserved_path` | chemin réservé à `login` / `logout` |
| `incompatible_instance` | écriture refusée : instance incompatible (`details.compatibility`) |
| `too_large` | réponse ou fichier trop volumineux |
| `storage` | registre, trousseau ou fichier local défaillant (détail dans le journal natif) |
| `internal` | dont : réponse retenue parce qu'elle contenait le jeton |

## Instances (SEC-20)

- **Normalisation** (`BaseUrl::parse`) : schéma en minuscules, hôte en punycode, port explicite,
  chemin de base conservé sans `/` final ; refus des identifiants, de la requête, du fragment, de
  `\`, des espaces et caractères de contrôle, de `//hôte`. Sans schéma, `https://` est supposé.
- **`https` obligatoire.** `http` n'est admis que dans une **construction de débogage**, pour
  `localhost`, les adresses de bouclage et les adresses privées (dont `10.0.2.2`). En production,
  la variante `SchemePolicy::AllowLocalHttp` n'est pas compilée, et le client refuse tout `http`
  (`https_only`). Au démarrage, le registre est renormalisé avec la politique de la construction :
  une instance `http` enregistrée en débogage disparaît en production.
- **Une instance par origine exacte** (schéma + hôte + port). Deux chemins de base sur la même
  origine sont un doublon : c'est ce qui rend le cloisonnement du jeton et du cache sans ambiguïté.
- **`GET {base}/api/instance` est lu avant tout enregistrement**, sans jeton. Tout ce qu'annonce
  l'instance est une donnée inerte : nom borné à 100 caractères, sans caractère de contrôle ni de
  mise en forme bidirectionnelle ; langues filtrées ; logo retenu seulement s'il est servi par
  l'instance elle-même sous `/api/` (sinon `logoPath: null`). Le nom n'est **pas** débarrassé de
  son éventuel balisage : c'est du texte, à afficher comme tel.
- **Compatibilité (MOB-04)** : version de l'application (celle de `frontend/package.json`) ≥
  `minClientVersion` de l'instance, et version de l'API ≥ `MIN_API_VERSION` (`src/version.rs`).
- Retirer l'instance active ne bascule sur aucune autre : `activeId` vaut `null`.
- Le registre de l'ancienne application (qui contenait des jetons en clair) est supprimé au
  premier lancement.

## Stockage du jeton par plateforme (SEC-11) — décisions du prototype

Dans tous les cas : le jeton n'est jamais dans `instances.json`, jamais dans le stockage de la vue
web, jamais dans une valeur de retour, une erreur ou un journal (`Secret` n'est ni `Serialize` ni
`Display`, son `Debug` est masqué ; des tests le vérifient sur les types et sur les sorties).

| Plateforme | Stockage | État |
|---|---|---|
| Linux, BSD | Secret Service (GNOME Keyring, KWallet…) par D-Bus, en Rust pur (`zbus`) | construit ; **écriture dans un vrai trousseau non exercée** (pour ne pas toucher à celui du poste) ; repli vérifié à l'exécution |
| macOS | trousseau (`apple-native-keyring-store`) | écrit, **non compilé** sur cette machine |
| Windows | gestionnaire d'identifiants (`windows-native-keyring-store`) | écrit, **non compilé** sur cette machine |
| Ordinateur sans trousseau joignable | mémoire du processus : rien sur le disque, session perdue à la fermeture (`persistent: false`) | vérifié à l'exécution |
| **Android** | préférences privées, chiffrées par une clé de l'**Android Keystore** (`android-native-keyring-store`) ; repli : `no_backup/session-tokens.json` (mode 0600) si le Keystore ne répond pas | vérifié sur émulateur (`make test-android`) |
| iOS (R2) | provisoire : fichier du répertoire privé — **non conforme**, à remplacer par le trousseau | non construit |

### Android : ce qui a été retenu, et pourquoi

Le jeton est rangé par `android-native-keyring-store` (même interface `keyring-core` que le trousseau
du bureau, même éditeur) : une clé créée dans l'Android Keystore, que le système ne laisse pas sortir,
chiffre des préférences privées. `scripts/android-post-init.mjs` désactive toute sauvegarde dans le
manifeste (`allowBackup="false"`, tous les domaines exclus), ce qui protège aussi le cache hors ligne
de la vue web. Comme `gen/android` n'est pas versionné, `build.rs` le vérifie (`android_backup.rs`) :
une construction publiée échoue sans cette protection, une construction de débogage avertit. Si le
Keystore ne répond pas (`storage: "private_file"`), l'écran des instances prévient la personne. Le jeton de l'ancien fichier `no_backup/session-tokens.json` est supprimé dès que le
Keystore répond.

Ce que cela garantit : aucune autre application n'y accède (bac à sable par UID) ; une copie des
fichiers de l'application (image de stockage, sauvegarde) ne livre pas le jeton sans l'appareil.

Ce que cela **ne** garantit **pas** :

- sur un appareil **rooté** et allumé, qui contrôle le processus de l'application peut lui faire
  déchiffrer le jeton ;
- pas de verrou biométrique ni de code propre à l'application ;
- si le Keystore de l'appareil est défaillant, le repli est un fichier privé **non chiffré** par le
  Keystore (minimum de SEC-11), exclu des sauvegardes ; un message le dit dans le journal natif.

### Révocation différée : une conséquence à connaître

« Purge locale immédiate, révocation différée » (HL-04) impose de garder de quoi révoquer : le
jeton purgé reste dans le même stockage natif, dans une file à part, **jusqu'à ce que son instance
confirme la révocation** (2xx ou 401), au plus 180 jours, 8 entrées au plus. Il n'authentifie plus
aucune requête et n'est envoyé qu'à l'instance qui l'a émis. Voir « Demandes au coordinateur ».

## Vue web : CSP et capacités (SEC-20 d)

- CSP (`tauri.conf.json`) : `script-src 'self'` — pas d'`eval`, pas de script injecté ; Tauri ajoute
  à la construction l'empreinte des scripts en ligne **de la page embarquée** (amorce de SvelteKit).
  `connect-src 'self' ipc: http://ipc.localhost` : `'self'` désigne les fichiers embarqués, pas le
  réseau — la vue ne peut joindre aucune instance sans passer par `api_request`.
  `img-src 'self' data: blob:` : les images de l'API sont chargées par la couche réseau en `Blob`.
- `capabilities/main.json` : fenêtre `main`, contenu local seulement (aucune origine distante), et
  uniquement les commandes ci-dessus (déclarées dans `build.rs`, donc soumises au contrôle d'accès).
  Du cœur de Tauri, trois permissions pour le bouton Retour d'Android (`core:app` : écouter, ne plus
  écouter, quitter). **Aucune** des modules `dialog`, `fs` et `opener`, qui ne servent que depuis Rust.
- Un lien hors de l'application n'y est jamais chargé : `src/navigation.rs` confie `https`,
  `mailto` et `tel` au système et refuse le reste (`http`, `intent`, `javascript`…).
- Pas de `withGlobalTauri`, pas de fonctionnalité `devtools` en production.

Vérifié à l'exécution (construction de débogage sous Xvfb, page de test appelant les commandes) :
les commandes répondent ; `plugin:fs|read_text_file`, `plugin:dialog|open`, `plugin:app|version` et
une commande inconnue sont refusées ; `eval` et un `fetch` direct vers l'instance sont bloqués par
la CSP ; `localStorage`, `sessionStorage` et les cookies restent vides après connexion.

## Construire

Prérequis : Rust ≥ 1.92, les dépendances système de Tauri 2 (WebKitGTK 4.1 sous Linux), et le
frontend installé (`pnpm install` dans `frontend/`). La CLI se lance par `pnpm exec tauri …` depuis
`frontend/`.

```sh
# Vérification du cœur (sans WebKitGTK) — dans frontend/src-tauri
cargo fmt --check && cargo clippy --all-targets -- -D warnings && cargo test
# Idem avec la coquille (demande frontend/src-tauri/dist, voir ci-dessous)
cargo clippy --all-targets --features app -- -D warnings
# Exception http locale absente des constructions de production
cargo test --release

# Ordinateur, débogage — dans frontend/
pnpm exec tauri build --debug --no-bundle     # → src-tauri/target/debug/conventionist
pnpm exec tauri dev                            # Vite sur le port 5200 (AGENT par défaut)
```

`beforeBuildCommand` lance `pnpm build` puis `scripts/prepare-dist.mjs`, qui copie `frontend/build`
dans `src-tauri/dist` (`200.html` → `index.html`, sans la balise `<meta>` de CSP du site, sans le
service worker). Pour ne **pas** reconstruire le frontend (arbre partagé entre agents) :

```sh
pnpm exec tauri build --debug --no-bundle \
  --config '{"build":{"beforeBuildCommand":"node src-tauri/scripts/prepare-dist.mjs"}}'
```

### Android

Prérequis : `ANDROID_HOME`, `NDK_HOME`, JDK 21 (celui utilisé ici), cibles Rust Android
(`rustup target add x86_64-linux-android aarch64-linux-android …`).

```sh
# dans frontend/
pnpm exec tauri android init --ci              # génère src-tauri/gen/android (ignoré par git)
node src-tauri/scripts/android-post-init.mjs   # manifeste et sources Kotlin — à refaire après chaque init
pnpm exec tauri android build --debug --target x86_64 --apk --features app
# → src-tauri/gen/android/app/build/outputs/apk/universal/debug/app-universal-debug.apk

# Installation sur un appareil ou un émulateur
adb install -r src-tauri/gen/android/app/build/outputs/apk/universal/debug/app-universal-debug.apk
adb shell am start -n com.orbitale.conventionist/.MainActivity
adb logcat -s RustStdoutStderr:V Tauri:V       # journal natif
```

**`--features app` est obligatoire sur Android** : `tauri android build` (CLI 2.13.1) lance
`cargo build --features tauri/custom-protocol --lib` sans appliquer `build.features` de
`tauri.conf.json`. Sans ce drapeau, la compilation s'arrête sur un message explicite
(`compile_error!` de `src/lib.rs`) plutôt que de produire un APK vide.

Depuis l'émulateur, l'API de développement de la machine hôte est `http://10.0.2.2:<port>`
(acceptée en construction de débogage seulement). Android 17 bloque par défaut le réseau local :
`adb shell pm grant com.orbitale.conventionist android.permission.ACCESS_LOCAL_NETWORK` (permission
déclarée par la construction de débogage de Tauri, absente de l'application publiée).

**Tests** : `make test-android`, à la racine, construit l'APK, démarre l'appareil virtuel
`conventionist-test` sans fenêtre, charge les données d'exemple et joue `frontend/e2e/mobile/`.

## Limites connues

- **macOS, Windows, iOS** : non compilés ici.
- **Dépendances** : `cargo audit` (CI) ne trouve aucune faille connue ; il signale `zvariant`,
  `zvariant_derive` et `zbus_names`, non maintenues (trousseau Linux).
- **Instance du réseau local** : Android 17 en interdit l'accès sans une permission que l'application
  publiée ne demande pas.
- **Binaire en base64** dans l'IPC, dans les deux sens : simple et suffisant pour des PDF de
  quelques Mo ; surcoût d'un tiers en mémoire.
- **Écho du jeton** : une réponse contenant le jeton tel quel est retenue ; un écho transformé
  (base64, par exemple) ne serait pas détecté. Une instance ne peut de toute façon renvoyer que
  son propre jeton.
- **Contrat de connexion** (`src/auth_contract.rs`) : aligné sur `openapi.json`
  (`POST /api/auth/login` → `{ token, expiresAt, userId }`, `POST /api/auth/logout`). Exercé contre
  le vrai backend par `make test-android`.
- `tauri dev` suppose Vite sur le port 5200 ; non essayé dans ce chantier.

## Demandes au coordinateur

1. **Construction du frontend pour Tauri.** Tauri sert `index.html`, le site produit `200.html` ;
   et la balise `<meta>` de CSP du site (`connect-src 'self'`) bloque l'IPC de Tauri.
   `scripts/prepare-dist.mjs` contourne les deux sans toucher au frontend. Plus propre : quand
   `TAURI_ENV_PLATFORM` est défini, `vite.config.ts` utilise `fallback: 'index.html'` et désactive
   `kit.csp` ; `frontendDist` peut alors redevenir `../build` et le script disparaître.
2. **Scripts** dans `frontend/package.json` ou cibles du `Makefile` : construction Android avec
   `--features app` et `android-post-init.mjs` ; `cargo fmt/clippy/test` en CI (le cœur ne demande
   pas WebKitGTK).
3. **Contrat C1** (voir `src/auth_contract.rs`) : la coquille suit `POST /api/auth/login`
   (`token` dans le corps) et `POST /api/auth/logout`. Deux points à tenir côté API : **aucune autre
   opération ne doit délivrer de jeton dans un corps de réponse** (sinon l'ajouter à
   `RESERVED_PATHS`), et la déconnexion doit accepter un corps `{}`. Variante plus robuste :
   délivrer le jeton d'application dans un en-tête de réponse (`X-Conventionist-Session`, déjà
   accepté) — la coquille ne transmet qu'une liste fermée d'en-têtes, donc le jeton ne pourrait
   atteindre la vue par aucune opération.
4. **Révocation sans jeton** : si l'API acceptait de révoquer une session à partir de l'empreinte
   SHA-256 de son jeton (elle stocke déjà les jetons hachés), la file de révocation ne garderait
   plus aucun jeton utilisable sur l'appareil.
5. **Logo d'instance** : à exposer sous `/api/` (par exemple `/api/instance/logo`) et à annoncer
   dans le champ `logo` de `GET /api/instance` ; la CSP de l'application n'autorise aucune image
   distante.
