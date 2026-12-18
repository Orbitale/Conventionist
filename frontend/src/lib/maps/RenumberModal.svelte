<script lang="ts">
	/**
	 * « Renuméroter les éléments » (FS PLAN-07) : aperçu « ancien → nouveau » calculé par le serveur
	 * (`dryRun`, qui n'écrit rien), puis application. L'algorithme n'existe que côté serveur.
	 */
	import { InlineNotification, Modal } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { renumberMap } from '#lib/api/generated/endpoints/venue/venue.ts';
	import type { MapNumberChangeJsonld } from '#lib/api/generated/model/index.ts';
	import { network } from '#lib/offline/network.svelte.ts';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import LoadingState from '#lib/ui/states/LoadingState.svelte';
	import { mapErrorText } from './errors.ts';

	let {
		mapId,
		version,
		onclose,
		onapplied
	}: {
		mapId: string;
		/** Version du plan lue par la page (verrou optimiste). */
		version: number;
		onclose: () => void;
		onapplied: () => void | Promise<void>;
	} = $props();

	let changes = $state<MapNumberChangeJsonld[]>();
	let failure = $state<string>();
	let busy = $state(false);

	// svelte-ignore state_referenced_locally
	void preview(mapId, version);

	async function preview(id: string, current: number) {
		try {
			const result = await api(renumberMap(id, { version: current }, { dryRun: true }));
			changes = [...result.changes].sort((a, b) => a.newNumber - b.newNumber);
		} catch (error) {
			failure = mapErrorText(error);
		}
	}

	async function apply() {
		if (busy || !changes || changes.length === 0) return;
		busy = true;
		failure = undefined;
		try {
			const result = await api(renumberMap(mapId, { version }));
			notifySuccess($_('maps.renumber.done', { values: { count: result.changes.length } }));
			await onapplied();
			onclose();
		} catch (error) {
			failure = mapErrorText(error);
		} finally {
			busy = false;
		}
	}
</script>

<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
<Modal
	open
	size="sm"
	modalHeading={$_('maps.renumber.title')}
	primaryButtonText={$_('maps.renumber.apply')}
	primaryButtonDisabled={busy || !network.online || !changes || changes.length === 0}
	secondaryButtonText={$_('ui.confirm.cancel')}
	iconDescription={$_('ui.close')}
	hasScrollingContent={(changes?.length ?? 0) > 8}
	data-testid="renumber-modal"
	on:click:button--secondary={onclose}
	on:close={onclose}
	on:submit={() => void apply()}
>
	{#if failure}
		<InlineNotification
			kind="error"
			lowContrast
			hideCloseButton
			title={failure}
			statusIconDescription={$_('maps.editor.error')}
		/>
	{/if}
	{#if changes === undefined && !failure}
		<LoadingState />
	{:else if changes && changes.length === 0}
		<p data-testid="renumber-none">{$_('maps.renumber.none')}</p>
	{:else if changes}
		<p>{$_('maps.renumber.intro', { values: { count: changes.length } })}</p>
		<table class="bx--data-table bx--data-table--compact" data-testid="renumber-preview">
			<caption class="bx--visually-hidden">{$_('maps.renumber.title')}</caption>
			<thead>
				<tr>
					<th scope="col">{$_('maps.renumber.element')}</th>
					<th scope="col">{$_('maps.renumber.old')}</th>
					<th scope="col">{$_('maps.renumber.new')}</th>
				</tr>
			</thead>
			<tbody>
				{#each changes as change (change.elementId)}
					<tr data-testid="renumber-change" data-old={change.oldNumber} data-new={change.newNumber}>
						<th scope="row">{change.locationFullName}</th>
						<td>{change.oldNumber}</td>
						<td><strong>{change.newNumber}</strong></td>
					</tr>
				{/each}
			</tbody>
		</table>
	{/if}
</Modal>

<style>
	table {
		width: 100%;
	}
	th[scope='row'] {
		font-weight: 400;
		text-align: left;
		overflow-wrap: anywhere;
	}
</style>
