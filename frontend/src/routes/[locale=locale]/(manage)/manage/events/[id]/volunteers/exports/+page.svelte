<script lang="ts">
	/**
	 * Exports (FS BENO-12) : fichiers CSV de l'API, et feuilles à imprimer (émargement par créneau,
	 * planning de chaque personne) d'un jour ou d'un poste, mises en page par le navigateur.
	 */
	import { Select, SelectItem } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { saveFile } from '#lib/api/files.ts';
	import {
		exportEventVolunteers,
		exportVolunteerPlanning
	} from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { setParams } from '#lib/events/navigate.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import DayPicker from '#lib/schedule/DayPicker.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { fetchAssignments } from '#lib/volunteers/api.ts';
	import { volunteerErrors } from '#lib/volunteers/errors.ts';
	import { whenText } from '#lib/volunteers/format.ts';
	import Segmented from '#lib/volunteers/Segmented.svelte';
	import {
		printable,
		sheetDays,
		sheetPosts,
		sheetsOf,
		type SheetMode
	} from '#lib/volunteers/sheets.ts';
	import VolunteersPage from '#lib/volunteers/VolunteersPage.svelte';

	const workspace = useEvent();
	const uid = $props.id();
	const zone = $derived(workspace.summary.timezone);
	const lang = $derived($locale ?? DEFAULT_LOCALE);

	const FILES = {
		people: () => api(exportEventVolunteers(workspace.id)),
		volunteer: () => api(exportVolunteerPlanning(workspace.id, { groupBy: 'volunteer' })),
		post: () => api(exportVolunteerPlanning(workspace.id, { groupBy: 'post' }))
	};
	type File = keyof typeof FILES;
	let busy = $state<File>();

	async function download(name: File) {
		busy = name;
		try {
			const file: unknown = await FILES[name]();
			await saveFile(
				file as Blob,
				`${workspace.event.slug}-${$_(`volunteers.exports.file.${name}`)}.csv`
			);
		} catch (error) {
			volunteerErrors.notify(error);
		} finally {
			busy = undefined;
		}
	}

	const params = $derived(page.url.searchParams);
	const sheet = $derived<SheetMode>(params.get('sheet') === 'volunteer' ? 'volunteer' : 'post');
	const query = createQuery(async () => {
		const id = workspace.id;
		return workspace.manager ? printable(await fetchAssignments(id)) : [];
	});
	const all = $derived(query.data ?? []);
	const days = $derived(sheetDays(all, zone));
	const posts = $derived(sheetPosts(all));
	/** Un jour ou un poste inconnu dans l'adresse ne filtre rien. */
	const day = $derived(days.find((value) => value === params.get('day')) ?? '');
	const postId = $derived(posts.find(({ id }) => id === params.get('post'))?.id ?? '');
	const sheets = $derived(sheetsOf(all, { mode: sheet, day, postId }, zone, lang));
</script>

