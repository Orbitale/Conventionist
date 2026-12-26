# Conventionist — architecture technique

Statut : **v3 — en place (mise à jour le 2026-12-26)**.

Contrat d'architecture. Remplace le contrat précédent (couche de commandes
`api_call`, backends TS et Rust, SQLite partagé). Fonctionnel : `docs/FUNCTIONAL-SPECS.md` (FS) ;
sécurité et limites chiffrées : `docs/SECURITY.md`. Le détail du contrat d'API
est dans `docs/API-CONTRACT.md`. L'état d'avancement est au §6.1.

## 1. Vue d'ensemble

```
┌────────────────────────┐   HTTPS / JSON-LD (Hydra)   ┌──────────────────────────┐
│ frontend/ (SvelteKit)  │ ──────────────────────────▶ │ backend/ (Symfony +      │
│  site statique         │   client généré (OpenAPI)   │  API Platform)           │
│  + application Tauri   │ ◀────────────────────────── │  PostgreSQL, fichiers    │
└────────────────────────┘                             └──────────────────────────┘
```

- **Deux applications séparées** dans un même dépôt : `backend/` (API) et `frontend/` (interface).
  Elles ne partagent que la **spécification OpenAPI**, exportée par le backend et consommée par le
  frontend pour générer son client.
- Une **instance** = une API + un site. L'application mobile n'embarque aucune donnée : elle se
  connecte à l'instance dont on lui donne l'URL de base.
- Structure reprise de `../php-js-boilerplate` (Makefile auto-documenté, Docker, Caddy/FrankenPHP,
  export OpenAPI → orval), avec les écarts décrits ici.

## 2. Dépôt

```
backend/            Symfony 8, API Platform 4, Doctrine ORM, PostgreSQL
  src/Entity/         modèle persistant (jamais exposé directement)
  src/ApiResource/    ressources, DTO d'entrée et de sortie, opérations (un dossier par domaine)
  src/State/          providers et processors
  src/Security/       voters, extensions de requête, authentification par jeton
  src/Domain/         règles métier pures (chevauchements, jauge, numérotation, couverture, alertes)
  src/Badge/          génération PDF (interface BadgeRenderer)
  src/Command/        exploitation : premier SA, check-deployment, cron, démonstration
  src/DataFixtures/   données d'exemple, un fichier par domaine (DEMO-01)
  tests/              PHPUnit : un dossier par domaine, Security/matrix/, groupe concurrency
frontend/           SvelteKit (adapter-static), Svelte 5, TypeScript, Carbon, SvelteAdmin
  src/routes/(site)/    site public, extensible par l'instance
  src/routes/(account)/ connexion, inscription, mon espace
  src/routes/(manage)/  organisation, instance (mise en page ManageLayout)
  src/lib/api/          client généré (orval, non versionné) + couche réseau
  src/lib/offline/      cache, état réseau, préchargement
  src/lib/manage/       ManageLayout, menu, fil d'Ariane, bandeau, sélecteur d'évènement
  src/lib/…             composants métier réutilisables par les pages
  vendor/               archive figée de SvelteAdmin (§4.1)
  src-tauri/            coquille Tauri 2 (Android en R1 ; iOS en R2 ; bureau construit, non testé)
  e2e/                  Playwright
docker/             images PHP (FrankenPHP + Caddy), développement et production
docs/               spécifications
Makefile            install, start, fixtures, openapi-export, openapi-check, test-*, e2e,
                    check-deploy, check-headers, demo-reset, build
compose.yaml        développement
compose.prod.yaml   production (app, worker, database)
```

L'ancien code (backends TS et Rust sur SQLite), conservé un temps dans `legacy/`, a été supprimé le
2026-12-26. Il reste lisible dans l'historique Git (commit `bef2e56`).

## 3. Backend

### 3.1 Pile

PHP ≥ 8.4, Symfony 8, API Platform 4, Doctrine ORM + migrations, PostgreSQL 16+ (seul moteur pris
en charge, FS DEC-09), Symfony Mailer + Messenger (transport Doctrine, pour ne dépendre d'aucun
service supplémentaire), Symfony RateLimiter, Symfony Clock (horloge injectable, FS RT-09),
Scheduler pour les tâches périodiques (expiration des inscriptions et candidatures à confirmer,
suppression des comptes non vérifiés, résumés aux gestionnaires, anonymisation à 24 mois, purge du
journal). Un seul service de courriel en développement et en test : Mailpit (son API sert aux
tests).

### 3.2 Conventions d'API

- Préfixe `/api`. Identifiants UUID v7 (non secrets).
- **Formats** : réponses en `application/ld+json` (Hydra ; collections : `member`, `totalItems`,
  `view`) ; corps de requête en `application/json` ; erreurs en `application/problem+json`. Seules
  les opérations d'envoi de fichier acceptent `multipart/form-data`. Aucun autre format n'est
  activé ; GraphQL et documentation interactive sont désactivés en production.
