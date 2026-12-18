/**
 * Démarrage propre à l'application, avant toute requête (appelé par `src/routes/+layout.ts`, dans
 * Tauri seulement) : transport natif, session, fichiers, impression, bouton Retour, instance active.
 */
import { setFileSaver } from '#lib/api/files.ts';
import { setNativeInstance } from '#lib/api/http.ts';
import { createTauriTransport } from '#lib/api/tauri-transport.ts';
import { setTransport } from '#lib/api/transport.ts';
import { onNetworkChange } from '#lib/offline/network.svelte.ts';
import { setMemoScope } from '#lib/session/local-memo.ts';
import { setSessionGateway } from '#lib/session/session.svelte.ts';
import { tauriSessionGateway } from '#lib/session/tauri-gateway.ts';
import { handleBackButton } from './back-button.ts';
import { followTheme } from './bars.svelte.ts';
import { nativeFileSaver } from './files.svelte.ts';
import { instances, loadInstances, refreshActiveInstance } from './instances.svelte.ts';
import { native } from './native.ts';
import { isAndroidApp } from './platform.ts';

let started: Promise<void> | undefined;

async function start(): Promise<void> {
	setTransport(createTauriTransport(() => instances.active?.id ?? null));
	setSessionGateway(tauriSessionGateway);
	setFileSaver(nativeFileSaver);
	// La vue web d'Android ignore `window.print()` ; les pages, elles, n'ont pas à le savoir.
	window.print = () => void native.printPage(document.title).catch(() => undefined);

	await loadInstances();
	const { active } = instances;
	if (active) {
		setNativeInstance(active.origin);
		setMemoScope(active.origin);
		// Compatibilité, nom et logo peuvent avoir changé depuis la dernière fois (FS MOB-04).
		void refreshActiveInstance();
		onNetworkChange((online) => {
			if (online) void refreshActiveInstance();
		});
	}
	if (isAndroidApp()) {
		followTheme();
		await handleBackButton();
	}
}

/** Rend vrai si une instance est choisie ; sinon, seul l'écran de choix d'instance a un sens. */
export async function startNativeApp(): Promise<boolean> {
	started ??= start();
	await started;
	return instances.active !== undefined;
}
