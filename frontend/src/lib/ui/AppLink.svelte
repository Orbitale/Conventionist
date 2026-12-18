<script lang="ts">
	/**
	 * Lien interne : `to` est un chemin SANS préfixe de langue (`/manage/venues`), le préfixe de la
	 * langue courante est ajouté ici. C'est le seul endroit où un `href` interne est construit à la
	 * main ; les pages n'ont donc pas à désactiver la règle `svelte/no-navigation-without-resolve`.
	 */
	import type { Snippet } from 'svelte';
	import type { HTMLAnchorAttributes } from 'svelte/elements';
	import { locale } from 'svelte-i18n';
	import { DEFAULT_LOCALE, localizePath } from '#lib/i18n/index.ts';

	let {
		to,
		children,
		current = false,
		...rest
	}: Omit<HTMLAnchorAttributes, 'href'> & {
		to: string;
		children: Snippet;
		/** Vrai si le lien désigne la page courante (`aria-current="page"`). */
		current?: boolean;
	} = $props();
</script>

<!-- eslint-disable svelte/no-navigation-without-resolve -- chemin interne préfixé par la langue -->
<a
	href={localizePath($locale ?? DEFAULT_LOCALE, to)}
	aria-current={current ? 'page' : undefined}
	{...rest}
>
	{@render children()}
</a>
<!-- eslint-enable svelte/no-navigation-without-resolve -->
