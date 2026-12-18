import { goto } from '$app/navigation';
import { page } from '$app/state';
import { localizePath } from '#lib/i18n/index.ts';

/** Va à un chemin de l'application, dans la langue de la page courante. */
export function navigate(path: string, options: { replace?: boolean } = {}): Promise<void> {
	// eslint-disable-next-line svelte/no-navigation-without-resolve -- chemin préfixé par la langue
	return goto(localizePath(page.params.locale ?? 'fr', path), {
		replace: options.replace ?? false
	});
}

/** Change les paramètres de l'URL courante sans perdre la position ni le focus. */
export function setParams(
	changes: Record<string, string | undefined>,
	{ replace = true }: { replace?: boolean } = {}
): Promise<void> {
	const url = new URL(page.url.href);
	for (const [name, value] of Object.entries(changes)) {
		if (value) url.searchParams.set(name, value);
		else url.searchParams.delete(name);
	}
	// eslint-disable-next-line svelte/no-navigation-without-resolve -- même page, autres paramètres
	return goto(url.pathname + url.search, { replace, reset: false });
}
