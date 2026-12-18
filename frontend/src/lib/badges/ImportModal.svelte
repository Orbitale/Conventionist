<script lang="ts">
	/**
	 * Import CSV (FS BADGE-03) : tout ou rien. En cas d'erreur, chaque ligne en cause est nommée pour
	 * être corrigée dans le fichier d'origine.
	 */
	import { FileUploaderButton } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { api, ValidationError } from '#lib/api/errors.ts';
	import { importBadgeEntries } from '#lib/api/generated/endpoints/badge/badge.ts';
	import FormModal from '#lib/volunteers/FormModal.svelte';
	import { badgeErrors } from './errors.ts';
	import { lineErrors, type LineError } from './entries.ts';
	import type { EntriesChange } from './types.ts';

	let {
		typeId,
		onclose,
		ondone
	}: {
		typeId: string;
		onclose: () => void;
		ondone: (change: EntriesChange) => void | Promise<void>;
	} = $props();

	let file = $state.raw<File>();
	let errors = $state.raw<LineError[]>([]);
	let total = $state(0);

	async function submit() {
		if (!file) return;
		errors = [];
		try {
			await ondone(await api(importBadgeEntries(typeId, { file })));
		} catch (error) {
			if (error instanceof ValidationError) {
				errors = lineErrors(error.violations);
				const { errorCount } = error.problem;
				total = typeof errorCount === 'number' ? errorCount : errors.length;
			}
			throw error;
		}
	}
	const errorText = (error: unknown) =>
		errors.length > 0
			? $_('badges.import.rejected', { values: { count: total } })
			: badgeErrors.text(error);
</script>

<FormModal
	heading={$_('badges.import.title')}
	submitLabel={$_('badges.import.submit')}
	disabled={!file}
	{errorText}
	{submit}
	{onclose}
	testid="import-modal"
>
	{#if errors.length > 0}
		<div>
			<ul data-testid="import-errors">
				{#each errors as { line, column, code } (`${line}-${column}`)}
					<li>
						{$_('badges.import.line', {
							values: { line, error: badgeErrors.violation(code, code) ?? code }
						})}
						{#if column === 'secondaryLine'}({$_('badges.entries.secondary')}){/if}
					</li>
				{/each}
			</ul>
			{#if total > errors.length}
				<p>{$_('badges.import.more', { values: { count: total - errors.length } })}</p>
			{/if}
		</div>
	{/if}
	<div>
		<p>{$_('badges.import.help')}</p>
		<pre>{$_('badges.import.example')}</pre>
	</div>
	<div>
		<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
		<FileUploaderButton
			kind="tertiary"
			size="field"
			accept={['.csv', 'text/csv', 'text/plain']}
			disableLabelChanges
			labelText={$_(file ? 'badges.import.change' : 'badges.import.choose')}
			on:change={({ detail }) => {
				file = detail[0];
				errors = [];
			}}
		/>
		<p role="status" class="file">{file?.name ?? ''}</p>
	</div>
</FormModal>

<style>
	ul {
		max-height: 14rem;
		margin: 0;
		padding: 0.75rem 1rem 0.75rem 2rem;
		overflow-y: auto;
		background: var(--cds-layer-02, #fff);
		list-style: disc;
	}
	pre {
		margin: 0.5rem 0 0;
		padding: 0.75rem;
		background: var(--cds-layer-02, #fff);
		font-family: 'IBM Plex Mono', monospace;
		font-size: 0.875rem;
	}
	.file {
		margin-top: 0.5rem;
		overflow-wrap: anywhere;
	}
	.file:empty {
		display: none;
	}
</style>
