<script lang="ts">
	/** Démonstration : aucun e-mail ne part, l'API donne le lien qu'il aurait contenu. */
	import { _ } from 'svelte-i18n';

	let { href }: { href: string | null | undefined } = $props();

	// Même origine seulement : on garde le chemin et le fragment.
	const local = $derived.by(() => {
		if (!href) return undefined;
		try {
			const url = new URL(href, location.origin);
			return /^https?:$/.test(url.protocol) ? url.pathname + url.hash : undefined;
		} catch {
			return undefined;
		}
	});
</script>

{#if local}
	<p>
		<!-- eslint-disable-next-line svelte/no-navigation-without-resolve -- chemin complet donné par l'API -->
		<a class="bx--link" href={local} data-testid="demo-link">{$_('public.demoLink')}</a>
	</p>
{/if}
