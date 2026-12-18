<script lang="ts">
	/**
	 * Espace « Instance » (FS §4.2) : réservé au super-administrateur dont le second facteur est
	 * actif (CPT-10). Tout autre compte voit la page « accès refusé » (CPT-09) ; l'API refuse de
	 * toute façon chaque opération (SEC-11).
	 */
	import type { Snippet } from 'svelte';
	import RequireRight from '#lib/session/RequireRight.svelte';

	let { children }: { children: Snippet } = $props();
</script>

<RequireRight right="instance">
	{@render children()}
</RequireRight>
