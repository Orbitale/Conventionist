# Conventionist — outillage de la racine (docs/ARCHITECTURE.md §5.3, §6.2, §6.3).
# Fichier partagé : écrit par C0, modifié ensuite par le coordinateur seulement.
#
# Tout est paramétré par AGENT : une base de test et des ports par agent, jamais de port fixe.
#   make test AGENT=c1        → base app_test_c1, API 8102, site 4202, Vite 5202
# PHP, Composer, Node et pnpm sont ceux de l'hôte ; seuls PostgreSQL et Mailpit tournent en
# conteneur (compose.yaml).

SHELL := bash
.SHELLFLAGS := -eu -o pipefail -c
.DEFAULT_GOAL := help

# --- Agent, bases et ports ---------------------------------------------------------------------

AGENT ?= main

# Rang de l'agent : table fixe pour les chantiers connus, sinon somme de contrôle du nom (20 à 89).
# Surchargeable : make … AGENT=x AGENT_N=42
AGENTS_KNOWN := main:0 c0:0 cm:1 c1:2 f0:3 m1a:4 c2:5 c3a:6 c3b:7 c4:8 f6:9 f3:10 c5:11 f1:12 f2:13 f4:14 f5:15 m1b:16 c6:17 q1:18
ifndef AGENT_N
AGENT_N := $(or $(patsubst $(AGENT):%,%,$(filter $(AGENT):%,$(AGENTS_KNOWN))),$(shell echo $$(( $$(printf '%s' '$(AGENT)' | cksum | cut -d' ' -f1) % 70 + 20 ))))
endif

# Affectations immédiates (:=) : ces valeurs sont exportées, elles ne doivent pas être réévaluées.
ifndef API_PORT
API_PORT := $(shell echo $$(( 8100 + $(AGENT_N) )))
endif
ifndef PREVIEW_PORT
PREVIEW_PORT := $(shell echo $$(( 4200 + $(AGENT_N) )))
endif
ifndef VITE_PORT
VITE_PORT := $(shell echo $$(( 5200 + $(AGENT_N) )))
endif

# Services partagés par tous les agents (compose.yaml) : changez ces ports s'ils sont pris.
CONVENTIONIST_DB_PORT      ?= 5432
CONVENTIONIST_SMTP_PORT    ?= 1025
CONVENTIONIST_MAILPIT_PORT ?= 8025

# EXEMPLE public : identifiants de la base de développement de compose.yaml (pas un secret).
DB_DSN_PREFIX := postgresql://app:EXEMPLE-mot-de-passe-dev@127.0.0.1:$(CONVENTIONIST_DB_PORT)
DB_DSN_SUFFIX := ?serverVersion=17&charset=utf8
DB_TEST := app_test_$(AGENT)
DB_E2E  := app_test_$(AGENT)_e2e
DB_CONC := app_test_$(AGENT)_conc

export AGENT API_PORT PREVIEW_PORT VITE_PORT
export CONVENTIONIST_DB_PORT CONVENTIONIST_SMTP_PORT CONVENTIONIST_MAILPIT_PORT
export API_URL := http://127.0.0.1:$(API_PORT)

# --- Commandes ---------------------------------------------------------------------------------

BACKEND  := backend
FRONTEND := frontend

DOCKER_COMPOSE ?= docker compose
PHP            ?= php
COMPOSER       ?= composer
PNPM           ?= pnpm
SYMFONY        ?= symfony
CONSOLE        := cd $(BACKEND) && $(PHP) bin/console

# Cache Symfony de test propre à chaque agent : dans un même arbre de travail, les agents ne se
# vident pas le cache les uns des autres (APP_CACHE_DIR est lu par le noyau Symfony).
TEST_CACHE     := $(abspath $(BACKEND))/var/cache/agents/$(AGENT)
TEST_ENV       := APP_CACHE_DIR=$(TEST_CACHE)
TEST_CONSOLE   := cd $(BACKEND) && $(TEST_ENV) $(PHP) bin/console --env=test --no-interaction
PHPUNIT        := cd $(BACKEND) && $(TEST_ENV) $(PHP) -d xdebug.mode=off bin/phpunit

PROD_IMAGE   ?= conventionist:local
PROD_COMPOSE := $(DOCKER_COMPOSE) -f compose.prod.yaml
PROD_ENV_FILE ?= .env.prod

_INFO  := printf ' \033[32m[INFO]\033[0m %s\n'
_WARN  := printf ' \033[33m[ATTENTION]\033[0m %s\n'
_ERROR := printf ' \033[31m[ERREUR]\033[0m %s\n'

