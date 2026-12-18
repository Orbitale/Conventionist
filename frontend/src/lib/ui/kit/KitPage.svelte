<script lang="ts" module>
	import { addMessages } from 'svelte-i18n';
	import en from './en.json';
	import fr from './fr.json';

	// Textes chargés avec la page seulement : absents du site publié, comme elle.
	addMessages('fr', { kit: fr });
	addMessages('en', { kit: en });
</script>

<script lang="ts">
	/**
	 * VITRINE DU SOCLE (provisoire, non liée au menu) : chaque brique de `src/lib/ui/` en situation,
	 * devant l'API simulée `/api/_kit/…`. Sert de modèle aux chantiers F1 à F6 et de support aux
	 * tests de bout en bout du socle (`e2e/shell.spec.ts`, `e2e/offline.spec.ts`). Absente du site
	 * publié (`__KIT_PAGE__`, voir `vite.config.ts`).
	 */
	import { Select, SelectItem, Toggle } from 'carbon-components-svelte';
	import Add from 'carbon-icons-svelte/lib/Add.svelte';
	import { _ } from 'svelte-i18n';
	import ApiImage from '#lib/api/ApiImage.svelte';
	import { api } from '#lib/api/errors.ts';
	import { saveFile } from '#lib/api/files.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import type { KitItem } from '#lib/api/simulation.ts';
	import ExternalLink from '#lib/session/ExternalLink.svelte';
	import { withReauthentication } from '#lib/session/reauth.svelte.ts';
	import RichText from '#lib/session/RichText.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import {
		confirmDeletion,
		notifyError,
		notifyInfo,
		notifySuccess
	} from '#lib/ui/feedback.svelte.ts';
	import CheckboxField from '#lib/ui/form/CheckboxField.svelte';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import SelectField from '#lib/ui/form/SelectField.svelte';
	import TextField from '#lib/ui/form/TextField.svelte';
	import {
		createKitItem,
		deleteKitItem,
		getKitContacts,
		getKitItem,
		getKitRichText,
		kitSensitiveAction,
		listKitItems,
		touchKitItem,
		updateKitItem
	} from './kit-api.ts';
	import DataList from '#lib/ui/list/DataList.svelte';
	import { useListState } from '#lib/ui/list/use-list-state.svelte.ts';
	import Page from '#lib/ui/Page.svelte';
	import EmptyState from '#lib/ui/states/EmptyState.svelte';
	import ErrorState from '#lib/ui/states/ErrorState.svelte';
	import LoadingState from '#lib/ui/states/LoadingState.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import DateTimeField from '#lib/ui/time/DateTimeField.svelte';

	let fullWidth = $state(false);

	// --- Liste : recherche, tri, filtre et page dans l'URL (RT-06) ---
	const list = useListState({ filters: ['kind'], sortable: ['name', 'capacity'] });
	const items = createQuery(() => api(listKitItems(list.apiParams())));

	const kinds = ['conference', 'atelier', 'jeu'];
	const kindOptions = $derived(kinds.map((value) => ({ value, label: $_(`kit.kinds.${value}`) })));

	// --- Formulaire : création, puis modification avec verrou optimiste (RT-04) ---
	let editing = $state<KitItem>();
	const blank = {
		name: '',
		kind: 'jeu',
		capacity: 10 as number | null,
		version: 0,
		startsAt: '',
		public: false
	};

	const form = createForm({
		initial: blank,
		submit: ({ name, kind, capacity, version }) =>
			api(
				editing
					? updateKitItem(editing.id, { name, kind, capacity, version })
					: createKitItem({ name, kind, capacity, version })
			),
		onSuccess: async (saved) => {
			notifySuccess($_('kit.form.saved', { values: { name: saved.name } }));
			editing = undefined;
			form.reset(blank);
			await items.reload();
		}
	});

	function edit(item: KitItem) {
		editing = item;
		form.reset({
			...blank,
			name: item.name,
			kind: item.kind,
			capacity: item.capacity,
			version: item.version
		});
		document.getElementById('kit-form-title')?.scrollIntoView({ block: 'start' });
	}

	/** Après `stale_object` : relit l'objet et repart de sa version courante. */
	async function reloadEdited() {
		if (!editing) return;
		try {
			const fresh = await api(getKitItem(editing.id));
			edit(fresh);
		} catch (error) {
			notifyError(error);
		}
	}

	async function remove(item: KitItem) {
		if (!(await confirmDeletion(item.name))) return;
		try {
			await api(deleteKitItem(item.id));
			notifySuccess($_('kit.list.deleted', { values: { name: item.name } }));
			await items.reload();
		} catch (error) {
			notifyError(error);
		}
	}

	// --- Démonstrations ponctuelles ---
	const richText = createQuery(() => api(getKitRichText()));
	const contacts = createQuery(() => api(getKitContacts()));
	let startsAt = $state('2027-03-27T14:00:00+01:00');
	let sensitiveDone = $state(false);

	async function sensitive() {
		try {
			await withReauthentication(() => api(kitSensitiveAction()));
			sensitiveDone = true;
			notifySuccess($_('kit.reauth.done'));
		} catch (error) {
			notifyError(error);
		}
	}

	/** Écriture tentée SANS garde d'interface : hors ligne, la couche réseau la refuse (HL-04). */
	async function unguardedWrite() {
		try {
			await api(createKitItem({ name: 'Sans garde', kind: 'jeu', capacity: 5, version: 0 }));
			notifySuccess($_('kit.offline.writeSent'));
			await items.reload();
		} catch (error) {
			notifyError(error);
		}
	}

	async function download() {
		const csv = new Blob(['nom;capacité\nExemple;10\n'], { type: 'text/csv' });
		await saveFile(csv, 'vitrine.csv');
	}
