<script lang="ts">
	/**
	 * Provisoire (socle) : lit `GET /api/instance` par le client généré, avec les états du socle
	 * (chargement, erreur, « non disponible hors ligne », cache). Sert de modèle de lecture et de
	 * support aux tests hors ligne ; à retirer quand les vraies pages existeront.
	 */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { getInstance } from '#lib/api/generated/endpoints/instance/instance.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import QueryView from './states/QueryView.svelte';

	const query = createQuery(() => api(getInstance()));
</script>

<QueryView {query} loadingLabel={$_('common.instance.loading')}>
	{#snippet children(value)}
		<dl data-testid="instance">
			<dt>{$_('common.instance.name')}</dt>
			<dd data-testid="instance-name">{value.name}</dd>
			<dt>{$_('common.instance.version')}</dt>
			<dd data-testid="instance-version">{value.version}</dd>
			<dt>{$_('common.instance.locales')}</dt>
			<dd>{value.locales.join(', ')}</dd>
			<dt>{$_('common.instance.demo')}</dt>
			<dd>{value.demo ? $_('common.instance.yes') : $_('common.instance.no')}</dd>
		</dl>
	{/snippet}
</QueryView>

<style>
	dl {
		display: grid;
		grid-template-columns: max-content 1fr;
		gap: 0.5rem 1.5rem;
		margin-block: 1rem;
	}
	dt {
		font-weight: 600;
	}
</style>
