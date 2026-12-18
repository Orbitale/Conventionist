export type ThemeMode = 'auto' | 'light' | 'dark';

export const THEME_MODES: readonly ThemeMode[] = ['auto', 'light', 'dark'];

const STORAGE_KEY = 'conventionist:theme';

function stored(): ThemeMode {
	if (typeof localStorage === 'undefined') {
		return 'auto';
	}
	const value = localStorage.getItem(STORAGE_KEY);
	return value === 'light' || value === 'dark' ? value : 'auto';
}

/** Colour theme (Bootstrap `data-bs-theme`), `auto` follows the OS preference (see `app.html`). */
export const theme: { mode: ThemeMode } = $state({ mode: stored() });

export function resolveTheme(mode: ThemeMode, prefersDark: boolean): 'light' | 'dark' {
	return mode === 'auto' ? (prefersDark ? 'dark' : 'light') : mode;
}

function prefersDark(): boolean {
	return typeof window !== 'undefined' && typeof window.matchMedia === 'function'
		? window.matchMedia('(prefers-color-scheme: dark)').matches
		: false;
}

export function applyTheme(): void {
	if (typeof document !== 'undefined') {
		document.documentElement.setAttribute('data-bs-theme', resolveTheme(theme.mode, prefersDark()));
	}
}

export function setTheme(mode: ThemeMode): void {
	theme.mode = mode;
	if (typeof localStorage !== 'undefined') {
		if (mode === 'auto') {
			localStorage.removeItem(STORAGE_KEY);
		} else {
			localStorage.setItem(STORAGE_KEY, mode);
		}
	}
	applyTheme();
}