- **Instants** : stockés en **UTC**, échangés en ISO 8601 **avec le décalage du fuseau de
  l'évènement** (`2027-03-28T01:30:00+01:00`) ; le fuseau est fourni dans la ressource évènement.
  La saisie se fait en heure locale de l'évènement ; une heure inexistante est refusée, une heure
  ambiguë demande de choisir (FS RT-01). Horodatages techniques en UTC (`Z`).
- **Ressources ≠ entités** : les entités ne portent aucun attribut `ApiResource`. **Une opération =
  une audience = une classe de sortie au schéma statique**, et un DTO d'entrée par opération
  d'écriture. Exemples : `GET /api/events/{id}/registrations` → `RegistrationForManager` ;
  `GET /api/sessions/{id}/attendees` → `AttendeeForHost` (nom, effectif, présence) ;
  `GET /api/me/registrations` → `MyRegistration` ; `GET /api/public/sessions/{id}` →
  `PublicSession`.
- **Pas de `PATCH`** : les modifications sont des `PUT` sur un DTO complet ou des `POST`
  d'**opération métier explicite** : `POST /api/events/{id}/publish`,
  `POST /api/events/{id}/publish-schedule`, `POST /api/proposals/{id}/place`,
  `POST /api/sessions/{id}/cancel`, `POST /api/sessions/{id}/move`,
  `POST /api/shift-wishes/{id}/accept`, `POST /api/maps/{id}/renumber` (avec `dryRun=true` pour
  l'aperçu, qui n'écrit rien), `POST /api/badge-types/{id}/pdf`…
- **Aucun `GET` ne modifie d'état** (SEC-13).
- Collections paginées (`page`, `itemsPerPage` : 30 par défaut, 100 au plus), filtres déclarés, tri
  déclaré ; tout paramètre non déclaré est refusé (400). Exception : la lecture publique du
  programme d'un jour (`GET /api/public/events/{slug}/sessions?day=`), non paginée, bornée à
  500 séances.
- Erreurs : `400` de code `unknown_field` pour un champ inconnu ; `422` avec la liste des
  violations (chemin de champ, code stable, message traduit par le client à partir du code) ; `409`
  pour les conflits métier avec un code et des données (`slot_overlap`, `session_full`,
  `has_dependents` + liste de ce qui bloque, bornée par SEC-21, `stale_object`) ; `401`, `403`,
  `404` selon SEC-03 ; `429` avec `Retry-After`.
- **Verrou optimiste** : chaque ressource modifiable expose `version` ; chaque DTO de modification
  contient `version` (obligatoire, sinon 422) ; une version périmée renvoie 409 `stale_object`
  avec la version courante (FS RT-04).
- `GET /api/instance` (public) : nom, logo, version de l'API, version minimale du client, langues,
  indicateur de démonstration, ouverture de la création de comptes, `serviceWorker` (`on` / `off`,
  coupe-circuit SEC-15).
- Lectures de calcul : `GET /api/events/{id}/alerts` → `{code, sujets}` (FS EVT-10) ;
  `GET /api/events/{id}/volunteer-coverage?team=&day=` (FS BENO-04).
- En-tête `X-Conventionist-Client: web|app` obligatoire sur toute requête ; en-tête de réponse
  `X-Offline-Cache: deny` sur les réponses contenant des coordonnées ou notes de tiers (SEC-15).
- Toute opération porte un `operationId` stable : c'est le nom de la fonction du client généré.

### 3.3 Sécurité (résumé de `docs/SECURITY.md`)

- Authentification par jeton opaque (table des sessions) ; transport cookie `__Host-` pour le site,
  `Authorization: Bearer` pour l'application ; jamais les deux (SEC-11, SEC-13) ; TOTP (SEC-26).
- **Refus par défaut imposé à la compilation** : un décorateur de la fabrique de métadonnées
  d'API Platform lève une exception à la compilation du conteneur pour toute opération sans
  expression `security` ; les opérations publiques déclarent
  `security: "is_granted('PUBLIC_ACCESS')"`. Vérifiable par `bin/console cache:clear` et un test
  dédié (SEC-01).
- Voters par objet ; extensions Doctrine filtrant chaque collection ; autorisation avant
  validation (SEC-02, SEC-03).
- **Aucun groupe de sérialisation résolu dynamiquement** : les représentations par audience sont
  des classes de sortie distinctes (§3.2), décrites exactement par l'OpenAPI. Un test statique
  échoue si le schéma d'une opération non-gestionnaire contient `email`, `phone` ou
  `internalNotes` (SEC-05).
- DTO d'écriture stricts (champs inconnus refusés, SEC-06).
- Matrice de droits à trois dimensions exécutée sur la table de routage complète (SECURITY §3).
- `trusted_hosts` et `trusted_proxies` configurés ; liens d'e-mail construits depuis l'URL publique
  configurée (SEC-28, SEC-09).
