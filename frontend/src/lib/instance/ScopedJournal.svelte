<script lang="ts">
	/**
	 * Journal d'un lieu ou d'un évènement (FS LIEU-12, EVT-15, SEC-12), du plus récent au plus ancien.
	 * La page courante est dans l'URL (RT-06).
	 */
	import { _, locale } from 'svelte-i18n';
	import type { ScopedAuditLogEntryJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { formatDateTime } from '#lib/i18n/format.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import DataList from '#lib/ui/list/DataList.svelte';
	import { collection } from '#lib/ui/list/hydra.ts';
	import { useListState } from '#lib/ui/list/use-list-state.svelte.ts';
	import { actionLabel, entryName } from './audit.ts';

	let {
		load,
		title,
		emptyTitle,
		timeZone = undefined,
		testid
	}: {
		load: (range: { page: number; itemsPerPage: number }) => Promise<unknown>;
		/** Nom du tableau. */
		title: string;
		emptyTitle: string;
		/** Fuseau de l'évènement ; celui de l'appareil pour un lieu. */
		timeZone?: string;
		testid: string;
	} = $props();

	const list = useListState();
	const entries = createQuery(async () =>
		collection<ScopedAuditLogEntryJsonld>(
			await load({ page: list.page, itemsPerPage: list.pageSize })
		)
	);
</script>

<div data-testid={testid}>
	<DataList
		{list}
		query={entries}
		caption={title}
		columns={[
			{ key: 'date', label: $_('audit.scoped.date') },
			{ key: 'action', label: $_('audit.scoped.action') },
			{ key: 'actor', label: $_('audit.scoped.actor') }
		]}
		rowKey={(entry) => entry.id}
		searchable={false}
		{emptyTitle}
	>
		{#snippet cell(entry, column)}
			{#if column.key === 'date'}
				<time datetime={entry.occurredAt}>
					{formatDateTime(entry.occurredAt, $locale ?? DEFAULT_LOCALE, timeZone)}
				</time>
			{:else if column.key === 'action'}
				{[actionLabel(entry.action), entryName(entry.data)].filter(Boolean).join(' — ')}
			{:else}
				{entry.actorName ?? $_('audit.scoped.unknownActor')}
			{/if}
		{/snippet}
	</DataList>
</div>
