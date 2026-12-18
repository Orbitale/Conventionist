#!/usr/bin/env bash
# Tests de l'application Android sur émulateur : `make test-android` (docs/ARCHITECTURE.md §5.1).
#
# Construit l'APK de débogage, charge les données d'exemple dans une base jetable, démarre l'appareil
# virtuel s'il ne tourne pas déjà, joue `*.android.ts`, puis arrête ce qu'il a lancé — rien d'autre.
# Ne vise jamais que son propre émulateur (`emulator-$PORT`) : ni un autre, ni un téléphone branché.
#
# Variables lues (posées par le Makefile) : DATABASE_URL, API_PORT, BUILD_DIR, TEST_RESULTS_DIR…
# Options : ANDROID_AVD (défaut : conventionist-test), ANDROID_EMULATOR_PORT (5580),
#           ANDROID_SKIP_BUILD=1 (garde l'APK déjà construit), SPEC (motif de fichiers).
set -euo pipefail

FRONTEND="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
BACKEND="$FRONTEND/../backend"
AVD="${ANDROID_AVD:-conventionist-test}"
PORT="${ANDROID_EMULATOR_PORT:-5580}"
export ANDROID_SERIAL="emulator-$PORT"
export APK="$FRONTEND/src-tauri/gen/android/app/build/outputs/apk/universal/debug/app-universal-debug.apk"

info() { printf '\033[34m[android]\033[0m %s\n' "$*"; }
fail() {
	printf '\033[31m[android]\033[0m %s\n' "$*" >&2
	exit 1
}

# --- Outils -------------------------------------------------------------------------------------

: "${ANDROID_HOME:?ANDROID_HOME doit désigner le SDK Android}"
: "${NDK_HOME:?NDK_HOME doit désigner le NDK Android}"
export PATH="$ANDROID_HOME/platform-tools:$ANDROID_HOME/emulator:$PATH"
command -v adb >/dev/null || fail "adb est introuvable (SDK Android, « platform-tools »)."
command -v emulator >/dev/null || fail "L'émulateur Android est introuvable (SDK Android, « emulator »)."
rustup target list --installed 2>/dev/null | grep -qx x86_64-linux-android ||
	fail "Cible Rust absente : rustup target add x86_64-linux-android"
emulator -list-avds 2>/dev/null | grep -qx "$AVD" || fail "L'appareil virtuel « $AVD » n'existe pas. Pour le créer :
  avdmanager create avd -n $AVD -d pixel_7 -k 'system-images;android-37.0;google_apis_playstore;x86_64'"

# --- Application --------------------------------------------------------------------------------

if [ "${ANDROID_SKIP_BUILD:-}" != 1 ]; then
	info "Construction de l'APK de débogage (x86_64)"
	cd "$FRONTEND"
	[ -d src-tauri/gen/android ] || pnpm exec tauri android init --ci
	node src-tauri/scripts/android-post-init.mjs
	# Le site est déjà construit par `make` (dans BUILD_DIR) : seule sa copie est refaite ici.
	pnpm exec tauri android build --debug --target x86_64 --apk --features app \
		--config '{"build":{"beforeBuildCommand":"node src-tauri/scripts/prepare-dist.mjs"}}'
fi
[ -f "$APK" ] || fail "APK introuvable : $APK"

# --- Émulateur ----------------------------------------------------------------------------------

started=''
cleanup() {
	# Le réseau est rétabli même si un test s'est arrêté pendant une coupure.
	adb -s "$ANDROID_SERIAL" shell 'svc wifi enable; svc data enable' >/dev/null 2>&1 || true
	if [ -n "$started" ]; then
		info "Arrêt de l'émulateur"
		adb -s "$ANDROID_SERIAL" emu kill >/dev/null 2>&1 || kill "$started" 2>/dev/null || true
		wait "$started" 2>/dev/null || true
	fi
}
trap cleanup EXIT

LOGS="$FRONTEND/${TEST_RESULTS_DIR:-test-results}"
mkdir -p "$LOGS"
if [ "$(adb -s "$ANDROID_SERIAL" get-state 2>/dev/null)" != device ]; then
	info "Démarrage de l'appareil virtuel « $AVD » ($ANDROID_SERIAL), sans fenêtre"
	emulator -avd "$AVD" -port "$PORT" -no-window -no-audio -no-boot-anim -no-snapshot \
		-gpu swiftshader_indirect >"$LOGS/../emulator.log" 2>&1 &
	started=$!
fi
running="$(adb -s "$ANDROID_SERIAL" emu avd name 2>/dev/null | head -1 | tr -d '\r' || true)"
for _ in $(seq 180); do
	[ "$(adb -s "$ANDROID_SERIAL" shell getprop sys.boot_completed 2>/dev/null | tr -d '\r')" = 1 ] && break
	if [ -n "$started" ] && ! kill -0 "$started" 2>/dev/null; then
		started=''
		fail "L'émulateur s'est arrêté au démarrage : voir $LOGS/../emulator.log"
	fi
	sleep 1
done
[ "$(adb -s "$ANDROID_SERIAL" shell getprop sys.boot_completed 2>/dev/null | tr -d '\r')" = 1 ] ||
	fail "L'émulateur n'a pas fini de démarrer en 3 minutes : voir $LOGS/../emulator.log"
if [ -z "$started" ] && [ "$running" != "$AVD" ]; then
	fail "$ANDROID_SERIAL fait tourner « $running », pas « $AVD » : choisissez un autre ANDROID_EMULATOR_PORT."
fi

# --- Instance de test ---------------------------------------------------------------------------

info "Instance de test : données d'exemple, API sur le port $API_PORT"
rm -rf "$APP_CACHE_DIR"
cd "$BACKEND"
console() { APP_DEBUG=0 "${PHP:-php}" bin/console --env=test --no-interaction "$@"; }
console doctrine:database:drop --force --if-exists --quiet
console doctrine:database:create --quiet
console doctrine:schema:create --quiet
console doctrine:fixtures:load --quiet

# --- Tests --------------------------------------------------------------------------------------

cd "$FRONTEND"
pnpm exec playwright test --config e2e/mobile/playwright.config.ts ${SPEC:+"$SPEC"}
