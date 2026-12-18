<script lang="ts">
	/** Remplir une liste depuis l'évènement : bénévoles (équipe, poste), animateurs, gestionnaires. */
	import { Select, SelectItem } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { addBadgeEntriesFromSource } from '#lib/api/generated/endpoints/badge/badge.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { fetchPosts, fetchTeams } from '#lib/volunteers/api.ts';
	import FormModal from '#lib/volunteers/FormModal.svelte';
	import { postOptions } from '#lib/volunteers/options.ts';
	import { badgeErrors } from './errors.ts';
	import type { EntriesChange } from './types.ts';

	const SOURCES = ['volunteers', 'hosts', 'managers'] as const;
	type Source = (typeof SOURCES)[number];

	let {
		typeId,
		onclose,
		ondone
	}: {
		typeId: string;
		onclose: () => void;
		ondone: (change: EntriesChange) => void | Promise<void>;
	} = $props();

	const uid = $props.id();
	const workspace = useEvent();
	const query = createQuery(async () => {
		const id = workspace.id;
		const [teams, posts] = await Promise.all([fetchTeams(id), fetchPosts(id)]);
		return { teams, posts };
	});
	let source = $state<Source>('volunteers');
	/** `team:<id>`, `post:<id>` ou vide : tous les bénévoles. */
	let filter = $state('');
</script>

<FormModal
	heading={$_('badges.source.title')}
	submitLabel={$_('badges.source.submit')}
	errorText={badgeErrors.text}
	submit={async () => {
		const [kind, id] = source === 'volunteers' ? filter.split(':') : [];
		return ondone(
			await api(
				addBadgeEntriesFromSource(typeId, {
					source,
					teamId: kind === 'team' ? (id ?? null) : null,
					postId: kind === 'post' ? (id ?? null) : null
				})
			)
		);
	}}
	{onclose}
	testid="source-modal"
>
	<p>{$_('badges.source.help')}</p>
	<Select
		id="{uid}-source"
		labelText={$_('badges.source.label')}
		bind:selected={() => source, (value) => (source = value as Source)}
	>
		{#each SOURCES as value (value)}
			<SelectItem {value} text={$_(`badges.source.${value}`)} />
		{/each}
	</Select>
	{#if source === 'volunteers' && query.data}
		<Select
			id="{uid}-filter"
			labelText={$_('badges.source.filter')}
			bind:selected={() => filter, (value) => (filter = String(value))}
		>
			<SelectItem value="" text={$_('badges.source.all')} />
			{#each query.data.teams as team (team.id)}
				<SelectItem
					value={`team:${team.id}`}
					text={$_('badges.source.team', { values: { name: team.name } })}
				/>
			{/each}
			{#each postOptions(query.data.posts, query.data.teams) as post (post.value)}
				<SelectItem
					value={`post:${post.value}`}
					text={$_('badges.source.post', { values: { name: post.label } })}
				/>
			{/each}
		</Select>
	{/if}
</FormModal>
