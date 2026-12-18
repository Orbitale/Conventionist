# syntax=docker/dockerfile:1
#
# Image de production de Conventionist (docs/ARCHITECTURE.md §3.6) : une seule image sert l'API
# (FrankenPHP) et le site statique (Caddy) sur la même origine. Le service « worker » de
# compose.prod.yaml réutilise cette image.
#
# Construction, depuis la racine du dépôt :
#   docker build --file docker/php/Dockerfile --target production --tag conventionist:local .

# --- 1. Site statique -----------------------------------------------------------------------------
FROM node:24-alpine AS frontend

ENV PNPM_HOME=/pnpm CI=1
RUN npm install --global pnpm@12
WORKDIR /src/frontend

# Dépendances d'abord (cache de couches) ; l'archive figée de SvelteAdmin est une dépendance `file:`.
COPY frontend/package.json frontend/pnpm-lock.yaml frontend/pnpm-workspace.yaml ./
COPY frontend/vendor ./vendor
RUN --mount=type=cache,id=pnpm-store,target=/pnpm/store \
    pnpm install --frozen-lockfile --ignore-scripts

# Le client d'API est généré à partir de openapi.json (versionné) : le backend n'est pas requis.
COPY frontend/ ./
ARG CSP_API_ORIGIN=""
ENV CSP_API_ORIGIN=${CSP_API_ORIGIN}
RUN pnpm prepare && pnpm build

# --- 2. Base PHP ----------------------------------------------------------------------------------
FROM dunglas/frankenphp:1-php8.5 AS php-base

RUN install-php-extensions apcu gd intl opcache pdo_pgsql zip

# APP_SHARE_DIR : état commun à `app` et `worker` (volume `share` de compose.prod.yaml). Sans lui,
# Symfony le range dans le cache, propre à chaque conteneur.
ENV APP_ENV=prod \
    APP_DEBUG=0 \
    APP_SHARE_DIR=var/share \
    COMPOSER_ALLOW_SUPERUSER=1

WORKDIR /app/backend

# --- 3. Dépendances PHP (sans outils de développement) ----------------------------------------------
FROM php-base AS backend

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends unzip && rm -rf /var/lib/apt/lists/*

COPY backend/composer.json backend/composer.lock backend/symfony.lock ./
RUN --mount=type=cache,target=/root/.composer/cache \
    composer install --no-dev --no-scripts --no-autoloader --no-progress --prefer-dist

COPY backend/ ./
# Aucun fichier d'environnement de développement ou de test dans l'image : toute la configuration
# vient de l'environnement du conteneur (SEC-18).
RUN rm -rf .env.test tests phpunit*.xml.dist phpstan.dist.neon .php-cs-fixer.dist.php var \
    && printf '# Configuration fournie par l environnement du conteneur.\n' > .env \
    && composer dump-autoload --no-dev --classmap-authoritative \
    && composer dump-env prod \
    && mkdir -p var/cache var/log var/storage var/share

# --- 4. Image finale ------------------------------------------------------------------------------
FROM php-base AS production

LABEL org.opencontainers.image.title="Conventionist" \
      org.opencontainers.image.licenses="AGPL-3.0-or-later"

COPY docker/php/php.ini /usr/local/etc/php/conf.d/99-conventionist.ini
COPY docker/php/Caddyfile /etc/frankenphp/Caddyfile
COPY --chmod=755 docker/php/entrypoint.sh /usr/local/bin/conventionist-entrypoint

COPY --from=backend /app/backend /app/backend
COPY --from=frontend /src/frontend/build /app/site

# Processus sans privilège : seule la capacité d'écouter sur 80 et 443 est accordée au binaire.
RUN setcap CAP_NET_BIND_SERVICE=+eip /usr/local/bin/frankenphp \
    && chown -R www-data:www-data /app/backend/var /data/caddy /config/caddy
USER www-data

VOLUME /app/backend/var/storage

EXPOSE 80 443 443/udp

HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD curl --fail --silent --insecure --output /dev/null --resolve "${SERVER_NAME:-localhost}:443:127.0.0.1" "https://${SERVER_NAME:-localhost}/api/instance" || exit 1

ENTRYPOINT ["conventionist-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile", "--adapter", "caddyfile"]
