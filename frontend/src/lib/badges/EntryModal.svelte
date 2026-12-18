<script lang="ts">
	/** Corriger un badge. Enregistrer vaut vérification : « à vérifier » disparaît (BADGE-04). */
	import { TextInput } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { updateBadgeEntry } from '#lib/api/generated/endpoints/badge/badge.ts';
	import FormModal from '#lib/volunteers/FormModal.svelte';
	import { TEXT_LENGTH } from './entries.ts';
	import { badgeErrors } from './errors.ts';
	import type { BadgeEntry } from './types.ts';

	let {
		entry,
		onclose,
		ondone
	}: { entry: BadgeEntry; onclose: () => void; ondone: () => void | Promise<void> } = $props();

	const uid = $props.id();
	// svelte-ignore state_referenced_locally (valeurs de départ)
	let name = $state(entry.name);
	// svelte-ignore state_referenced_locally (valeurs de départ)
	let secondaryLine = $state(entry.secondaryLine ?? '');
</script>

<FormModal
	heading={$_('badges.entries.edit')}
	submitLabel={$_('ui.form.save')}
	disabled={name.trim() === ''}
	errorText={badgeErrors.text}
	submit={async () => {
		await api(
			updateBadgeEntry(entry.id, {
				name: name.trim(),
				secondaryLine: secondaryLine.trim() || null,
				version: entry.version
			})
		);
		await ondone();
	}}
	{onclose}
	focus="#{uid}-name"
	testid="entry-modal"
>
	{#if entry.toVerify}<p>{$_('badges.flag.verifyHelp')}</p>{/if}
	<TextInput
		id="{uid}-name"
		labelText={$_('badges.entries.name')}
		maxlength={TEXT_LENGTH}
		bind:value={() => name, (value) => (name = String(value ?? ''))}
	/>
	<TextInput
		id="{uid}-secondary"
		labelText={$_('badges.entries.secondary')}
		helperText={$_('badges.entries.secondaryHelp')}
		maxlength={TEXT_LENGTH}
		bind:value={() => secondaryLine, (value) => (secondaryLine = String(value ?? ''))}
	/>
</FormModal>
