/**
 * Thème Carbon clair (`white`) ou sombre (`g100`), mémorisé sur l'appareil (FS P-7).
 * Sans choix mémorisé, on suit la préférence du système.
 */
export const THEMES = ['white', 'g100'] as const;
export type Theme = (typeof THEMES)[number];

const STORAGE_KEY = 'conventionist:theme';
/** Clé lue par l'`AdminLayout` de SvelteAdmin : tenue à jour pour qu'il n'impose pas son thème. */
const SVELTE_ADMIN_KEY = 'svelte-admin-carbon-theme';

function isTheme(value: unknown): value is Theme {
	return (THEMES as readonly unknown[]).includes(value);
}

function stored(): Theme | undefined {
	try {
		const value = globalThis.localStorage?.getItem(STORAGE_KEY);
		return isTheme(value) ? value : undefined;
	} catch {
		return undefined;
	}
}

function systemTheme(): Theme {
	return typeof matchMedia === 'function' && matchMedia('(prefers-color-scheme: dark)').matches
		? 'g100'
		: 'white';
}

const state = $state<{ current: Theme }>({ current: 'white' });

export const theme = {
	get current(): Theme {
		return state.current;
	},
	get dark(): boolean {
		return state.current === 'g100';
	}
};

function apply(next: Theme): void {
	state.current = next;
	if (typeof document !== 'undefined') {
		document.documentElement.setAttribute('theme', next);
		document.documentElement.style.colorScheme = next === 'g100' ? 'dark' : 'light';
	}
}

/** À appeler au démarrage : applique le thème mémorisé, sinon celui du système. */
export function initTheme(): void {
	const initial = stored() ?? systemTheme();
	apply(initial);
	try {
		// SvelteAdmin réapplique « son » thème mémorisé à chaque montage : on l'aligne.
		globalThis.localStorage?.setItem(SVELTE_ADMIN_KEY, initial);
	} catch {
		// Stockage indisponible.
	}
}

export function setTheme(next: Theme): void {
	apply(next);
	try {
		globalThis.localStorage?.setItem(STORAGE_KEY, next);
		globalThis.localStorage?.setItem(SVELTE_ADMIN_KEY, next);
	} catch {
		// Stockage indisponible : le thème ne vaut que pour cette page.
	}
}

export function toggleTheme(): void {
	setTheme(state.current === 'g100' ? 'white' : 'g100');
}
