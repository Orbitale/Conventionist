<script lang="ts">
	import { onMount } from 'svelte';
	import type { ChoiceFilter } from '#lib/admin/fields.ts';
	import { t } from '#lib/i18n/index.ts';

	let { filter, value = undefined }: { filter: ChoiceFilter; value?: unknown } = $props();

	// List filter select (venue, event, state), submitted with the list filters (Q-15: in the URL).
	let choices: { value: string; label: string }[] = $state([]);
	let id = $derived(`sva-filter-${filter.field.replace(/[^\w-]/g, '_')}`);
	let current = $derived(
		Array.isArray(value)
			? String(value[0] ?? '')
			: value === null || value === undefined
				? ''
				: String(value)
	);

	onMount(() => {
		filter.choiceOptions
			.choices()
			.then((loaded) => (choices = loaded))
			.catch(() => (choices = []));
	});
</script>

<label class="form-label small mb-1" for={id}>{$t(filter.label)}</label>
<select {id} class="form-select form-select-sm" name={filter.field}>
	<option value="" selected={current === ''}>{$t(filter.choiceOptions.placeholder)}</option>
	{#if current && !choices.some((choice) => choice.value === current)}
		<option value={current} selected>{current}</option>
	{/if}
	{#each choices as choice (choice.value)}
		<option value={choice.value} selected={choice.value === current}>{choice.label}</option>
	{/each}
</select>
