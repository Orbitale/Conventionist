<script lang="ts">
	/**
	 * Lien « Voir sur le plan » d'un emplacement. Rien n'est affiché s'il ne figure sur aucun plan :
	 * jamais de lien vers une page vide.
	 */
	import { _ } from 'svelte-i18n';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { findPlace, planPath, type EventPlaces } from './place.ts';

	let {
		slug,
		places,
		locationId,
		name
	}: {
		slug: string;
		/** Absent tant que les plans ne sont pas lus. */
		places: EventPlaces | undefined;
		locationId: string | null | undefined;
		/** Nom de l'emplacement : distingue ce lien des autres pour un lecteur d'écran. */
		name: string;
	} = $props();

	const place = $derived(
		places && locationId ? findPlace(places.maps, places.locations, locationId) : undefined
	);
</script>

{#if place}
	<AppLink
		to={planPath(slug, place.map.id, place.locationId)}
		class="bx--link"
		data-testid="place-link"
	>
		{$_('site.maps.see')}<span class="bx--visually-hidden">&nbsp;: {name}</span>
	</AppLink>
{/if}