comma := ,
empty :=
space := $(empty) $(empty)

##
## Projet
## ======
##

help: ## Affiche cette aide
	@grep -E '(^[a-zA-Z0-9_-]+:.*?##.*$$)|(^##)' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "\033[32m%-24s\033[0m %s\n", $$1, $$2}' | sed -e 's/\[32m##/[33m/'
	@printf '\n AGENT=%s  base=%s  API=%s  site=%s  Vite=%s\n' '$(AGENT)' '$(DB_TEST)' '$(API_PORT)' '$(PREVIEW_PORT)' '$(VITE_PORT)'
.PHONY: help

install: ## Installe tout : services, dépendances, navigateurs de test, bases de dev et de test, client d'API
install: services vendor node_modules playwright-browsers db test-db
	@$(_INFO) "Installation terminée (AGENT=$(AGENT)). Lancez « make start » puis « make dev »."
.PHONY: install

services: ## Démarre PostgreSQL et Mailpit (conteneurs) et attend qu'ils répondent
	@$(_INFO) "Démarrage de PostgreSQL (port $(CONVENTIONIST_DB_PORT)) et de Mailpit (port $(CONVENTIONIST_MAILPIT_PORT))"
	@$(DOCKER_COMPOSE) up -d --wait database mailer
.PHONY: services

start: ## Démarre les services et l'API de développement (PHP de l'hôte, port dérivé de AGENT)
start: services
	@$(_INFO) "API de développement : http://127.0.0.1:$(API_PORT)/api/instance"
	@cd $(BACKEND) && $(SYMFONY) server:start --daemon --no-tls --port=$(API_PORT) >/dev/null
	@$(_INFO) "Interface : lancez « make dev » (Vite, http://127.0.0.1:$(VITE_PORT)) dans un autre terminal."
.PHONY: start

dev: ## Lance l'interface en développement (Vite, au premier plan ; /api relayé vers l'API)
	cd $(FRONTEND) && $(PNPM) dev
.PHONY: dev

stop: ## Arrête l'API de développement et les conteneurs de ce projet (sans supprimer les données)
	-@cd $(BACKEND) && $(SYMFONY) server:stop >/dev/null 2>&1
	@$(DOCKER_COMPOSE) stop
.PHONY: stop

build: ## Construit le site statique (frontend/build) ; l'image de production : « make build-image »
	@$(_INFO) "Construction du site statique ($(or $(BUILD_DIR),build))"
	@# SvelteKit refuse deux constructions simultanées du même projet : la seconde attend la première.
	mkdir -p $(FRONTEND)/.agents && cd $(FRONTEND) && flock .agents/build.lock $(PNPM) build
.PHONY: build

##
## Tests
## -----
##

test: ## Lance tout : analyse statique, backend, matrice, concurrence, unitaire frontend, bout en bout
test: lint test-migrations test-backend test-matrix test-concurrency test-frontend-unit e2e
	@$(_INFO) "Tous les tests sont passés (AGENT=$(AGENT))."
.PHONY: test

test-db: ## (Re)crée la base de test de l'agent (app_test_$AGENT) et son schéma
	@$(_INFO) "Base de test $(DB_TEST)"
	@$(TEST_CONSOLE) doctrine:database:drop --force --if-exists --quiet
	@$(TEST_CONSOLE) doctrine:database:create --quiet
	@$(TEST_CONSOLE) doctrine:schema:create --quiet
.PHONY: test-db

test-migrations: ## Migrations sur une base vierge jetable : elles s'exécutent et donnent le schéma des entités
	@$(_INFO) "Migrations sur app_test_$(AGENT)_migrations"
	@export DATABASE_URL='$(DB_DSN_PREFIX)/app_test_$(AGENT)_migrations$(DB_DSN_SUFFIX)' APP_CACHE_DIR='$(TEST_CACHE)-migrations' \
		MESSENGER_TRANSPORT_DSN='doctrine://default?auto_setup=0'; \
	cd $(BACKEND) && console="$(PHP) bin/console --env=test --no-interaction"; \
	$$console doctrine:database:drop --force --if-exists --quiet \
		&& $$console doctrine:database:create --quiet \
		&& $$console doctrine:migrations:migrate --quiet \
		&& $$console doctrine:schema:validate; \
	status=$$?; $$console doctrine:database:drop --force --if-exists --quiet; exit $$status
.PHONY: test-migrations

# --exclude-group remplace la liste de phpunit.xml.dist : « concurrency » y est donc répété.
test-backend: ## Tests PHPUnit ; SUITE=account,security limite aux suites nommées (voir phpunit.xml.dist), EXCLUDE_SUITE=…, EXCLUDE_GROUP=… en écartent
	@$(_INFO) "Tests backend$(if $(SUITE), (suites : $(SUITE)),) sur $(DB_TEST)"
	@$(PHPUNIT) $(if $(SUITE),--testsuite=$(SUITE),) $(if $(EXCLUDE_SUITE),--exclude-testsuite=$(EXCLUDE_SUITE),) $(if $(EXCLUDE_GROUP),--exclude-group=concurrency --exclude-group=$(EXCLUDE_GROUP),)
.PHONY: test-backend

test-matrix: ## Matrice de droits (groupe « matrix ») ; RESOURCE=venue,location limite aux ressources nommées
	@$(_INFO) "Matrice de droits$(if $(RESOURCE), (ressources : $(RESOURCE)),)"
	@cd $(BACKEND) && if ! grep -rqE "Group\('matrix'\)" tests; then \
		$(_WARN) "Aucun test du groupe « matrix » : l'outillage de matrice est livré par le chantier C1. Passe à vide."; \
	else \
		MATRIX_RESOURCES='$(RESOURCE)' $(TEST_ENV) $(PHP) -d xdebug.mode=off bin/phpunit --group=matrix; \
	fi
.PHONY: test-matrix

test-concurrency: ## Tests de concurrence, hors transaction, base dédiée ; GROUP=gauge,slot-overlap limite aux sous-groupes
	@$(_INFO) "Tests de concurrence$(if $(GROUP), (groupes : $(GROUP)),) sur $(DB_CONC)"
	@cd $(BACKEND) && if ! grep -rqE "Group\('concurrency'\)" tests; then \
		$(_WARN) "Aucun test du groupe « concurrency » : ils sont livrés par les chantiers de domaine (V2). Passe à vide."; \
	else \
		export DATABASE_URL='$(DB_DSN_PREFIX)/$(DB_CONC)$(DB_DSN_SUFFIX)' APP_CACHE_DIR='$(TEST_CACHE)-conc'; \
		$(PHP) bin/console --env=test --no-interaction doctrine:database:drop --force --if-exists --quiet; \
		$(PHP) bin/console --env=test --no-interaction doctrine:database:create --quiet; \
		$(PHP) bin/console --env=test --no-interaction doctrine:schema:create --quiet; \
		$(PHP) -d xdebug.mode=off bin/phpunit --configuration=phpunit.concurrency.xml.dist \
			$(if $(GROUP),$(foreach g,$(subst $(comma),$(space),$(GROUP)),--group=$(g)),--group=concurrency); \
	fi
.PHONY: test-concurrency

test-frontend-unit: ## Tests Vitest (projets « node » et « browser »)
	@$(_INFO) "Tests unitaires et de composants du frontend"
	cd $(FRONTEND) && $(PNPM) test:unit
.PHONY: test-frontend-unit

test-frontend-node: ## Tests Vitest sans navigateur (projet « node » seulement)
	@$(_INFO) "Tests unitaires du frontend, sans navigateur"
	cd $(FRONTEND) && $(PNPM) exec vitest --run --project node
.PHONY: test-frontend-node

e2e: ## Bout en bout Playwright ; SPEC=offline,shell limite aux fichiers ou dossiers e2e/<spec> ; PROJECT=chromium-desktop,firefox-desktop limite les navigateurs
e2e: export BUILD_DIR = .agents/$(AGENT)/build
e2e: export SVELTE_KIT_DIR = .agents/$(AGENT)/svelte-kit
e2e: export TEST_RESULTS_DIR = .agents/$(AGENT)/test-results
e2e: lint-frontend build
	@$(_INFO) "Bout en bout$(if $(SPEC), ($(SPEC)),) : base $(DB_E2E), API $(API_PORT), site $(PREVIEW_PORT)"
	@export DATABASE_URL='$(DB_DSN_PREFIX)/$(DB_E2E)$(DB_DSN_SUFFIX)' \
		MAILER_DSN='smtp://127.0.0.1:$(CONVENTIONIST_SMTP_PORT)' \
		MAILPIT_URL='http://127.0.0.1:$(CONVENTIONIST_MAILPIT_PORT)' \
		MESSENGER_TRANSPORT_DSN='sync://' \
		APP_PUBLIC_URL='http://127.0.0.1:$(PREVIEW_PORT)' \
		APP_CACHE_DIR='$(TEST_CACHE)-e2e'; \
	rm -rf "$$APP_CACHE_DIR"; \
	cd $(BACKEND); \
	$(PHP) bin/console --env=test --no-interaction doctrine:database:drop --force --if-exists --quiet; \
	$(PHP) bin/console --env=test --no-interaction doctrine:database:create --quiet; \
	$(PHP) bin/console --env=test --no-interaction doctrine:schema:create --quiet; \
	cd ../$(FRONTEND); \
	$(PNPM) exec playwright test \
		$(foreach s,$(subst $(comma),$(space),$(SPEC)),e2e/$(s)) \
		$(foreach p,$(subst $(comma),$(space),$(PROJECT)),--project=$(p))
.PHONY: e2e

test-tauri: ## Coquille Tauri : formatage, clippy (cœur et application) et tests Rust
	@$(_INFO) "Coquille Tauri"
	cd $(FRONTEND)/src-tauri && cargo fmt --check \
		&& cargo clippy --all-targets -- -D warnings \
		&& cargo clippy --all-targets --features app -- -D warnings \
		&& cargo test
.PHONY: test-tauri

test-android: ## Application Android sur émulateur (frontend/e2e/mobile/run.sh) ; SPEC=parcours limite aux fichiers, ANDROID_SKIP_BUILD=1 garde l'APK déjà construit
test-android: export BUILD_DIR = .agents/$(AGENT)/build
test-android: export SVELTE_KIT_DIR = .agents/$(AGENT)/svelte-kit
test-android: export TEST_RESULTS_DIR = .agents/$(AGENT)/android-results
test-android: $(if $(filter 1,$(ANDROID_SKIP_BUILD)),,build)
	@$(_INFO) "Application Android : base $(DB_E2E), API $(API_PORT)"
	@export DATABASE_URL='$(DB_DSN_PREFIX)/$(DB_E2E)$(DB_DSN_SUFFIX)' \
		MAILER_DSN='smtp://127.0.0.1:$(CONVENTIONIST_SMTP_PORT)' \
		MESSENGER_TRANSPORT_DSN='sync://' \
		APP_PUBLIC_URL='http://127.0.0.1:$(API_PORT)' \
		APP_CACHE_DIR='$(TEST_CACHE)-e2e' \
		ANDROID_SKIP_BUILD='$(ANDROID_SKIP_BUILD)' SPEC='$(SPEC)' PHP='$(PHP)'; \
	$(FRONTEND)/e2e/mobile/run.sh
.PHONY: test-android

##
## Qualité
## -------
##

lint: ## Analyse statique complète : PHPStan, php-cs-fixer, svelte-check, eslint, prettier
lint: phpstan php-cs-check lint-frontend
.PHONY: lint

phpstan: ## PHPStan niveau max sur le backend
	@$(_INFO) "PHPStan"
	@$(CONSOLE) cache:clear --quiet
	@cd $(BACKEND) && $(PHP) -d memory_limit=1G vendor/bin/phpstan analyse --no-progress
.PHONY: phpstan

php-cs-check: ## Vérifie le formatage PHP (php-cs-fixer, sans modifier)
	@cd $(BACKEND) && $(PHP) vendor/bin/php-cs-fixer fix --dry-run --diff
.PHONY: php-cs-check

php-cs: ## Formate le code PHP (php-cs-fixer)
	@cd $(BACKEND) && $(PHP) vendor/bin/php-cs-fixer fix
.PHONY: php-cs

lint-frontend: ## svelte-check, eslint et prettier sur le frontend
	@$(_INFO) "svelte-check, eslint, prettier"
	@cd $(FRONTEND) && $(PNPM) check && $(PNPM) lint
.PHONY: lint-frontend

format: ## Formate tout le code (php-cs-fixer, prettier)
format: php-cs
	@cd $(FRONTEND) && $(PNPM) format
.PHONY: format

audit: ## Vulnérabilités connues des dépendances (composer audit, pnpm audit)
	@cd $(BACKEND) && $(COMPOSER) audit --abandoned=report
	@cd $(FRONTEND) && $(PNPM) audit --audit-level=high
.PHONY: audit

##
## Contrat d'API
## -------------
##

openapi-export: ## Exporte l'OpenAPI du backend vers frontend/openapi.json (versionné) et régénère le client
	@$(_INFO) "Export de l'OpenAPI vers $(FRONTEND)/openapi.json"
	@$(CONSOLE) --no-interaction api:openapi:export --output=../$(FRONTEND)/openapi.json >/dev/null
	@cd $(FRONTEND) && $(PNPM) orval >/dev/null
.PHONY: openapi-export

openapi-check: ## Échoue si frontend/openapi.json diffère de l'export du backend (dérive du contrat)
	@$(_INFO) "Vérification de la dérive du contrat d'API"
	@cd $(BACKEND) && $(PHP) bin/console --no-interaction api:openapi:export --output=var/openapi-check.json >/dev/null
	@if ! diff -u $(FRONTEND)/openapi.json $(BACKEND)/var/openapi-check.json; then \
		$(_ERROR) "frontend/openapi.json n'est plus à jour : le coordinateur doit lancer « make openapi-export »."; \
		exit 1; \
	fi
	@if git ls-files --error-unmatch $(FRONTEND)/openapi.json >/dev/null 2>&1; then \
		git diff --exit-code -- $(FRONTEND)/openapi.json; \
	else \
		$(_WARN) "frontend/openapi.json n'est pas encore suivi par git : pensez à l'ajouter."; \
	fi
.PHONY: openapi-check

##
## Données
## -------
##

db: ## (Re)crée la base de développement et son schéma
	@$(_INFO) "Base de développement"
	@$(CONSOLE) --no-interaction doctrine:database:drop --force --if-exists --quiet
	@$(CONSOLE) --no-interaction doctrine:database:create --quiet
	@$(CONSOLE) --no-interaction doctrine:schema:create --quiet
.PHONY: db

fixtures: ## Recharge les données d'exemple dans la base de développement ; REFERENCE_DATE=2027-03-20 fixe la date de référence
fixtures: db
	@cd $(BACKEND) && if ! find src/DataFixtures -name '*.php' | grep -q .; then \
		$(_WARN) "Aucune donnée d'exemple dans src/DataFixtures : l'outillage est livré par C1, les données par chaque chantier. Base vide créée."; \
	else \
		FIXTURES_REFERENCE_DATE='$(REFERENCE_DATE)' $(PHP) bin/console --no-interaction doctrine:fixtures:load; \
	fi
.PHONY: fixtures

demo-reset: ## Réinitialise l'instance de démonstration lancée par compose.prod.yaml ; refusé hors mode démonstration
	@$(PROD_COMPOSE) --env-file '$(PROD_ENV_FILE)' exec -T app php bin/console app:demo:reset --no-interaction
.PHONY: demo-reset

##
## Production
## ----------
##

check-deploy: ## Lance bin/console app:check-deployment sur la configuration courante (SEC-30) ; ENV_FILE=chemin pour vérifier un fichier d'environnement
	@cd $(BACKEND) && if [ -n '$(ENV_FILE)' ]; then set -a; . '$(abspath $(ENV_FILE))'; set +a; fi; \
		export APP_CACHE_DIR='$(TEST_CACHE)-check-deploy'; rm -rf "$$APP_CACHE_DIR"; \
		APP_ENV=prod APP_DEBUG=0 $(PHP) bin/console app:check-deployment
.PHONY: check-deploy

check-headers: ## Contrôle les en-têtes et le cookie de session d'une instance déployée : make check-headers URL=https://…
	@test -n '$(URL)' || { $(_ERROR) "Indiquez l'instance : make check-headers URL=https://exemple.org"; exit 1; }
	@bash docker/check-headers.sh '$(URL)'
.PHONY: check-headers

build-image: ## Construit l'image de production (FrankenPHP : API + site statique)
	@$(_INFO) "Construction de l'image $(PROD_IMAGE)"
	docker build --file docker/php/Dockerfile --target production --tag $(PROD_IMAGE) .
.PHONY: build-image

##
## Installation détaillée
## ----------------------
##

vendor: ## Installe les dépendances PHP
	@$(_INFO) "Dépendances du backend"
	@cd $(BACKEND) && $(COMPOSER) install --no-interaction --no-progress
.PHONY: vendor

node_modules: ## Installe les dépendances JS (et génère le client d'API par « pnpm prepare »)
	@$(_INFO) "Dépendances du frontend"
	@cd $(FRONTEND) && $(PNPM) install --frozen-lockfile
.PHONY: node_modules

playwright-browsers: ## Télécharge les navigateurs Playwright (Chromium, Firefox, WebKit)
	@$(_INFO) "Navigateurs Playwright"
	@cd $(FRONTEND) && $(PNPM) exec playwright install chromium firefox webkit
.PHONY: playwright-browsers