- `bin/console app:check-deployment` regroupe toutes les vérifications de configuration (SEC-30).

### 3.4 Modèle de données

Entités de `backend/src/Entity/` :

**Comptes et instance** : `User` (e-mail canonique unique, rôles globaux, langue, vérifié,
désactivé), `AuthSession` (jeton haché, transport, appareil, dernière activité, expiration),
`AccountToken` (vérification d'e-mail, réinitialisation, invitation de compte, annulation de
changement d'e-mail ; haché, usage, expiration), `TotpCredential` (secret, codes de secours
hachés), `Invitation` (rôle contextuel : objet cible, type — gestionnaire de lieu, organisateur
autorisé, gestionnaire d'évènement, responsable d'équipe, co-animateur, animateur invité —,
adresse, auteur, état, expiration), `AuditLog`, `InstanceSettings`, `EmailBlock` (empreinte
d'adresse, SEC-29), `StoredFile` (fichier envoyé : nom aléatoire, type, dimensions, poids, objet
propriétaire), `DigestItem` (file des résumés aux gestionnaires, NOTIF-06).

**Lieux** : `Venue` (+ gestionnaires `VenueManager`, organisateurs autorisés
`VenueAuthorizedOrganizer`), `Location` (arbre : `type` = `floor` | `room` | `booth`, `parent`,
`position`, capacité, notes d'accessibilité, `active`), `LocationEquipment` (matériel : nom,
quantité), `VenueMap` (nom, image `StoredFile`, sujet facultatif, publié, `position`),
`MapElement` (emplacement, forme `marker` | `polygon`, points en coordonnées relatives 0–1,
`number` unique par plan, libellé masqué).

