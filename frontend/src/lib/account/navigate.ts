import { get } from 'svelte/store';
import { locale } from 'svelte-i18n';
import { goto } from '$app/navigation';
import { DEFAULT_LOCALE, localizePath } from '#lib/i18n/index.ts';

/** Va à une page interne (`to` sans préfixe de langue) dans la langue courante. */
export function navigate(to: string, options: { replaceState?: boolean } = {}): Promise<void> {
	const path = localizePath(get(locale) ?? DEFAULT_LOCALE, to);
	// eslint-disable-next-line svelte/no-navigation-without-resolve -- chemin interne préfixé par la langue
	return goto(path, options);
}
