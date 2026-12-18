#!/bin/sh
# Point d'entrée de l'image de production : prépare l'application puis lance la commande demandée
# (serveur FrankenPHP par défaut, ou processus de fond du service « worker »).
set -eu

cd /app/backend

# « php bin/console app:check-deployment » : la vérification seule, sans attendre la base.
if [ "$*" = "php bin/console app:check-deployment" ]; then
	exec "$@"
fi

if [ "${1:-}" = "frankenphp" ] || [ "${1:-}" = "php" ]; then
	# SEC-30 : vérification BLOQUANTE de la configuration ; le conteneur ne démarre pas si elle échoue.
	php bin/console app:check-deployment --no-interaction

	php bin/console cache:warmup --no-interaction --quiet

	echo "Attente de la base de données…"
	attempts=0
	until php bin/console dbal:run-sql --quiet "SELECT 1" >/dev/null 2>&1; do
		attempts=$((attempts + 1))
		if [ "$attempts" -ge 60 ]; then
			echo "La base de données ne répond pas : arrêt." >&2
			exit 1
		fi
		sleep 1
	done

	# Seconde vérification, base joignable : la première ne pouvait pas y chercher de comptes de
	# démonstration si la base démarrait en même temps que ce conteneur (S-11).
	php bin/console app:check-deployment --no-interaction --quiet
fi

# Seul le service web applique les migrations (une seule fois par déploiement) ; les processus de
# fond démarrent après lui (compose.prod.yaml).
if [ "${1:-}" = "frankenphp" ]; then
	php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
	if [ "${MESSENGER_TRANSPORT_DSN:-}" != "sync://" ]; then
		php bin/console messenger:setup-transports --no-interaction
	fi
	# Démonstration : données d'exemple au tout premier démarrage ; ensuite, le processus de fond les
	# recharge chaque jour. Un redéploiement ne touche pas aux données présentes.
	case "${APP_DEMO:-0}" in
		1 | true | on | yes) php bin/console app:demo:reset --if-empty --no-interaction ;;
	esac
fi

exec "$@"