<VolunteersPage title={$_('volunteers.exports.title')} managerOnly>
	<section class="screen" aria-labelledby="csv-title">
		<h2 id="csv-title">{$_('volunteers.exports.csv')}</h2>
		<p>{$_('volunteers.exports.csvHelp')}</p>
		<ul>
			{#each Object.keys(FILES) as File[] as name (name)}
				<li>
					<span>
						<strong>{$_(`volunteers.exports.${name}`)}</strong>
						<span class="meta">{$_(`volunteers.exports.${name}Help`)}</span>
					</span>
					<ActionButton
						kind="tertiary"
						size="small"
						write={false}
						loading={busy === name}
						onclick={() => void download(name)}
						testid="export-{name}"
					>
						{$_('volunteers.exports.download')}
						<span class="bx--visually-hidden">: {$_(`volunteers.exports.${name}`)}</span>
					</ActionButton>
				</li>
			{/each}
		</ul>
	</section>
	<section aria-labelledby="print-title">
		<div class="screen">
			<h2 id="print-title">{$_('volunteers.exports.print')}</h2>
			<p>{$_('volunteers.exports.printHelp')}</p>
			<div class="toolbar">
				<Segmented
					label={$_('volunteers.exports.sheet')}
					options={[
						{ value: 'post', label: $_('volunteers.exports.sheetPost') },
						{ value: 'volunteer', label: $_('volunteers.exports.sheetVolunteer') }
					]}
					value={sheet}
					onchange={(next) => void setParams({ sheet: next === 'post' ? undefined : next })}
				/>
				<ActionButton
					size="field"
					write={false}
					disabled={sheets.length === 0}
					onclick={() => window.print()}
				>
					{$_('volunteers.exports.printAction')}
				</ActionButton>
			</div>
			{#if all.length > 0}
				<div class="toolbar" data-testid="sheet-filters">
					<DayPicker
						{days}
						value={day}
						allLabel={$_('volunteers.exports.allDays')}
						onchange={(next) => void setParams({ day: next || undefined })}
					/>
					<div class="post">
						<Select
							id="{uid}-post"
							labelText={$_('volunteers.exports.filterPost')}
							bind:selected={
								() => postId, (next) => void setParams({ post: String(next) || undefined })
							}
						>
							<SelectItem value="" text={$_('volunteers.exports.allPosts')} />
							{#each posts as post (post.id)}<SelectItem value={post.id} text={post.name} />{/each}
						</Select>
					</div>
				</div>
			{/if}
		</div>
		<QueryView
			{query}
			isEmpty={(items) => items.length === 0}
			emptyTitle={$_('volunteers.exports.empty')}
		>
			{#if sheets.length === 0}<p role="status">{$_('volunteers.exports.noMatch')}</p>{/if}
			<div class="sheets" data-testid="sheets">
				{#each sheets as { key, title, items } (key)}
					<table>
						<caption>{title}</caption>
						<thead>
							<tr>
								{#if sheet === 'post'}
									<th scope="col">{$_('volunteers.people.name')}</th>
									<th scope="col">{$_('volunteers.exports.arrival')}</th>
									<th scope="col">{$_('volunteers.exports.departure')}</th>
									<th scope="col">{$_('volunteers.exports.signature')}</th>
								{:else}
									<th scope="col">{$_('volunteers.exports.when')}</th>
									<th scope="col">{$_('volunteers.shift.post')}</th>
								{/if}
							</tr>
						</thead>
						<tbody>
							{#each items as item (item.id)}
								<tr>
									{#if sheet === 'post'}
										<th scope="row">{item.volunteerName}</th>
										<td></td><td></td><td></td>
									{:else}
										<th scope="row">{whenText(item, zone, lang)}</th>
										<td>{item.postName}</td>
									{/if}
								</tr>
							{/each}
						</tbody>
					</table>
				{/each}
			</div>
		</QueryView>
	</section>
</VolunteersPage>

<style>
	section {
		max-width: 60rem;
		margin-bottom: 2.5rem;
	}
	h2 {
		margin-bottom: 0.25rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	p,
	.meta {
		color: var(--cds-text-secondary, #525252);
	}
	ul {
		margin: 1rem 0 0;
		padding: 0;
		border-top: 1px solid var(--cds-border-subtle, #c6c6c6);
		list-style: none;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1rem;
		align-items: center;
		justify-content: space-between;
		padding-block: 0.75rem;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.meta {
		display: block;
		font-size: 0.875rem;
	}
	.toolbar {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem;
		align-items: center;
		justify-content: space-between;
		margin-block: 1rem;
	}
	.post {
		flex: 0 1 18rem;
	}
	table {
		width: 100%;
		margin-bottom: 1.5rem;
		border-collapse: collapse;
		table-layout: fixed;
	}
	caption {
		padding-block: 0.5rem;
		font-weight: 600;
		text-align: start;
	}
	th,
	td {
		padding: 0.5rem;
		border: 1px solid var(--cds-border-subtle, #c6c6c6);
		font-size: 0.875rem;
		text-align: start;
		overflow-wrap: anywhere;
	}
	thead th {
		font-weight: 600;
	}
	tbody th {
		font-weight: 400;
	}
	@media print {
		.screen {
			display: none;
		}
		table {
			break-inside: avoid;
		}
		th,
		td {
			border-color: #000;
			color: #000;
		}
	}
</style>
