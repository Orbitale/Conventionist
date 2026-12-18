<script lang="ts">
	/** Listes de badges de l'évènement (FS BADGE-01) : fournies et libres, et ce qui reste à vérifier. */
	import WarningAlt from 'carbon-icons-svelte/lib/WarningAlt.svelte';
	import { _ } from 'svelte-i18n';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { fetchBadgeTypes } from '#lib/badges/api.ts';
	import BadgeFace from '#lib/badges/BadgeFace.svelte';
	import BadgesPage from '#lib/badges/BadgesPage.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { navigate } from '#lib/events/navigate.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}/badges`);
	const query = createQuery(async () => (workspace.manager ? fetchBadgeTypes(workspace.id) : []));
</script>

<BadgesPage title={$_('badges.title')}>
	{#snippet actions()}
		{#if !workspace.readonly}
			<ActionButton onclick={() => void navigate(`${base}/new`)}>
				{$_('badges.type.new')}
			</ActionButton>
		{/if}
	{/snippet}
	<p class="intro">{$_('badges.intro')}</p>
	<QueryView {query} isEmpty={(types) => types.length === 0} emptyTitle={$_('badges.empty')}>
		{#snippet children(types)}
			<ul data-testid="badge-types">
				{#each types as type (type.id)}
					<li data-testid="badge-type" data-kind={type.kind}>
						<BadgeFace
							label={type.printedLabel}
							color={type.color}
							format={type.format}
							logoId={type.logoId}
							name={$_('badges.type.sampleName')}
							small
						/>
						<div>
							<h2><AppLink to={`${base}/${type.id}`}>{type.name}</AppLink></h2>
							<p>{$_('badges.type.count', { values: { count: type.entryCount } })}</p>
							<p class="meta">{$_(`badges.kind.${type.kind}`)}</p>
							{#if type.toVerifyCount + type.toRemoveCount > 0}
								<p class="flag">
									<WarningAlt size={16} aria-hidden="true" />
									{[
										type.toVerifyCount > 0
											? $_('badges.flag.verifyCount', { values: { count: type.toVerifyCount } })
											: '',
										type.toRemoveCount > 0
											? $_('badges.flag.removeCount', { values: { count: type.toRemoveCount } })
											: ''
									]
										.filter(Boolean)
										.join(' · ')}
								</p>
							{/if}
						</div>
					</li>
				{/each}
			</ul>
		{/snippet}
	</QueryView>
</BadgesPage>

<style>
	.intro {
		max-width: 44rem;
		margin-bottom: 1.5rem;
		color: var(--cds-text-secondary, #525252);
	}
	ul {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(min(100%, 22rem), 1fr));
		gap: 1rem;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		position: relative;
		display: flex;
		gap: 1rem;
		align-items: center;
		padding: 1rem;
		border: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	li:hover {
		background: var(--cds-layer-hover, #e8e8e8);
	}
	li > div:last-child {
		min-width: 0;
		overflow-wrap: anywhere;
	}
	h2 {
		font-size: 1.125rem;
		font-weight: 600;
	}
	h2 :global(a) {
		color: var(--cds-link-primary, #0f62fe);
	}
	li:hover h2 :global(a) {
		color: var(--cds-link-primary-hover, #0043ce);
	}
	/* Toute la carte mène à la liste, sans lien répété. */
	h2 :global(a)::after {
		position: absolute;
		inset: 0;
		content: '';
	}
	h2 :global(a:focus-visible) {
		outline: none;
	}
	h2 :global(a:focus-visible)::after {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: -2px;
	}
	.meta,
	.flag {
		font-size: 0.875rem;
	}
	.meta {
		color: var(--cds-text-secondary, #525252);
	}
	.flag {
		display: flex;
		gap: 0.25rem;
		align-items: center;
	}
</style>
