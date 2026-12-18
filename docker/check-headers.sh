#!/usr/bin/env bash
# Contrôle les en-têtes de sécurité d'une instance déployée (SEC-18, SEC-27) : make check-headers URL=https://…
# puis les attributs du cookie de session, en se connectant puis en se déconnectant :
#  - instance de démonstration : avec un des comptes qu'elle publie ;
#  - sinon : CHECK_EMAIL=… CHECK_PASSWORD=… make check-headers URL=… (compte sans second facteur) ;
#    sans ces variables, le contrôle du cookie est annoncé comme non fait.
# Fichier servi à contrôler : CHECK_FILE=/api/files/<id>, sinon le premier logo ou couverture public.
# Options de curl supplémentaires : CURL_OPTS="--insecure".
set -euo pipefail

url="${1:?URL de l instance requise}"
url="${url%/}"
failures=0

check() { # check <chemin> <en-tête> <motif attendu>
	local headers value
	headers="$(curl --silent --show-error --head ${CURL_OPTS:-} "$url$1")"
	value="$(printf '%s' "$headers" | tr -d '\r' | grep -i "^$2:" | head -n1 | cut -d: -f2- | sed 's/^ *//')"
	if printf '%s' "$value" | grep -Eqi -- "$3"; then
		printf ' \033[32m[OK]\033[0m     %-12s %s: %s\n' "$1" "$2" "$value"
	else
		printf ' \033[31m[ERREUR]\033[0m %-12s %s: « %s » (attendu : %s)\n' "$1" "$2" "$value" "$3"
		failures=$((failures + 1))
	fi
}

for path in /fr /api/instance; do
	check "$path" strict-transport-security 'max-age=[0-9]{8,}'
	check "$path" x-content-type-options '^nosniff$'
	check "$path" referrer-policy '(strict-origin|no-referrer)'
	check "$path" content-security-policy "frame-ancestors 'none'"
done
check /api/instance cache-control 'no-store'
check /.well-known/security.txt content-type '^text/plain'

# Fichier envoyé : la CSP stricte de l'API ne doit pas être remplacée par celle du serveur (SEC-10).
file="${CHECK_FILE:-$(curl --silent --show-error ${CURL_OPTS:-} "$url/api/instance" "$url/api/public/events" |
	grep -oE '"(logo|cover)Id":"[0-9a-fA-F-]{36}"' | head -n1 | sed -E 's|.*:"(.*)"|/api/files/\1|' || true)}"
if [ -n "$file" ]; then
	check "$file" content-security-policy "default-src 'none'.*sandbox"
	check "$file" x-frame-options '^DENY$'
	check "$file" x-content-type-options '^nosniff$'
else
	printf ' \033[33m[NON FAIT]\033[0m CSP des fichiers : aucun fichier public trouvé, indiquez CHECK_FILE=/api/files/….\n'
fi

json_string() { # json_string <champ> : première valeur chaîne de ce champ dans l'entrée
	sed -n "s/.*\"$1\":\"\([^\"]*\)\".*/\1/p" | head -n1
}
json_escape() { printf '%s' "$1" | sed 's/\\/\\\\/g; s/"/\\"/g'; }

check_cookie() {
	local email="${CHECK_EMAIL:-}" password="${CHECK_PASSWORD:-}" account response cookie value attribute
	if [ -z "$email" ]; then
		account="$(curl --silent --show-error ${CURL_OPTS:-} "$url/api/instance" | grep -o '{[^{}]*"role":"PA"[^{}]*}' || true)"
		email="$(printf '%s' "$account" | json_string email)"
		password="$(printf '%s' "$account" | json_string password)"
	fi
	if [ -z "$email" ] || [ -z "$password" ]; then
		printf ' \033[33m[NON FAIT]\033[0m cookie de session : indiquez CHECK_EMAIL et CHECK_PASSWORD.\n'
		return
	fi
	# Identifiants sur l'entrée standard : jamais visibles dans la liste des processus.
	response="$(printf '{"email":"%s","password":"%s"}' "$(json_escape "$email")" "$(json_escape "$password")" |
		curl --silent --show-error --output /dev/null --dump-header - ${CURL_OPTS:-} --data @- \
			--header 'Content-Type: application/json' --header "Origin: $url" --header 'X-Conventionist-Client: web' \
			"$url/api/auth/login" | tr -d '\r')"
	cookie="$(printf '%s' "$response" | grep -i '^set-cookie:' | head -n1 | cut -d: -f2- | sed 's/^ *//' || true)"
	for attribute in '^__Host-' '; *path=/(;|$)' '; *secure' '; *httponly' '; *samesite=(lax|strict)'; do
		if printf '%s' "$cookie" | grep -Eqi -- "$attribute"; then
			printf ' \033[32m[OK]\033[0m     cookie       %s\n' "$attribute"
		else
			printf ' \033[31m[ERREUR]\033[0m cookie       attribut absent : %s (réponse : %s)\n' "$attribute" "$(printf '%s' "$response" | head -n1)"
			failures=$((failures + 1))
		fi
	done
	value="${cookie%%;*}"
	if [ -n "$value" ]; then
		printf 'header = "Cookie: %s"\n' "$value" | curl --silent --output /dev/null ${CURL_OPTS:-} --config - --data '{}' \
			--header 'Content-Type: application/json' --header "Origin: $url" --header 'X-Conventionist-Client: web' "$url/api/auth/logout"
	fi
}
check_cookie

if [ "$failures" -gt 0 ]; then
	printf '\n%d contrôle(s) non conforme(s).\n' "$failures" >&2
	exit 1
fi
printf '\nContrôles conformes.\n'
