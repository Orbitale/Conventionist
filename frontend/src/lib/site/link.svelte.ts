/**
 * Page ouverte par un lien signé reçu par e-mail (SEC-17). Le jeton est lu dans le fragment, retiré
 * aussitôt de la barre d'adresse, gardé en mémoire le temps de la page, envoyé uniquement dans le
 * corps des requêtes : ni URL, ni historique, ni stockage.
 */
import { untrack } from 'svelte';
import { ValidationError } from '#lib/api/errors.ts';
import { translate } from '#lib/i18n/index.ts';
import { publicErrorText } from './errors.ts';
import { tokenFromHash } from './link-token.ts';

export type LinkPage<T> = {
	readonly token: string | undefined;
	readonly data: T | undefined;
	/** Lecture initiale en cours. */
	readonly loading: boolean;
	/** Message d'échec de la lecture (lien invalide, réseau…). */
	readonly failure: string | undefined;
	readonly busy: boolean;
	/** Message d'échec de la dernière action. */
	readonly actionError: string | undefined;
	/** Exécute une action et remplace la donnée par sa réponse ; rend vrai si elle a réussi. */
	run(action: (token: string) => Promise<T>): Promise<boolean>;
	set(data: T): void;
	retry(): void;
};

export function createLinkPage<T>(view?: (token: string) => Promise<T>): LinkPage<T> {
	let token = $state(typeof location === 'undefined' ? undefined : tokenFromHash(location.hash));
	let data = $state.raw<T | undefined>();
	let loading = $state(false);
	let failure = $state<string>();
	let busy = $state(false);
	let actionError = $state<string>();

	function hide() {
		if (location.hash) {
			history.replaceState(history.state, '', location.pathname + location.search);
		}
	}

	async function load() {
		if (!token || !view) return;
		loading = true;
		failure = undefined;
		try {
			data = await view(token);
		} catch (error) {
			// Jeton tronqué ou mal recopié : l'API répond 422, la personne lit « lien incorrect ».
			failure =
				error instanceof ValidationError
					? translate('public.link.invalid')
					: publicErrorText(error);
		} finally {
			loading = false;
		}
	}

	$effect(() => {
		hide();
		untrack(() => void load());
		// Un autre lien du même type ouvert dans le même onglet.
		const onhashchange = () => {
			const next = tokenFromHash(location.hash);
			if (!next) return;
			token = next;
			data = undefined;
			actionError = undefined;
			hide();
			void load();
		};
		window.addEventListener('hashchange', onhashchange);
		return () => window.removeEventListener('hashchange', onhashchange);
	});

	return {
		get token() {
			return token;
		},
		get data() {
			return data;
		},
		get loading() {
			return loading;
		},
		get failure() {
			return failure;
		},
		get busy() {
			return busy;
		},
		get actionError() {
			return actionError;
		},
		async run(action) {
			if (!token || busy) return false;
			busy = true;
			actionError = undefined;
			try {
				data = await action(token);
				return true;
			} catch (error) {
				actionError = publicErrorText(error);
				return false;
			} finally {
				busy = false;
			}
		},
		set(next) {
			data = next;
		},
		retry: () => void load()
	};
}