</script>

<Page
	title={$_('kit.title')}
	subtitle={$_('kit.subtitle')}
	breadcrumb={[{ label: $_('kit.title') }]}
	{fullWidth}
>
	{#snippet actions()}
		<ActionButton
			kind="tertiary"
			write={false}
			onclick={() => notifyInfo($_('kit.notify.info'))}
			testid="kit-notify"
		>
			{$_('kit.notify.button')}
		</ActionButton>
		<ActionButton
			icon={Add}
			onclick={() => document.getElementById('kit-name-anchor')?.scrollIntoView()}
			testid="kit-write-action"
		>
			{$_('kit.actions.write')}
		</ActionButton>
	{/snippet}

	<section aria-labelledby="kit-layout-title">
		<h2 id="kit-layout-title">{$_('kit.layout.title')}</h2>
		<Toggle
			labelText={$_('kit.layout.fullWidth')}
			labelA={$_('common.instance.no')}
			labelB={$_('common.instance.yes')}
			bind:toggled={fullWidth}
			data-testid="kit-full-width"
		/>
	</section>

	<section aria-labelledby="kit-list-title">
		<h2 id="kit-list-title">{$_('kit.list.title')}</h2>
		<DataList
			{list}
			query={items}
			caption={$_('kit.list.title')}
			rowKey={(item) => item.id}
			columns={[
				{ key: 'name', label: $_('kit.fields.name'), sortable: true },
				{ key: 'kind', label: $_('kit.fields.kind') },
				{ key: 'capacity', label: $_('kit.fields.capacity'), sortable: true }
			]}
		>
			{#snippet filters()}
				<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
				<Select
					size="xl"
					labelText={$_('kit.fields.kind')}
					selected={list.filters.kind ?? ''}
					data-testid="kit-filter-kind"
					on:update={(event) => list.setFilter('kind', String(event.detail ?? ''))}
				>
					<SelectItem value="" text={$_('ui.list.allValues')} />
					{#each kindOptions as option (option.value)}
						<SelectItem value={option.value} text={option.label} />
					{/each}
				</Select>
			{/snippet}
			{#snippet cell(item, column)}
				{#if column.key === 'name'}
					{item.name}
				{:else if column.key === 'kind'}
					{$_(`kit.kinds.${item.kind}`)}
				{:else}
					{item.capacity}
				{/if}
			{/snippet}
			{#snippet rowActions(item)}
				<ActionButton
					kind="ghost"
					size="small"
					write={false}
					onclick={() => edit(item)}
					testid={`kit-edit-${item.id}`}
				>
					{$_('kit.list.edit')}<span class="bx--visually-hidden">&nbsp;{item.name}</span>
				</ActionButton>
				<ActionButton
					kind="danger-tertiary"
					size="small"
					onclick={() => void remove(item)}
					testid={`kit-delete-${item.id}`}
				>
					{$_('ui.confirm.delete')}<span class="bx--visually-hidden">&nbsp;{item.name}</span>
				</ActionButton>
			{/snippet}
		</DataList>
	</section>

	<section aria-labelledby="kit-form-title">
		<h2 id="kit-form-title">
			{editing
				? $_('kit.form.editTitle', { values: { name: editing.name } })
				: $_('kit.form.createTitle')}
		</h2>
		<span id="kit-name-anchor"></span>
		{#if editing}
			<p>
				<ActionButton
					kind="ghost"
					size="small"
					onclick={() => editing && void api(touchKitItem(editing.id)).catch(notifyError)}
					testid="kit-touch"
				>
					{$_('kit.form.touch')}
				</ActionButton>
			</p>
		{/if}
		<Form {form} label={$_('kit.form.createTitle')} onreload={reloadEdited}>
			<TextField
				{form}
				name="name"
				label={$_('kit.fields.name')}
				help={$_('kit.fields.nameHelp')}
				required
				maxlength={80}
			/>
			<SelectField
				{form}
				name="kind"
				label={$_('kit.fields.kind')}
				options={kindOptions}
				required
			/>
			<TextField {form} name="capacity" type="number" label={$_('kit.fields.capacity')} required />
			<DateTimeField
				bind:value={form.values.startsAt}
				timeZone="Europe/Paris"
				label={$_('kit.fields.startsAt')}
				error={form.errorFor('startsAt')}
			/>
			<CheckboxField
				{form}
				name="public"
				label={$_('kit.fields.public')}
				help={$_('kit.fields.publicHelp')}
			/>
			{#snippet actions()}
				{#if editing}
					<ActionButton
						kind="secondary"
						write={false}
						onclick={() => {
							editing = undefined;
							form.reset(blank);
						}}
					>
						{$_('ui.confirm.cancel')}
					</ActionButton>
				{/if}
			{/snippet}
		</Form>
	</section>

	<section aria-labelledby="kit-time-title">
		<h2 id="kit-time-title">{$_('kit.time.title')}</h2>
		<DateTimeField
			bind:value={startsAt}
			timeZone="Europe/Paris"
			label={$_('kit.fields.startsAt')}
			required
			id="kit-datetime"
		/>
		<p>{$_('kit.time.value')} <code data-testid="kit-datetime-value">{startsAt}</code></p>
	</section>

	<section aria-labelledby="kit-states-title">
		<h2 id="kit-states-title">{$_('kit.states.title')}</h2>
		<LoadingState />
		<EmptyState title={$_('kit.states.emptyTitle')} text={$_('kit.states.emptyText')} />
		<ErrorState error={new Error('demo')} />
	</section>

	<section aria-labelledby="kit-content-title">
		<h2 id="kit-content-title">{$_('kit.content.title')}</h2>
		<QueryView query={richText}>
			{#snippet children(data)}
				<RichText html={data.html} />
			{/snippet}
		</QueryView>
		<p>
			<ExternalLink href="https://conventionist.app/docs" showHost>
				{$_('kit.content.external')}
			</ExternalLink>
		</p>
		<p>
			<ApiImage src="/api/_kit/image" alt={$_('kit.content.imageAlt')} width={32} height={32} />
		</p>
		<QueryView query={contacts}>
			{#snippet children(data)}
				<p data-testid="kit-contacts">
					{$_('kit.content.contacts', { values: { count: data.totalItems } })}
				</p>
			{/snippet}
		</QueryView>
	</section>

	<section aria-labelledby="kit-actions-title">
		<h2 id="kit-actions-title">{$_('kit.actions.title')}</h2>
		<div class="row">
			<ActionButton kind="secondary" onclick={() => void sensitive()} testid="kit-sensitive">
				{$_('kit.reauth.button')}
			</ActionButton>
			<ActionButton
				kind="secondary"
				write={false}
				onclick={() => void unguardedWrite()}
				testid="kit-unguarded-write"
			>
				{$_('kit.offline.unguarded')}
			</ActionButton>
			<ActionButton
				kind="tertiary"
				write={false}
				onclick={() => void download()}
				testid="kit-download"
			>
				{$_('kit.actions.download')}
			</ActionButton>
		</div>
		{#if sensitiveDone}<p data-testid="kit-sensitive-done">{$_('kit.reauth.done')}</p>{/if}
	</section>
</Page>

<style>
	section {
		margin-block: 2.5rem;
	}
	h2 {
		margin-bottom: 1rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.row {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
	}
	code {
		font-family: 'IBM Plex Mono', monospace;
	}
</style>
