<script lang="ts" generics="T">
	/**
	 * Affiche une lecture (`createQuery`) avec ses quatre états : chargement, « non disponible hors
	 * ligne » (FS HL-02), erreur, donnée. L'état vide est décidé par la page, qui connaît sa donnée
	 * (`empty` reçoit la donnée et rend vrai si elle est vide).
	 */
	import type { Snippet } from 'svelte';
	import type { Query } from '#lib/api/query.svelte.ts';
	import OfflineUnavailable from '#lib/offline/OfflineUnavailable.svelte';
	import EmptyState from './EmptyState.svelte';
	import ErrorState from './ErrorState.svelte';
	import LoadingState from './LoadingState.svelte';

	let {
		query,
		children,
		isEmpty = undefined,
		emptyTitle = '',
		emptyText = undefined,
		emptyActions = undefined,
		loadingLabel = undefined
	}: {
		query: Query<T>;
		children: Snippet<[T]>;
		isEmpty?: (data: T) => boolean;
		emptyTitle?: string;
		emptyText?: string;
		emptyActions?: Snippet;
		loadingLabel?: string;
	} = $props();
</script>

<div aria-busy={query.loading}>
	{#if query.data !== undefined && query.error === undefined}
		{#if isEmpty?.(query.data)}
			<EmptyState title={emptyTitle} text={emptyText} actions={emptyActions} />
		{:else}
			{@render children(query.data)}
		{/if}
	{:else if query.offlineUnavailable}
		<OfflineUnavailable />
	{:else if query.error !== undefined}
		<ErrorState error={query.error} onretry={() => void query.reload()} />
	{:else}
		<LoadingState label={loadingLabel} />
	{/if}
</div>