**Évènements et programme** : `Event` (+ gestionnaires `EventManager` ; début, fin, fuseau, état
`draft` | `published` | `archived`, `schedulePublished`, ouvertures et réglages EVT-05, e-mail de
contact, couverture, `anonymizedAt`), `EventMap` (plans affichés, ordonnés), `TimeSlot`
(emplacement, début, fin, `exclusive` — « occupe tout l'emplacement » —, proposable, matériel),
`Session` (créneau, activité, copie figée des champs publics et des animateurs `SessionHost`,
accès `free` | `registration`, inscriptions ouvertes, jauge, taille de groupe, visible, message,
état `planned` | `cancelled`, motif d'annulation, horaire et emplacement conservés à
l'annulation), `SessionCancellationRequest` (PROP-13), `RegistrationBlock` (adresse ou compte
bloqué pour un évènement, INS-12).

**Activités et propositions** : `Activity` (+ animateurs `ActivityHost` ; type = énumération fixe
`ActivityType` en R1 ; évènement propriétaire et nom d'animateur en texte libre pour une activité
de l'organisation), `ActivityUpdateRequest` (demande de mise à jour à valider, par évènement,
PROP-14), `Proposal` (activité, évènement, état, nombre de séances souhaitées, messages),
`ProposalSuggestion`.

**Inscriptions** : `Registration` (séance, compte facultatif, e-mail canonique, nom, effectif,
état, échéance de confirmation, présence pointée, motif d'annulation, origine — public,
gestionnaire, animateur), `RegistrationCompanion` (noms des accompagnants), `SignedLink` (jeton
haché, objet, usage `confirm` | `manage`, expiration ; sert aussi aux candidatures, SEC-17).

**Bénévolat** : `VolunteerTeam` (+ responsables `TeamLead`), `VolunteerPost` (emplacement ou lieu
en texte libre, équipe, description publique, consignes, `public`), `VolunteerShift` (poste, début,
fin, minimum, maximum, libre-service, lien facultatif vers une `Session`), `Volunteer`
(candidature : compte facultatif, identité, compétences, message, notes internes, état),
`VolunteerAvailability` (jour, début, fin ; commentaire sur la candidature), `ShiftWish` (créneau
existant ou plage proposée, état), `ShiftAssignment` (état, arrivée, départ, origine — gestionnaire,
libre-service —, pointage « déclaré par l'animateur »), `VolunteerRequest` (demande d'un
animateur). La liste d'attente bénévole (BENO-13) est en R2 : aucun objet en R1.

**Badges** : `BadgeType` (libellé, couleur, modèle `BadgeTemplate` : format, logo, variante
bénévole / animateur / libre), `BadgeEntry` (persistante ; source automatique ou manuelle ; nom,
ligne secondaire, marques « à retirer » et « à vérifier », date de dernière génération — exploitée
par l'interface en R2, BADGE-07).

Intégrité (SEC-14) :

- non-chevauchement des créneaux (FS PROG-R2) et jauge (INS-02) garantis en transaction avec verrou
  sur l'évènement ou la séance ;
- « au plus une séance non annulée par créneau » et « une inscription non annulée par personne et
  par séance » par **index uniques partiels** (seule entorse au Doctrine portable) ;
- unicité des numéros de plan par une contrainte unique **standard** `(plan, numéro)` ; échange et
  renumérotation se font en une transaction en deux temps (numéros mis à `NULL`, puis valeurs
  finales) ;
- effectifs et capacités bornés par contraintes `CHECK`.

### 3.5 Documents

- **PDF de badges** : dessinés par une **bibliothèque PHP pure** (TCPDF ou son successeur
  `tc-lib-pdf`, à confirmer par l'essai de C0 sous la version de PHP retenue, sans dépréciation)
  derrière l'interface `BadgeRenderer` : aucun rendu HTML, aucun service externe ; mesure de chaîne
  pour l'ajustement du nom (FS BADGE-04), police libre **IBM Plex Sans** embarquée en
  sous-ensemble, unités en mm, traits de coupe ; réponse en flux `application/pdf`. 500 badges au
  plus par génération (SEC-16). Vérification par `pdfinfo`, `pdffonts`, `pdftotext -bbox`
  (`poppler-utils`, ajouté à l'image de test).
- **Aperçu PDF** : rendu sur canevas par `pdfjs-dist`, chargé à la demande (ni `<iframe>` ni
  greffon : interdits par la CSP et absents de la WebView Android).
- **PNG des plans** : produit par le navigateur par **dessin direct sur un canevas 2D** à partir
  d'une fonction de mise en page pure (jamais par sérialisation du SVG) ; fond obtenu en `Blob` par
  la couche réseau puis `createImageBitmap` ; polices attendues par `document.fonts.load` ;
  critères chiffrés et repli à 150 ppp en FS PLAN-10.
- **Fichiers envoyés** : stockés sur disque (`var/storage`, volume Docker), servis par une route de
  l'API qui applique les droits (SEC-10). Hors Docker, `APP_STORAGE_DIR` (chemin absolu, hors de
  toute racine servie) choisit un autre dossier.
- **Enregistrement** : un service unique `saveFile(blob, nom)` — lien de téléchargement dans le
  navigateur, enregistrement et partage natifs dans Tauri (FS MOB-05).

### 3.6 Hébergement

- **Origine unique par défaut** : une image Docker (FrankenPHP + Caddy) sert le site statique
  construit **et** `/api` sur la même origine ; cookie `__Host-` ; HTTPS automatique.
- **`compose.prod.yaml`** : services `app` (API et site), `worker` (même image :
  `messenger:consume` et planificateur), `database` (PostgreSQL, port non publié). Image de
  production à étapes multiples, sans Xdebug. `docker compose -f compose.prod.yaml up -d` suffit
  pour une instance complète (FS INST-09).
- **Mode sans processus de fond** : une seule entrée cron, chaque minute,
  `bin/console messenger:consume --all --exclude-receivers=failed --time-limit=55`. L'état du planificateur est
  conservé d'un passage à l'autre : aucune échéance n'est perdue.
- **URL de l'API lue à l'exécution** dans `/instance.json` (par défaut : même origine, `/api`),
  jamais figée à la construction.
- **Variante séparée** : le site statique et l'API sur deux origines du **même domaine
  enregistrable** (`asso.example` / `api.asso.example`), qui n'est pas un suffixe public
  mutualisé ; l'hébergeur du site doit servir la page de repli pour toute URL inconnue et les
  en-têtes de sécurité ; exemples Caddy et nginx fournis (SEC-27).
- **PostgreSQL seul** ; l'hébergement PHP mutualisé sans PostgreSQL n'est pas pris en charge. Le
  code de persistance reste du Doctrine portable, sauf les index partiels.
- **Vérification du déploiement** : `bin/console app:check-deployment`, exécutée au démarrage du
  conteneur de production (bloquante) et par `make check-deploy` (SEC-30) ; `make check-headers
  URL=…` contrôle les en-têtes d'une instance déployée.
- Commandes d'exploitation : créer le premier super-administrateur, migrations, chargement des
  données d'exemple (`--reference-date`), **réinitialisation de la démonstration** (purge base +
  fichiers, rechargement ; `make demo-reset`), planifiée toutes les 24 h par le serveur de
  production (timer système ou cron du conteneur) ; aucun point d'API ne la déclenche.

## 4. Frontend

### 4.1 Pile

SvelteKit avec `adapter-static` (application monopage ; page de repli **`200.html`** : les pages
dynamiques ne sont pas prérendues, les données viennent de l'API), Svelte 5 (runes), TypeScript
strict, **Carbon** (`carbon-components-svelte`, `carbon-icons-svelte`, thèmes `white` / `g100`),
i18n FR/EN avec `svelte-i18n` (requis par SvelteAdmin).

**SvelteAdmin** (thème Carbon, branche Svelte 5) :

- il fournit l'en-tête (avec lien d'évitement), le menu latéral, la modale de confirmation et les
  notifications (`AdminLayout`) ;
- le **fil d'Ariane**, le **bandeau d'état** (hors ligne, démonstration), le **sélecteur
  d'évènement** et la **mise en page pleine largeur** (frise, éditeur de plan) sont des composants
  Carbon de Conventionist, dans `frontend/src/lib/manage/`, injectés par les snippets
  d'`AdminLayout` ;
- la dépendance est une **version figée** : archive `pnpm pack` versionnée dans `frontend/vendor/`,
  ou version publiée ; **jamais un `link:`** (inutilisable en conteneur, en CI et chez qui installe
  son instance) ;
- la mise en page est encapsulée dans un composant **`ManageLayout`** de Conventionist, seul point
  d'import de SvelteAdmin : si la branche Svelte 5 de SvelteAdmin n'est pas consommable, une
  implémentation Carbon directe (`Header`, `SideNav`, `Modal`, `ToastNotification`) lui est
  substituée sans toucher aux pages.

Limite assumée en R1 : les pages publiques ne sont pas indexables sans JavaScript (FS PUB-12).

Navigateurs pris en charge : Firefox ESR et courant, Chromium courant, WebView Android ≥ 120,
Safari iOS ≥ 17 (R2).

### 4.2 Trois zones de routes

| Groupe | Contenu | Mise en page |
|---|---|---|
| `(site)` | Accueil, évènement, programme, séance, plans, formulaires publics, pages de liens d'e-mail (confirmation, gestion, invitation), pages légales, **pages propres à l'instance** | En-tête et pied Carbon du site ; `site.config.ts` déclare menu, logo, pages supplémentaires |
| `(account)` | Connexion, création de compte, mot de passe, second facteur, mon espace (inscriptions, bénévolat, activités, compte) | Carbon, navigation « Mon espace » |
| `(manage)` | Organisation (lieux, évènements et leurs sous-pages), instance (SA) | `ManageLayout` (§4.1), pages et formulaires **sur mesure** en composants Carbon |

Séparation du site public (FS PUB-10) : `(site)` n'importe que des composants publics de
`$lib/site/` et le client d'API ; ajouter une page = créer un dossier de route dans `(site)` et,
si besoin, une entrée dans `site.config.ts`. Un guide (`docs/CUSTOMIZING.md`) l'explique, avec un
exemple de page « À propos », et rappelle les interdits de SEC-08. Les mises à jour de
Conventionist ne touchent pas aux fichiers propres à l'instance (dossier `(site)/(custom)/`
réservé, ignoré des mises à jour). L'application mobile n'embarque ni ces pages ni
`site.config.ts` : nom, logo et menu y viennent de `GET /api/instance` (FS MOB-01).

URL : `/{locale}/…`, chemins non traduits (FS DEC-07) ; une URL sans préfixe est redirigée
(FS PUB-11).

### 4.3 Client d'API

- `make openapi-export` : export de l'OpenAPI par le backend → `frontend/openapi.json`
  (**versionné**, pour que le frontend se construise sans le backend). `make openapi-check`
  (`git diff --exit-code frontend/openapi.json`) échoue en CI si le fichier versionné diffère de
  l'export.
- **orval** en `client: 'fetch'` avec « mutator » `src/lib/api/http.ts` ; le client généré
  (`src/lib/api/generated/`) est **non versionné**, produit par `pnpm prepare` ; il type `member`
  et `totalItems`. orval génère aussi les simulations MSW, pour les tests de composants et le
  développement du frontend avant que l'API ne soit prête.
- Toutes les requêtes passent par **un seul point** (`http.ts`) qui gère : URL de base de
  l'instance active (lue dans `/instance.json` ou dans le registre des instances), session,
  en-têtes obligatoires, traduction des erreurs, **cache hors ligne**, refus des écritures hors
  ligne, et binaires (PDF, images, CSV) renvoyés en `Blob`. Le **transport est injectable** :
  `fetch` du navigateur, ou commande native `api_request` dans Tauri.
- Aucun appel réseau hors de cette couche (règle de lint : aucun `fetch` hors `lib/api`).

### 4.4 Hors ligne (FS §4.13)

- **État réseau** : un état partagé `online`, selon la définition observable de FS §4.13
  (`navigator.onLine`, absence de réponse sous 8 s, sonde `GET /api/instance` toutes les 30 s),
  pilote le bandeau, la désactivation des écritures et le rafraîchissement au retour.
- **Données** : cache IndexedDB des réponses `GET` 200, clé = origine d'instance + compte (ou
  `anonyme`) + URL à paramètres triés ; stratégie réseau d'abord, repli sur cache ; horodatage de
  chaque entrée pour le bandeau ; expiration à 7 jours ; suppression de l'entrée sur 401, 403, 404
  ou 410 ; respect de `X-Offline-Cache: deny` dans le navigateur ; règles d'activation de
  FS HL-08 (SEC-15).
