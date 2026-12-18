<script lang="ts">
	/** Ajouter des badges à la main : un par ligne, collage depuis un tableur accepté (BADGE-03). */
	import { TextArea } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { addBadgeEntries } from '#lib/api/generated/endpoints/badge/badge.ts';
	import FormModal from '#lib/volunteers/FormModal.svelte';
	import { badgeErrors } from './errors.ts';
	import { MAX_PASTED, parsePasted, pasteProblem } from './entries.ts';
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

	const uid = $props.id();
	let text = $state('');
	const entries = $derived(parsePasted(text));
	const problem = $derived(pasteProblem(entries));
	const invalid = $derived(
		problem
			? $_('badges.import.line', {
					values: {
						line: problem.line,
						error: badgeErrors.violation(problem.code, problem.code) ?? ''
					}
				})
			: entries.length > MAX_PASTED
				? $_('badges.violation.csv_too_many_lines')
				: ''
	);
</script>

<FormModal
	heading={$_('badges.entries.add')}
	submitLabel={$_('badges.entries.addSubmit', { values: { count: entries.length } })}
	disabled={entries.length === 0 || invalid !== ''}
	errorText={badgeErrors.text}
	submit={async () => ondone(await api(addBadgeEntries(typeId, { entries })))}
	{onclose}
	focus="#{uid}-names"
	testid="add-modal"
>
	<TextArea
		id="{uid}-names"
		labelText={$_('badges.entries.names')}
		helperText={$_('badges.entries.namesHelp')}
		rows={8}
		invalid={invalid !== ''}
		invalidText={invalid}
		bind:value={text}
	/>
</FormModal>
