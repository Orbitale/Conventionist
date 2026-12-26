# Conventionist

Conventionist aide une association à organiser un évènement dans un lieu découpé en étages, salles
et stands : programme des activités, propositions des animateurs, inscriptions du public, planning
des bénévoles, plans, badges.

Le dépôt contient **deux applications séparées** qui ne partagent que la spécification OpenAPI :

| Dossier | Rôle | Pile |
|---|---|---|
| `backend/` | API (`/api`) | PHP ≥ 8.4, Symfony 8, API Platform 4, Doctrine ORM, PostgreSQL |
| `frontend/` | Site web et application mobile | SvelteKit (site statique), Svelte 5, TypeScript, Carbon, SvelteAdmin, Tauri 2 |
| `docker/` | Image de production (FrankenPHP + Caddy : API et site sur la même origine) | |
| `docs/` | Spécifications | |

Spécifications : [`docs/FUNCTIONAL-SPECS.md`](docs/FUNCTIONAL-SPECS.md) (fonctionnel),
[`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) (technique), [`docs/SECURITY.md`](docs/SECURITY.md)
(sécurité et limites).

Contrat d'API : [`docs/API-CONTRACT.md`](docs/API-CONTRACT.md). Pages propres à une instance :
[`docs/CUSTOMIZING.md`](docs/CUSTOMIZING.md).

## Ce que fait l'application

Tous les domaines de la première version (exigences « R1 » de FUNCTIONAL-SPECS) ont leur API et leurs
écrans ; les écarts connus sont suivis dans [`docs/reviews/`](docs/reviews/).

| Espace | Contenu |
|---|---|
| Site public (`/fr`, `/en`) | Évènements, programme en liste et en frise, plans interactifs, inscription à une séance, candidature bénévole, pages légales |
| Mon espace (`/fr/account`) | Compte, second facteur, inscriptions, activités et propositions, bénévolat, invitations |
| Organisation (`/fr/manage`) | Lieux, plans, évènements, programme, propositions, inscriptions, bénévolat, badges PDF |
| Instance (`/fr/manage/instance`) | Comptes, rôles, réglages, supervision et journal, pour le super-administrateur |

Le site et l'application se consultent hors ligne, en lecture seule. Les exigences « R2 » (liste
d'attente, iOS…) ne sont pas développées.

## Prérequis

- PHP ≥ 8.4 avec `pdo_pgsql`, `intl`, `gd`, `zip` ; Composer 2 ; la [CLI Symfony](https://symfony.com/download).
- Node.js ≥ 24 et pnpm ≥ 12.
- Docker (PostgreSQL et Mailpit en développement ; image de production).
- `poppler-utils` (`pdfinfo`, `pdffonts`, `pdftotext`) pour les tests des PDF.

PHP et Node sont ceux de la machine : seuls PostgreSQL et Mailpit tournent en conteneur.

## Installation

```sh
make install     # conteneurs, dépendances, navigateurs de test, bases, client d'API généré
make start       # PostgreSQL, Mailpit et l'API : http://127.0.0.1:8100/api/instance
make dev         # l'interface (Vite) : http://127.0.0.1:5200 — /api est relayé vers l'API
```

`make` seul liste toutes les commandes. Si le port 5432, 1025 ou 8025 est déjà pris, changez-le :
`make install CONVENTIONIST_DB_PORT=5442` (à répéter sur les commandes suivantes, ou à écrire dans
`backend/.env.local` et dans un fichier `.env` à la racine).

## Commandes

| Commande | Effet |
|---|---|
| `make test` | Tout : analyse statique, PHPUnit, matrice de droits, concurrence, Vitest, Playwright |
| `make test-backend SUITE=account,security` | PHPUnit, limité aux suites nommées (`backend/phpunit.xml.dist`) |
| `make test-matrix RESOURCE=venue` | Matrice de droits |
| `make test-concurrency GROUP=gauge` | Tests de concurrence (base dédiée, hors transaction) |
| `make test-frontend-unit` | Vitest (projets `node` et `browser`) |
| `make e2e SPEC=offline,shell PROJECT=chromium-desktop` | Playwright sur le site construit et l'API réelle |
| `make lint` · `make phpstan` · `make format` | Analyse statique · PHPStan seul · formatage |
| `make openapi-export` | Exporte l'OpenAPI vers `frontend/openapi.json` et régénère le client |
| `make openapi-check` | Échoue si `frontend/openapi.json` ne correspond plus au backend |
| `make build` · `make build-image` | Site statique (`frontend/build`) · image de production |
| `make fixtures REFERENCE_DATE=2027-03-20` | Recharge les données d'exemple dans la base de développement |
| `make demo-reset` | Réinitialise l'instance de démonstration lancée par `compose.prod.yaml` |
| `make check-deploy` · `make check-headers URL=…` | Vérifie la configuration · les en-têtes d'une instance |

### Travailler à plusieurs en parallèle : `AGENT`

Chaque commande accepte `AGENT=<nom>` : la base de test (`app_test_<nom>`) et les ports (API
`8100+n`, site de test `4200+n`, Vite `5200+n`) en sont dérivés, pour que plusieurs personnes ou
agents travaillent sur la même machine sans se gêner. `make help AGENT=c1` affiche les valeurs.

```sh
make test-db test-backend AGENT=c1 SUITE=account
make e2e AGENT=f0 SPEC=offline
```

### Contrat d'API

Le backend décrit l'API (OpenAPI) ; `frontend/openapi.json` en est la copie **versionnée**, à partir
de laquelle `pnpm prepare` génère le client TypeScript (`frontend/src/lib/api/generated/`, non
versionné) et les simulations MSW. Le frontend se construit donc sans le backend.

Toute opération d'API doit déclarer une règle d'accès `security` (une opération publique déclare
`security: "is_granted('PUBLIC_ACCESS')"`) : sans règle, l'application refuse de démarrer.

## Données d'exemple

`make fixtures` remplace le contenu de la base de **développement** par un jeu complet : deux lieux
avec leurs plans, un évènement **en cours**, un à venir (propositions, inscriptions, bénévolat avec
un créneau en manque, badges), un brouillon et un archivé. Les dates suivent le jour du chargement ;
`make fixtures REFERENCE_DATE=2027-03-20` en choisit un autre.

Mot de passe de tous les comptes : `demonstration`.

| Compte | Rôle |
|---|---|
| `admin@demo.invalid` | Administrateur (crée lieux et évènements) |
| `lieu@demo.invalid` | Gestionnaire de lieu |
| `evenement@demo.invalid` | Gestionnaire d'évènement |
| `responsable@demo.invalid` | Responsable d'équipe de bénévoles |
| `animateur@demo.invalid` | Animatrice |
| `benevole@demo.invalid` | Bénévole |
| `participant@demo.invalid` | Participante |
| `superadmin@demo.invalid` | Super-administrateur, absent du mode démonstration ; second facteur (TOTP) : secret `JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP` |

## Application mobile et de bureau

La même interface que le site, dans une coquille Tauri 2 : l'application se connecte à **n'importe
quelle instance** par son adresse (en `https`), garde ce qui a été lu pour le consulter sans réseau,
et n'autorise aucune modification hors ligne. Android est la cible testée ; la version de bureau
partage le même code. Guide complet : `frontend/src-tauri/README.md`.

Il faut en plus Rust ≥ 1.92, un JDK 21, le SDK et le NDK Android (`ANDROID_HOME`, `NDK_HOME`), et la
cible `rustup target add x86_64-linux-android` (émulateur) ou `aarch64-linux-android` (téléphone).

| Commande | Effet |
|---|---|
| `make test-tauri` | Formatage, clippy et tests de la coquille Rust |
| `make test-android` | Construit l'APK de débogage et joue le parcours complet sur un émulateur sans fenêtre |
| `make test-android ANDROID_SKIP_BUILD=1 SPEC=parcours` | Le même parcours avec l'APK déjà construit |

`make test-android` cherche l'appareil virtuel `conventionist-test` (autre nom : `ANDROID_AVD=…`) et
donne la commande pour le créer s'il manque. Il n'arrête que l'émulateur qu'il a lancé.

Les pages propres à une instance (`src/routes/[locale=locale]/(site)/(custom)/`) n'entrent pas dans
l'application : la construction s'arrête si elle en trouve.

## Installer une instance

Une instance complète (site, API, processus de fond, base de données) tourne avec Docker sur un
serveur.

### Ce qu'il faut

- Un serveur Linux avec [Docker](https://docs.docker.com/engine/install/) et le module Compose
  2.24 ou plus récent (`docker compose version`), 2 Go de mémoire et 10 Go de disque libres : l'image
  est construite sur place.
- Un nom de domaine dont l'enregistrement DNS pointe vers ce serveur, et les ports 80 et 443 ouverts :
  le certificat HTTPS est obtenu et renouvelé automatiquement.
- Un compte d'envoi d'e-mails (SMTP) : adresse du serveur, identifiant, mot de passe.

### 1. Récupérer le code et préparer la configuration

```sh
git clone https://github.com/Orbitale/Conventionist.git conventionist
cd conventionist
cp .env.prod.example .env.prod
chmod 600 .env.prod
openssl rand -hex 32      # à copier dans APP_SECRET
openssl rand -hex 24      # à copier dans POSTGRES_PASSWORD
```

Ouvrez `.env.prod` et remplacez **chaque** valeur d'exemple ; chaque ligne y est expliquée. Pour un
site à l'adresse `https://benevoles.monasso.fr` :

```sh
SERVER_NAME=benevoles.monasso.fr
TRUSTED_HOSTS='^benevoles\.monasso\.fr$'
```

### 2. Démarrer

Ces deux variables évitent de répéter les options de `docker compose`. Elles valent pour le terminal
ouvert : **redonnez-les à chaque nouvelle connexion**, avant toute commande de ce guide.

```sh
export COMPOSE_FILE=compose.prod.yaml COMPOSE_ENV_FILES=.env.prod
docker compose up -d --build --wait
```

La première construction prend plusieurs minutes. Si la configuration est dangereuse (secret
d'exemple ou trop court, hôtes acceptés vides…), le service `app` refuse de démarrer et dit pourquoi :

```sh
docker compose logs app
```

Corrigez `.env.prod`, puis relancez la même commande. **Exception :** si vous changez
`POSTGRES_PASSWORD` après un premier démarrage, PostgreSQL garde l'ancien. Tant que l'instance est
vide, repartez de zéro avec `docker compose down -v`, qui **efface toutes les données**.

### 3. Créer votre compte

```sh
docker compose exec app php bin/console app:create-super-admin vous@monasso.fr "Votre nom"
```

Le mot de passe est demandé au clavier (12 caractères au moins). Connectez-vous ensuite sur le site
et activez le second facteur, obligatoire pour administrer l'instance ; puis renseignez les mentions
légales et la politique de confidentialité dans les réglages de l'instance.

### 4. Vérifier

```sh
docker compose ps                                          # app, worker et database : « Up »      
bash docker/check-headers.sh https://benevoles.monasso.fr  # en-têtes de sécurité
```

### Mettre à jour

Sauvegardez d'abord (ci-dessous), puis :

```sh
git pull
docker compose up -d --build --wait
```

Les changements de structure de la base sont appliqués au démarrage, sans perte de données.

### Sauvegarder

Trois choses à garder, ailleurs que sur ce serveur : la base, les fichiers envoyés et `.env.prod`
(sans son `APP_SECRET`, les seconds facteurs enregistrés sont perdus).

```sh
mkdir -p -m 700 ~/sauvegardes      # hors du dossier du dépôt
docker compose exec -T database sh -c 'pg_dump -U "$POSTGRES_USER" -Fc "$POSTGRES_DB"' > ~/sauvegardes/base.dump
docker compose exec -T app tar -C var/storage -czf - . > ~/sauvegardes/fichiers.tar.gz
```

Ces fichiers contiennent des données personnelles : limitez leur accès et leur durée de conservation.

### Restaurer

Sur la même instance ou sur un nouveau serveur, après les étapes 1 et 2 avec le **même** `.env.prod`.
Tout ce que contient l'instance est remplacé :

```sh
docker compose stop app worker
docker compose exec -T database sh -c 'pg_restore -U "$POSTGRES_USER" -d "$POSTGRES_DB" --clean --if-exists --no-owner --single-transaction' < ~/sauvegardes/base.dump
docker compose up -d --wait
docker compose exec -T app find var/storage -mindepth 1 -delete
docker compose exec -T app tar -C var/storage -xzf - < ~/sauvegardes/fichiers.tar.gz
```

### Héberger une démonstration

Dans le `.env.prod` d'une instance **à part** (son serveur, sa base et ses secrets) :

```sh
APP_DEMO=1
MAILER_DSN=null://null
```

Les données d'exemple sont chargées au premier démarrage, puis **toute la base et tous les fichiers
sont effacés et rechargés chaque jour à 4 h UTC** par le service `worker`. Aucun e-mail ne part, la
création de comptes est fermée et les comptes d'exemple sont affichés à la connexion. Il n'y a pas
d'étape 3 : aucun super-administrateur n'existe dans une démonstration.

`make demo-reset` réinitialise tout de suite. La commande refuse d'agir si le mode démonstration est
inactif, ou si la base contient des comptes mais aucun compte d'exemple.

## Licence

AGPL-3.0-or-later — voir [`LICENCE`](LICENCE).
