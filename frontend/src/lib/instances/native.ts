/**
 * Commandes natives de l'application (contrat : `src-tauri/README.md`). Seul module, avec le
 * transport (`src/lib/api/tauri-transport.ts`), à appeler `invoke`. Aucune commande ne rend un jeton.
 */
import { invoke } from '@tauri-apps/api/core';
import { NativeRefusalError } from '#lib/api/errors.ts';

export type Compatibility = 'compatible' | 'client_too_old' | 'instance_too_old';

export type InlineImage = { mimeType: string; base64: string };

export type InstanceProbe = {
	baseUrl: string;
	origin: string;
	host: string;
	info: {
		name: string;
		apiVersion: string;
		minClientVersion: string;
		locales: string[];
		demo: boolean;
		logoPath: string | null;
		registrationOpen: boolean | null;
	};
	compatibility: Compatibility;
	registeredId: string | null;
	logo: InlineImage | null;
};

export type InstanceView = {
	id: string;
	name: string;
	instanceName: string;
	label: string | null;
	baseUrl: string;
	origin: string;
	host: string;
	logoPath: string | null;
	apiVersion: string;
	minClientVersion: string;
	compatibility: Compatibility;
	demo: boolean;
	active: boolean;
	loggedIn: boolean;
};

export type InstancesState = {
	activeId: string | null;
	instances: InstanceView[];
	clientVersion: string;
};

export type SessionState = {
	instanceId: string | null;
	loggedIn: boolean;
	storage: 'keyring' | 'private_file' | 'memory';
	persistent: boolean;
	pendingRevocations: number;
	/** Une session de l'instance active, fermée ici, ne l'est pas encore sur son serveur. */
	revocationPending: boolean;
};

/** Code stable d'une commande rejetée, ou `internal` si l'erreur ne vient pas de la coquille. */
export function shellErrorCode(error: unknown): string {
	const code = (error as { code?: unknown } | null | undefined)?.code;
	return typeof code === 'string' ? code : 'internal';
}

async function call<T>(command: string, args?: Record<string, unknown>): Promise<T> {
	try {
		return await invoke<T>(command, args);
	} catch (error) {
		throw new NativeRefusalError(shellErrorCode(error), { cause: error });
	}
}

export const native = {
	probeInstance: (url: string) => call<InstanceProbe>('probe_instance', { url }),
	addInstance: (url: string) => call<InstanceView>('add_instance', { url }),
	listInstances: () => call<InstancesState>('list_instances'),
	selectInstance: (instanceId: string) => call<InstancesState>('select_instance', { instanceId }),
	renameInstance: (instanceId: string, name: string) =>
		call<InstanceView>('rename_instance', { instanceId, name }),
	refreshInstance: () => call<InstanceView>('refresh_instance'),
	removeInstance: (instanceId: string) => call<InstancesState>('remove_instance', { instanceId }),
	instanceLogo: (instanceId: string) => call<InlineImage | null>('instance_logo', { instanceId }),
	sessionState: () => call<SessionState>('session_state'),
	/** Purge locale immédiate du jeton ; la révocation part dès que l'instance répond. */
	forgetSession: () => call<unknown>('logout'),
	/** Envoie les révocations en attente ; rend la main quand l'essai est terminé. */
	flushRevocations: () => call<unknown>('flush_pending_revocations'),
	saveFile: (fileName: string, mimeType: string, dataBase64: string) =>
		call<{ saved: boolean }>('save_file', { fileName, mimeType, dataBase64 }),
	shareFile: (fileName: string, mimeType: string, dataBase64: string) =>
		call<null>('share_file', { fileName, mimeType, dataBase64 }),
	setBars: (dark: boolean) => call<null>('set_bars', { dark }),
	printPage: (title: string) => call<null>('print_page', { title })
};