- **Images** : toutes les images de l'API sont chargées par la couche réseau en `Blob` (URL
  `blob:`), mises en cache dans une table binaire d'IndexedDB comptée dans le plafond de 30 Mo.
- **Démarrage hors ligne** : l'identifiant du dernier compte connecté et la réponse de
  `GET /api/me` sont conservés localement (sans jeton) pour choisir la partition de cache.
- **Écritures** : la couche réseau rejette toute méthode autre que `GET` quand `online` est faux
  (`OfflineError`, sans appeler le transport) ; les composants de formulaire et boutons d'action
  lisent le même état. Exception : la déconnexion (purge locale, révocation différée).
- **Préchargement** : listes fermées de lectures par `operationId` (FS HL-05), plafonnées à
  300 requêtes ou 30 Mo ; fin signalée par `data-preload="done"`.
- **Interface** : dans le navigateur, un service worker **enregistré manuellement** met en cache
  `build`, `files` et `200.html`, répond par `200.html` aux navigations et ignore `/api/` ; il
  n'est pas enregistré dans Tauri (fichiers embarqués). Changement de version : rechargement
  complet forcé pour ne pas mélanger des fragments. Coupe-circuit par `GET /api/instance`.
- **CSP** : `script-src 'self'` avec empreintes (mode `hash` de SvelteKit), `style-src 'self'
  'unsafe-inline'` (Carbon et le calendrier posent des styles en ligne) ; détail en SEC-08.
