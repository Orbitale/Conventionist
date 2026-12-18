<script lang="ts">
	/**
	 * Une liste de badges (FS BADGE-02 à BADGE-06) : qui y figure, ce qui est à vérifier ou à retirer,
	 * la sélection, puis le PDF affiché dans la page et téléchargé.
	 */
	import { Checkbox, Tag, TextInput } from 'carbon-components-svelte';
	import { untrack } from 'svelte';
	import { SvelteSet } from 'svelte/reactivity';
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { saveFile } from '#lib/api/files.ts';
	import {
		deduplicateBadgeEntries,
		deleteBadgeEntry,
		listBadgeEntries,
		refreshBadgeEntries
	} from '#lib/api/generated/endpoints/badge/badge.ts';
	import type { ListBadgeEntriesFlag } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import AddModal from '#lib/badges/AddModal.svelte';
	import { badgesPdf, blankPdf, fetchBadgeTypes } from '#lib/badges/api.ts';
	import BadgesPage from '#lib/badges/BadgesPage.svelte';
	import { PER_GENERATION } from '#lib/badges/entries.ts';
	import EntryModal from '#lib/badges/EntryModal.svelte';
	import { badgeErrors } from '#lib/badges/errors.ts';
	import ImportModal from '#lib/badges/ImportModal.svelte';
	import PdfPreview from '#lib/badges/PdfPreview.svelte';
	import SourceModal from '#lib/badges/SourceModal.svelte';
	import type { BadgeEntry, BadgeType, EntriesChange } from '#lib/badges/types.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { network } from '#lib/offline/network.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { confirm, notifyInfo, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import DataList from '#lib/ui/list/DataList.svelte';
	import { collection } from '#lib/ui/list/hydra.ts';
	import { useListState } from '#lib/ui/list/use-list-state.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import NotFoundNotice from '#lib/volunteers/NotFoundNotice.svelte';
	import Segmented from '#lib/volunteers/Segmented.svelte';

	const uid = $props.id();
	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}/badges`);
	const typeId = $derived(page.params.typeId ?? '');

	const types = createQuery(async () => (workspace.manager ? fetchBadgeTypes(workspace.id) : []));
	const type = $derived(types.data?.find(({ id }) => id === typeId));

	const list = useListState({ filters: ['flag'] });
	const entries = createQuery(async () => {
		const id = typeId;
		const { page: number, itemsPerPage, search, flag } = list.apiParams('search');
		return collection<BadgeEntry>(
			await api(
				listBadgeEntries(id, {
					page: Number(number),
					itemsPerPage: Number(itemsPerPage),
					...(search ? { search: String(search) } : {}),
					...(flag ? { flag: flag as ListBadgeEntriesFlag } : {})
				})
			)
		);
	});
	const reload = async () => {
		await Promise.all([types.reload(), entries.reload()]);
	};

	const describe = ({ added, removed, flagged }: EntriesChange) =>
		[
			added > 0 ? $_('badges.change.added', { values: { count: added } }) : '',
			removed > 0 ? $_('badges.change.removed', { values: { count: removed } }) : '',
			flagged > 0 ? $_('badges.change.flagged', { values: { count: flagged } }) : ''
		]
			.filter(Boolean)
			.join(' ');

	// À l'ouverture : la liste suit l'évènement (personnes parties, noms changés) — BADGE-04.
	let refreshed = '';
	$effect(() => {
		const [id, found] = [typeId, type !== undefined];
		if (!found || refreshed === id || workspace.readonly || !network.online) return;
		refreshed = id;
		untrack(() => void refresh(id));
	});
	async function refresh(id: string) {
		try {
			const change = await api(refreshBadgeEntries(id));
			const text = describe(change);
			if (!text) return;
			notifyInfo($_('badges.change.refreshed'), text);
			await reload();
		} catch (error) {
			badgeErrors.notify(error);
		}
	}

	type Modal = 'add' | 'source' | 'import';
	let modal = $state<Modal>();
	let editing = $state.raw<BadgeEntry>();
	const selected = new SvelteSet<string>();
	const shown = $derived(entries.data?.member ?? []);
	const allShown = $derived(shown.length > 0 && shown.every(({ id }) => selected.has(id)));
	const toggle = (id: string, on: boolean) => (on ? selected.add(id) : selected.delete(id));

	async function done(change: EntriesChange) {
		notifySuccess(describe(change) || $_('badges.change.none'));
		await reload();
	}

	async function remove(entry: BadgeEntry) {
		const confirmed = await confirm({
			title: $_('badges.entries.removeTitle', { values: { name: entry.name } }),
			message: $_('badges.entries.removeText'),
			danger: true,
			confirmLabel: $_('badges.entries.remove')
		});
		if (!confirmed) return;
		try {
			await api(deleteBadgeEntry(entry.id));
			selected.delete(entry.id);
			notifySuccess($_('badges.entries.removed', { values: { name: entry.name } }));
			await reload();
		} catch (error) {
			badgeErrors.notify(error);
		}
	}
	async function deduplicate() {
		try {
			await done(await api(deduplicateBadgeEntries(typeId)));
		} catch (error) {
			badgeErrors.notify(error);
		}
	}

	// ---- PDF ----
	let generating = $state<'all' | 'selection' | 'blank'>();
	let pdf = $state.raw<{ file: Blob; name: string }>();
	let pdfTitle = $state<HTMLElement>();
	let blankCount = $state('10');
	const blanks = $derived(Number(blankCount));
	const blanksValid = $derived(Number.isInteger(blanks) && blanks >= 1 && blanks <= PER_GENERATION);
	const printable = $derived((type?.entryCount ?? 0) - (type?.toRemoveCount ?? 0));

	async function generate(kind: 'all' | 'selection' | 'blank', of: BadgeType) {
		generating = kind;
		try {
			const file =
				kind === 'blank'
					? await blankPdf(of.id, blanks)
					: await badgesPdf(of.id, kind === 'selection' ? [...selected] : undefined);
			const suffix = kind === 'blank' ? `-${$_('badges.pdf.blankFile')}` : '';
			pdf = { file, name: `${workspace.event.slug}-${of.name}${suffix}.pdf` };
			// L'aperçu apparaît sous la liste : on y amène la personne.
			requestAnimationFrame(() => pdfTitle?.focus());
		} catch (error) {
			badgeErrors.notify(error);
		} finally {
			generating = undefined;
		}
	}

	const FLAGS = ['', 'to_verify', 'to_remove'] as const;
</script>

{#snippet printing(of: BadgeType)}
	<section class="printing" aria-labelledby="{uid}-print">
		<h2 id="{uid}-print">{$_('badges.pdf.title')}</h2>
		<div class="row">
			<ActionButton
				size="field"
				loading={generating === 'all'}
				disabled={generating !== undefined || printable < 1 || printable > PER_GENERATION}
				onclick={() => void generate('all', of)}
				testid="pdf-all"
			>
				{$_('badges.pdf.all', { values: { count: printable } })}
			</ActionButton>
			<ActionButton
				kind="tertiary"
				size="field"
				loading={generating === 'selection'}
				disabled={generating !== undefined || selected.size === 0 || selected.size > PER_GENERATION}
				onclick={() => void generate('selection', of)}
				testid="pdf-selection"
			>
				{$_('badges.pdf.selection', { values: { count: selected.size } })}
			</ActionButton>
			<div class="blank">
				<TextInput
					id="{uid}-blank"
					size="xl"
					type="number"
					min={1}
					max={PER_GENERATION}
					labelText={$_('badges.pdf.blankCount')}
					invalid={!blanksValid}
					invalidText={$_('badges.pdf.blankInvalid', { values: { max: PER_GENERATION } })}
					bind:value={() => blankCount, (value) => (blankCount = String(value ?? ''))}
				/>
				<ActionButton
					kind="ghost"
					size="field"
					loading={generating === 'blank'}
					disabled={generating !== undefined || !blanksValid}
					onclick={() => void generate('blank', of)}
					testid="pdf-blank"
				>
					{$_('badges.pdf.blank')}
				</ActionButton>
			</div>
		</div>
		{#if printable > PER_GENERATION || selected.size > PER_GENERATION}
			<p>{$_('badges.pdf.tooMany', { values: { max: PER_GENERATION } })}</p>
		{/if}
		{#if of.toRemoveCount > 0}<p>{$_('badges.pdf.withoutRemoved')}</p>{/if}
	</section>
{/snippet}

<BadgesPage
	title={type?.name ?? $_('badges.tab')}
	subtitle={type ? $_(`badges.kind.${type.kind}`) : undefined}
>
	{#snippet actions()}
		{#if type && !workspace.readonly}
			<AppLink to={`${base}/${type.id}/settings`} class="bx--btn bx--btn--tertiary">
				{$_('badges.type.editAction')}
			</AppLink>
		{/if}
	{/snippet}
	<QueryView query={types}>
		{#if !type}
			<NotFoundNotice />
		{:else}
			<ReadOnly>
				{@render printing(type)}
				{#if pdf}
					{const current = $derived(pdf)}
					<section class="pdf" aria-labelledby="{uid}-pdf" data-testid="pdf">
						<div class="row">
							<h2 id="{uid}-pdf" tabindex="-1" bind:this={pdfTitle}>
								{$_('badges.preview.title')}
							</h2>
							<ActionButton
								size="field"
								write={false}
								onclick={() => void saveFile(current.file, current.name)}
								testid="pdf-download"
							>
								{$_('badges.pdf.download')}
							</ActionButton>
							<ActionButton
								kind="ghost"
								size="field"
								write={false}
								onclick={() => (pdf = undefined)}
							>
								{$_('badges.preview.close')}
							</ActionButton>
						</div>
						<PdfPreview file={current.file} />
					</section>
				{/if}

				<section aria-labelledby="{uid}-entries">
					<div class="row spread">
						<h2 id="{uid}-entries">
							{$_('badges.type.count', { values: { count: type.entryCount } })}
						</h2>
						<div class="row">
							<ActionButton
								kind="tertiary"
								size="small"
								onclick={() => (modal = 'add')}
								testid="entries-add"
							>
								{$_('badges.entries.add')}
							</ActionButton>
							<ActionButton
								kind="ghost"
								size="small"
								onclick={() => (modal = 'source')}
								testid="entries-source"
							>
								{$_('badges.source.action')}
							</ActionButton>
							<ActionButton
								kind="ghost"
								size="small"
								onclick={() => (modal = 'import')}
								testid="entries-import"
							>
								{$_('badges.import.title')}
							</ActionButton>
							{#if type.entryCount > 1}
								<ActionButton
									kind="ghost"
									size="small"
									onclick={() => void deduplicate()}
									testid="entries-deduplicate"
								>
									{$_('badges.entries.deduplicate')}
								</ActionButton>
							{/if}
						</div>
					</div>
					{#if type.toVerifyCount + type.toRemoveCount > 0}
						<div class="flags">
							<Segmented
								label={$_('badges.flag.filter')}
								options={FLAGS.map((value) => ({
									value,
									label:
										value === ''
											? $_('badges.flag.all')
											: value === 'to_verify'
												? $_('badges.flag.verifyCount', {
														values: { count: type.toVerifyCount }
													})
												: $_('badges.flag.removeCount', {
														values: { count: type.toRemoveCount }
													})
								}))}
								value={FLAGS.find((value) => value === list.filters.flag) ?? ''}
								onchange={(value) => list.setFilter('flag', value)}
								testid="flag-filter"
							/>
							<p>{$_('badges.flag.help')}</p>
						</div>
					{/if}
					<div class="select-all">
						<Checkbox
							id="{uid}-all"
							labelText={$_('badges.entries.selectShown')}
							disabled={shown.length === 0}
							bind:checked={
								() => allShown,
								(on) => {
									for (const { id } of shown) toggle(id, on === true);
								}
							}
						/>
						<span role="status" data-testid="selection-count">
							{$_('badges.entries.selected', { values: { count: selected.size } })}
						</span>
						{#if selected.size > 0}
							<ActionButton
								kind="ghost"
								size="small"
								write={false}
								onclick={() => selected.clear()}
							>
								{$_('badges.entries.unselect')}
							</ActionButton>
						{/if}
					</div>
					<DataList
						{list}
						query={entries}
						caption={type.name}
						searchLabel={$_('badges.entries.search')}
						columns={[
							{ key: 'name', label: $_('badges.entries.name') },
							{ key: 'secondary', label: $_('badges.entries.secondary') }
						]}
						rowKey={(entry) => entry.id}
						emptyTitle={$_('badges.entries.empty')}
						emptyText={$_('badges.entries.emptyText')}
					>
						{#snippet cell(entry, column)}
							{#if column.key === 'name'}
								<span class="name" data-testid="badge-entry">
									<Checkbox
										id="{uid}-{entry.id}"
										labelText={entry.name}
										bind:checked={
											() => selected.has(entry.id), (on) => toggle(entry.id, on === true)
										}
									/>
									{#if entry.toRemove}
										<Tag type="red" size="sm">{$_('badges.flag.remove')}</Tag>
									{/if}
									{#if entry.toVerify}
										<Tag type="magenta" size="sm">{$_('badges.flag.verify')}</Tag>
									{/if}
								</span>
							{:else}
								{entry.secondaryLine ?? '–'}
							{/if}
						{/snippet}
						{#snippet rowActions(entry)}
							<ActionButton
								kind="ghost"
								size="small"
								onclick={() => (editing = entry)}
								testid="entry-edit"
							>
								{$_('badges.entries.editAction')}
								<span class="bx--visually-hidden">: {entry.name}</span>
							</ActionButton>
							<ActionButton
								kind="danger-tertiary"
								size="small"
								onclick={() => void remove(entry)}
								testid="entry-remove"
							>
								{$_('badges.entries.remove')}
								<span class="bx--visually-hidden">: {entry.name}</span>
							</ActionButton>
						{/snippet}
					</DataList>
				</section>
			</ReadOnly>
		{/if}
	</QueryView>
</BadgesPage>

{#if modal === 'add'}
	<AddModal {typeId} onclose={() => (modal = undefined)} ondone={done} />
{:else if modal === 'source'}
	<SourceModal {typeId} onclose={() => (modal = undefined)} ondone={done} />
{:else if modal === 'import'}
	<ImportModal {typeId} onclose={() => (modal = undefined)} ondone={done} />
{:else if editing}
	<EntryModal
		entry={editing}
		onclose={() => (editing = undefined)}
		ondone={async () => {
			notifySuccess($_('badges.entries.saved'));
			await reload();
		}}
	/>
{/if}

<style>
	section {
		margin-bottom: 2rem;
	}
	h2 {
		font-size: 1.25rem;
		font-weight: 600;
	}
	h2:focus-visible {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: 2px;
	}
	.printing {
		padding: 1rem;
		background: var(--cds-layer-01, #f4f4f4);
	}
	.printing h2 {
		margin-bottom: 0.75rem;
	}
	.printing > p,
	.flags p {
		margin-top: 0.5rem;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.row {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		align-items: flex-end;
	}
	.spread {
		align-items: center;
		justify-content: space-between;
		margin-bottom: 0.75rem;
	}
	.pdf .row {
		align-items: center;
		margin-bottom: 0.75rem;
	}
	.blank {
		display: flex;
		flex-wrap: wrap;
		align-items: flex-end;
	}
	.blank :global(.bx--form-item) {
		flex: none;
		width: 9rem;
	}
	.blank :global(.bx--text-input) {
		height: 2.5rem;
		background: var(--cds-field-02, #fff);
	}
	.flags {
		margin-bottom: 0.75rem;
	}
	.select-all {
		display: flex;
		flex-wrap: wrap;
		gap: 0 1.5rem;
		align-items: center;
		min-height: 2.5rem;
		font-size: 0.875rem;
	}
	.select-all :global(.bx--form-item) {
		flex: none;
	}
	.name {
		display: flex;
		min-width: 14rem;
		flex-wrap: wrap;
		gap: 0 0.5rem;
		align-items: center;
	}
	.name :global(.bx--form-item) {
		flex: none;
	}
</style>
