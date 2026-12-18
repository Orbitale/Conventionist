<script lang="ts">
	/**
	 * Journal d'audit de l'instance (FS INST-07, SEC-12) : consultation simple — liste paginée, la
	 * plus récente d'abord, filtres par période, type d'action et auteur, le tout dans l'URL.
	 * Lecture seule : ni export ni recherche plein texte en R1.
	 */
	import { Select, SelectItem, TextInput } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { listAuditLogs } from '#lib/api/generated/endpoints/audit-log-entry/audit-log-entry.ts';
	import type { AuditLogEntryJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { formatDateTime } from '#lib/i18n/format.ts';
	import {
		ACTION_FAMILIES,
		AUDIT_FILTERS,
		actionLabel,
		auditListParams,
		dataSummary,
		isUuid,
		objectLabel,
		shortId
	} from '#lib/instance/audit.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import DataList from '#lib/ui/list/DataList.svelte';
	import { collection } from '#lib/ui/list/hydra.ts';
	import { useListState } from '#lib/ui/list/use-list-state.svelte.ts';
	import Page from '#lib/ui/Page.svelte';

	const list = useListState({ filters: AUDIT_FILTERS });
	const entries = createQuery(() =>
		api(listAuditLogs(auditListParams(list.apiParams()))).then((data) =>
			collection<AuditLogEntryJsonld>(data)
		)
	);

	// Un code d'action précis venu de l'URL reste sélectionnable, en plus des familles.
	const actionOptions = $derived.by(() => {
		const current = list.filters.action;
		const values: string[] = [...ACTION_FAMILIES];
		if (current && !values.includes(current)) values.push(current);
		return values.map((value) => ({ value, label: actionLabel(value) }));
	});

	const actorFilter = $derived(isUuid(list.filters.actor) ? list.filters.actor : undefined);
	/** Nom de l'auteur filtré, s'il figure dans la page affichée. */
	const actorName = $derived(
		entries.data?.member.find((entry) => entry.actorId === actorFilter)?.actorName ?? undefined
	);

	/** Carbon émet `change` avec la valeur saisie en détail (`AAAA-MM-JJ`, ou vide). */
	function setDay(name: 'from' | 'to', event: CustomEvent<string | number | null>) {
		list.setFilter(name, String(event.detail ?? ''));
	}
</script>

<Page
	title={$_('instance.audit.title')}
	subtitle={$_('instance.audit.intro')}
	breadcrumb={[
		{ label: $_('instance.title'), to: '/manage/instance' },
		{ label: $_('instance.audit.title') }
	]}
>
	{#if actorFilter}
		<p class="actor-filter" data-testid="audit-actor-filter">
			<span>
				{$_('instance.audit.filters.actor')}
				<AppLink to={`/manage/instance/users/${actorFilter}`} class="bx--link">
					{actorName ?? $_('instance.audit.unknownActor', { values: { id: shortId(actorFilter) } })}
				</AppLink>
			</span>
			<ActionButton
				kind="ghost"
				size="small"
				write={false}
				onclick={() => list.setFilter('actor', '')}
				testid="audit-actor-clear"
			>
				{$_('instance.audit.filters.actorRemove')}
			</ActionButton>
		</p>
	{/if}

	<DataList
		{list}
		query={entries}
		caption={$_('instance.audit.title')}
		searchable={false}
		emptyTitle={$_('instance.audit.empty')}
		rowKey={(entry) => entry.id}
		columns={[
			{ key: 'date', label: $_('instance.audit.columns.date') },
			{ key: 'action', label: $_('instance.audit.columns.action') },
			{ key: 'actor', label: $_('instance.audit.columns.actor') },
			{ key: 'object', label: $_('instance.audit.columns.object') },
			{ key: 'address', label: $_('instance.audit.columns.address') },
			{ key: 'details', label: $_('instance.audit.columns.details') }
		]}
	>
		{#snippet filters()}
			<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
			<TextInput
				type="date"
				size="xl"
				labelText={$_('instance.audit.filters.from')}
				value={list.filters.from ?? ''}
				max={list.filters.to}
				data-testid="audit-filter-from"
				on:change={(event) => setDay('from', event)}
			/>
			<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
			<TextInput
				type="date"
				size="xl"
				labelText={$_('instance.audit.filters.to')}
				value={list.filters.to ?? ''}
				min={list.filters.from}
				data-testid="audit-filter-to"
				on:change={(event) => setDay('to', event)}
			/>
			<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
			<Select
				size="xl"
				labelText={$_('instance.audit.filters.action')}
				selected={list.filters.action ?? ''}
				data-testid="audit-filter-action"
				on:update={(event) => list.setFilter('action', String(event.detail ?? ''))}
			>
				<SelectItem value="" text={$_('ui.list.allValues')} />
				{#each actionOptions as option (option.value)}
					<SelectItem value={option.value} text={option.label} />
				{/each}
			</Select>
		{/snippet}
		{#snippet cell(entry, column)}
			{#if column.key === 'date'}
				<time datetime={entry.occurredAt}>{formatDateTime(entry.occurredAt, $locale ?? 'fr')}</time>
				{#if entry.occurrences > 1}
					<span
						class="occurrences"
						title={$_('instance.audit.occurrencesHelp', { values: { count: entry.occurrences } })}
					>
						{$_('instance.audit.occurrences', { values: { count: entry.occurrences } })}
					</span>
				{/if}
			{:else if column.key === 'action'}
				<span data-testid="audit-action" data-action={entry.action}>
					{actionLabel(entry.action)}
				</span>
			{:else if column.key === 'actor'}
				{#if entry.actorId && entry.actorId !== actorFilter}
					<button
						type="button"
						class="bx--link actor"
						title={$_('instance.audit.filters.actorFilter', {
							values: { name: entry.actorName ?? shortId(entry.actorId) }
						})}
						onclick={() => list.setFilter('actor', entry.actorId ?? '')}
						data-testid="audit-actor"
					>
						{entry.actorName ?? shortId(entry.actorId)}
					</button>
				{:else}
					{entry.actorName ?? $_('instance.audit.anonymous')}
				{/if}
			{:else if column.key === 'object'}
				{#if entry.objectType}
					{objectLabel(entry.objectType)}
					{#if entry.objectId && entry.objectType === 'user'}
						<AppLink
							to={`/manage/instance/users/${entry.objectId}`}
							class="bx--link object"
							title={entry.objectId}
						>
							{shortId(entry.objectId)}
						</AppLink>
					{:else if entry.objectId}
						<span title={entry.objectId}>{shortId(entry.objectId)}</span>
					{/if}
				{:else}
					—
				{/if}
			{:else if column.key === 'address'}
				{entry.clientAddress ?? '—'}
			{:else}
				<ul class="details">
					{#each dataSummary(entry.data) as [key, value] (key)}
						<li><span class="key">{key}</span> : {value}</li>
					{:else}
						<li>—</li>
					{/each}
				</ul>
			{/if}
		{/snippet}
	</DataList>
</Page>

<style>
	.actor-filter {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1rem;
		align-items: center;
		margin-bottom: 1rem;
	}
	.actor-filter :global(a),
	:global(a.object) {
		display: inline-block;
		min-height: 1.5rem;
	}
	.actor {
		/* Vrai bouton à l'apparence d'un lien ; cible d'au moins 24 px de haut (WCAG 2.5.8). */
		min-height: 1.5rem;
		padding: 0;
		border: 0;
		background: none;
		font: inherit;
		text-align: start;
		text-decoration: underline;
		cursor: pointer;
	}
	.occurrences {
		margin-inline-start: 0.5rem;
		color: var(--cds-text-secondary, #525252);
		white-space: nowrap;
	}
	.details {
		margin: 0;
		font-size: 0.875rem;
	}
	.key {
		color: var(--cds-text-secondary, #525252);
	}
</style>