- Tests : rechargement d'URL profonde en ligne et hors ligne, déploiement d'une v2 pendant qu'une
  v1 est ouverte, en-tête CSP vérifié.

### 4.5 Application mobile (Tauri 2)

Coquille minimale : la même construction statique, plus **quatre services natifs** —

1. **registre des instances** (URL normalisée, nom, logo) ;
2. **conservation du jeton** par instance, côté natif, jamais exposé au JavaScript (SEC-11) ;
3. **requêtes HTTP** : une commande Rust propre `api_request(method, path, query, body)`
   (`reqwest` + rustls, reprise de l'existant) qui résout l'instance active, ajoute le jeton,
   refuse toute URL hors de l'origine de cette instance et toute redirection vers une autre
   origine, gère binaires et envois de fichiers (SEC-20) ; pas de `tauri-plugin-http` ;
4. **enregistrement et partage de fichier** (`saveFile`, FS MOB-05).

Aucune logique métier ni base de données en Rust. Écran de choix d'instance au premier lancement
(FS MOB-02), changement d'instance depuis le menu (FS MOB-03, R1). HTTP en clair uniquement en
construction de débogage, pour `localhost`, `10.0.2.2` et les adresses privées. Cibles : **Android
vérifié en R1** ; **iOS en R2** ; bureau construit mais non testé en R1. Le projet Android
(`src-tauri/gen`, ignoré par git) est régénéré par `tauri android init`.

## 5. Tests et qualité

### 5.1 Niveaux

| Niveau | Outil | Portée |
|---|---|---|
| Domaine | PHPUnit | chevauchement (option « occupe tout l'emplacement »), jauge et places prises, numérotation et renumérotation, couverture, alertes, contrôles d'affectation, changement d'heure ; **90 % de lignes couvertes** sur `backend/src/Domain` |
| API | PHPUnit (`ApiTestCase`) | chaque opération : succès, validation, conflits |
| Droits | PHPUnit, piloté par la matrice | opération × acteur × état, liste exacte des champs, refus sans effet (SECURITY §3) |
| Concurrence | PHPUnit groupe `concurrency`, **hors transaction de test**, base dédiée | 30 processus (`symfony/process`) lancent simultanément le cas d'usage sur une séance de jauge 10 : exactement 10 acceptés, 20 refusés `session_full`, somme = 10 ; variante groupes (8 demandes de 3 places : 3 acceptées au plus) ; même schéma pour la capacité d'un créneau bénévole, l'unicité d'inscription, le chevauchement de créneaux et les numéros de plan ; 20 répétitions |
| Sécurité | PHPUnit, Playwright | tests ciblés de SECURITY §3 : limitation de débit (désactivée par défaut en test, testée à part avec l'horloge fixée), en-têtes et CSP, injection CSV, image piégée, canari PDF, contenu des e-mails, test statique des schémas, `app:check-deployment` |
| Documents | PHPUnit + `poppler-utils` ; Playwright | PDF : pages, polices, texte, boîtes (FS BADGE-05) ; PNG : dimensions, pastilles, comparaison d'image (FS PLAN-10) |
| Composants | Vitest (navigateur), simulations MSW | formulaires, éditeur de plan, planning, bandeau hors ligne, mise en page PNG (fonction pure) |
| Bout en bout | Playwright, 4 projets : `chromium-desktop`, `firefox-desktop`, `chromium-mobile`, `webkit-mobile` | parcours par rôle sur les données d'exemple ; axe sur chaque route dans les deux thèmes (FS A11Y-09) ; e-mails lus par l'API de Mailpit |
| Hors ligne | Playwright (`context.setOffline(true)`) | critères de FS HL-01 à HL-08 sur Chromium et Firefox |
| Mobile | Tauri sur émulateur Android, piloté par CDP | choix d'instance, connexion, lecture hors ligne, écriture refusée |
| Contrat | `make openapi-check` | dérive entre l'export et `frontend/openapi.json` |
| Statique | PHPStan niveau max, php-cs-fixer, eslint, svelte-check, prettier, `composer audit`, `pnpm audit` | tout le code |

### 5.2 Horloge et jeux de données

- **Horloge fixée** (FS RT-09) : Symfony Clock côté serveur en test ; `page.clock` côté navigateur.
- Quatre jeux de données :
  - (a) les **données d'exemple** (FS DEMO-01) à date de référence fixe ;
  - (b) le **monde de la matrice** : deux associations symétriques, un compte par acteur de
    SECURITY §3 ;
  - (c) un jeu de **cas limites** : évènement à cheval sur un changement d'heure, séance passant
    minuit, jauge 0 et illimitée, noms longs ou accentués pour les badges, plan de 200 éléments ;
  - (d) un jeu de **volume** : 300 séances, 150 bénévoles.
- **Isolation du bout en bout** : base rechargée avant la suite ; parcours en lecture en parallèle,
  parcours en écriture en série ; aucun point d'API de réinitialisation (SEC-19).
- Bases et ports paramétrés par la variable `AGENT` (§6.2) : jamais de port fixe.

### 5.3 Lancement concret sur la machine de développement

- **Services** : `docker compose up -d database mailer`.
- **Backend** : PHP natif avec `pdo_pgsql`, sans conteneur :
  `cd backend && composer install && APP_ENV=test php bin/console doctrine:schema:create && php
  bin/phpunit --testsuite=<domaine>`. Le groupe `concurrency` tourne à part, sans la transaction de
  test.
- **Frontend unitaire** : `cd frontend && pnpm vitest --run`.
- **Bout en bout** : sur l'hôte (pas dans le conteneur Node), navigateurs Playwright de
  `~/.cache/ms-playwright` : `pnpm exec playwright test --project=chromium-desktop
  --project=firefox-desktop --project=chromium-mobile --project=webkit-mobile` ;
  `ignoreHTTPSErrors` si Caddy sert en HTTPS local.
- **Chromium Flatpak** (fumée) : `flatpak run io.github.ungoogled_software.ungoogled_chromium
  --headless=new --remote-debugging-port=9333 --user-data-dir=<dossier>`, puis
  `chromium.connectOverCDP('http://127.0.0.1:9333')` dans un projet Playwright `chromium-flatpak`
  réduit à une suite de fumée ; arrêt par `pkill -f "<dossier du profil>"`.
- **Firefox natif** : non pilotable par Playwright ; la porte automatique est le Firefox de
  Playwright ; le Firefox natif sert à une fumée manuelle par jalon.
- **Android** : `~/Android/Sdk/emulator/emulator -avd <AVD> -no-window -no-audio &` puis
  `adb wait-for-device` ; `cd frontend && pnpm tauri android init` (une fois), `pnpm tauri android
  build --debug --target x86_64`, `adb install -r <apk>` ; l'instance locale est joignable à
  `http://10.0.2.2:<port>` ; pilotage de la WebView par CDP (`adb forward tcp:9223
  localabstract:webview_devtools_remote_<pid>` puis `connectOverCDP`) ; hors ligne :
  `adb shell svc wifi disable && adb shell svc data disable`.
- **PDF** : `pdfinfo`, `pdffonts`, `pdftotext -bbox`, `pdftoppm -png`.

### 5.4 Définition de « terminé »

Une fonctionnalité est terminée quand ses exigences FS, les `SEC` applicables (dont ses lignes de
matrice) et les `A11Y` (FS A11Y-09) sont couvertes par des tests qui passent, et que la commande
« terminé » de son domaine (§6.3) se termine par le code 0.

## 6. État et organisation du travail

### 6.1 État

Le plan initial en cinq vagues de chantiers (codes C0 à C6, CM, F0 à F6, M1a, M1b, Q1, encore cités
dans des commentaires du code et du `Makefile`) a été déroulé : socle, modèle, contrat d'API et tous
les domaines sont implémentés, `legacy/` est supprimé. Les écarts connus sont suivis dans
`docs/reviews/`.

Restent hors de R1 : iOS, essais de l'application de bureau, exigences marquées R2 (FS DEC-18, DEC-23).

### 6.2 Règles pour travailler à plusieurs

Elles valent pour plusieurs personnes ou agents dans un même arbre de travail. Le « coordinateur »
est la personne ou la session qui répartit le travail. Au-delà de six en parallèle, passer à un arbre
Git isolé par agent.

| Point de contact | Règle |
|---|---|
| Entités et migrations | Un seul auteur à la fois. Les tests créent le schéma par `doctrine:schema:create` ; `make test-migrations` vérifie que les migrations donnent le même. Dès qu'une instance est installée, une évolution **ajoute** une migration : la migration de base n'est plus réécrite (le README promet des mises à jour sans perte de données). |
| Contrat d'API | Un changement d'opération ou de DTO met à jour dans le même travail la matrice, `frontend/openapi.json` (`make openapi-export`, un seul auteur) et `docs/API-CONTRACT.md`. Le client généré n'est pas versionné. |
| Traductions | Un fichier par domaine : `frontend/src/lib/i18n/{fr,en}/<domaine>.json`, chargés par `import.meta.glob`. Test de parité des clés FR/EN. E-mails : `backend/translations/emails_<domaine>.{fr,en}.yaml`. |
| Menu et sous-navigation | Un fragment par domaine, `frontend/src/lib/manage/menu/<domaine>.ts` (libellé, route, droit requis, ordre), agrégé par glob. Même principe pour les onglets d'un évènement (`menu/event-tabs/`). |
| Matrice de droits | `backend/tests/Security/matrix/<ressource>.yaml`, rédigée **avant** l'implémentation, à partir de FS §3.2 et de SECURITY annexe B, par un auteur distinct de celui du code (SECURITY §4). |
| Données d'exemple | `backend/src/DataFixtures/<Domaine>Fixtures.php`, dépendances déclarées, dates relatives à `ReferenceDate`. |
| Configuration partagée | `security.yaml`, `rate_limiter.yaml`, `messenger.yaml`, `phpunit.xml.dist` (une suite par dossier `tests/<Domaine>`), `playwright.config.ts`, `Makefile` : un seul auteur à la fois. |
| Dépendances | `composer require` et `pnpm add` passent par le coordinateur. |
| Bases et ports | Variable `AGENT` : base `app_test_$AGENT`, ports dérivés (API 8100+n, site 4200+n, Vite 5200+n). Jamais de port fixe. |
| Git | Aucun agent ne commite, coordinateur compris : seul le propriétaire du projet commite. |

### 6.3 Domaines, fichiers et « terminé » par commande

Côté backend, un domaine occupe `src/{ApiResource,State,Domain}/<Domaine>/`, `tests/<Domaine>/`, ses
fichiers de matrice et ses données d'exemple. Tout changement suppose aussi `make lint` vert, et
`make test-matrix` sans filtre si une opération change.

| Domaine | Fichiers | Terminé quand |
|---|---|---|
| Comptes et sécurité | `src/{Account,Security}/**`, `src/Command/CheckDeployment*` | `make test-backend SUITE=account,security` ; `make test-concurrency GROUP=last-super-admin` ; `make check-deploy` |
| Lieux et plans | domaine `Venue` ; `routes/(manage)/**/venues/**`, `lib/{venues,maps}/**` | `make test-backend SUITE=venue` ; `make test-concurrency GROUP=map-numbers` ; `make e2e SPEC=venues` |
| Évènements et programme | domaines `Event`, `Schedule` ; `events/[id]/{settings,schedule}/**`, `lib/{events,schedule}/**` | `make test-backend SUITE=event,schedule` ; `make test-concurrency GROUP=slot-overlap` ; `make e2e SPEC=events,schedule` |
| Propositions et inscriptions | domaines `Activity`, `Proposal`, `Registration` ; `lib/{activities,proposals,registrations}/**` | `make test-backend SUITE=activity,proposal,registration` ; `make test-concurrency GROUP=gauge,registration-unique` ; `make e2e SPEC=activities,proposals,registrations` |
| Bénévolat | domaine `Volunteer` ; `lib/volunteers/**` | `make test-backend SUITE=volunteer` ; `make test-concurrency GROUP=shift-capacity` ; `make e2e SPEC=volunteers` |
| Badges | domaine `Badge`, `src/Badge/**` ; `lib/badges/**` | `make test-backend SUITE=badge` ; `make e2e SPEC=badges` |
| Démonstration | `src/Security/Demo/**`, `src/Command/Demo*`, `src/DataFixtures/**` | `make test-backend SUITE=demo` |
| Socle frontend | `lib/{api,offline,i18n,session,ui,manage}/**`, `src/service-worker/**`, mises en page | `make test-frontend-unit` ; `make e2e SPEC=offline,shell,security-client` |
| Site public | `routes/(site)/**`, `lib/site/**`, `docs/CUSTOMIZING.md` | `make e2e SPEC=public,public-forms,public-custom` |
| Mon espace | `routes/(account)/**`, `lib/account/**` | `make e2e SPEC=account` |
| Instance | `routes/(manage)/**/instance/**`, `lib/instance/**` | `make test-backend SUITE=instance` ; `make e2e SPEC=instance` |
| Application Tauri | `frontend/src-tauri/**`, `frontend/e2e/mobile/**`, transport Tauri de `lib/api` | `make test-tauri` ; `make test-android` |
| Accessibilité | toutes les routes | `make e2e SPEC=a11y-routes` : 0 violation axe |
