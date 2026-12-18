/**
 * Démarrage de l'application, appelé une fois par la mise en page racine : thème, état réseau et
 * sonde, expiration du cache, session, informations d'instance, service worker, préchargement.
 */
import { NativeRefusalError } from '#lib/api/errors.ts';
import { http } from '#lib/api/http.ts';
import { loadInstance } from '#lib/api/instance.svelte.ts';
import { expireEntries } from '#lib/offline/cache.ts';
import { isOnline, onNetworkChange, startNetworkMonitor } from '#lib/offline/network.svelte.ts';
import { runAudiencePreloads, type PreloadAudience } from '#lib/offline/preload.svelte.ts';
import { registerServiceWorker } from '#lib/offline/service-worker.ts';
import { resetCacheUsage } from '#lib/offline/usage.svelte.ts';
import { translate } from '#lib/i18n/index.ts';
import { notifyWarning } from '#lib/ui/feedback.svelte.ts';
import { initTheme } from '#lib/ui/theme.svelte.ts';
import { onSessionChange, session, startSession } from './session.svelte.ts';

/** Sonde réseau : `GET /api/instance` sans passer par le cache ; vrai si une réponse HTTP arrive. */
async function probe(): Promise<boolean> {
	try {
		await http('/api/instance', { method: 'GET', offlineCache: 'skip' });
		return true;
	} catch (error) {
		// Application : refus de la coquille (aucune instance choisie…), le réseau n'est pas en cause.
		return error instanceof NativeRefusalError;
	}
}

/** Préchargement du compte (FS HL-05 b, c) : seulement si son cache hors ligne est actif. */
function preloadForAccount(): void {
	if (!session.authenticated || !session.personalDevice || !isOnline()) return;
	const audiences: PreloadAudience[] = session.can('manage') ? ['account', 'manager'] : ['account'];
	void runAudiencePreloads(audiences);
}

export function startApp(): () => void {
	initTheme();
	const stopMonitor = startNetworkMonitor(probe);
	// Les entrées non rafraîchies depuis plus de 7 jours sont supprimées au démarrage (FS HL-02).
	void expireEntries();

	const stopSession = onSessionChange((event) => {
		if (event === 'login' || event === 'restored') preloadForAccount();
		if (event === 'expired') notifyWarning(translate('session.expired'));
	});
	const stopNetwork = onNetworkChange((online) => {
		if (!online) return;
		// Retour du réseau : les lectures sont réémises (createQuery), le préchargement repart.
		resetCacheUsage();
		void loadInstance(true);
		preloadForAccount();
	});

	void startSession().then(preloadForAccount);
	void loadInstance();
	void registerServiceWorker();

	return () => {
		stopMonitor();
		stopSession();
		stopNetwork();
	};
}
