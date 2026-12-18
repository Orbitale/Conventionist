<script lang="ts">
	import type { Violation } from '#lib/types.ts';
	import FieldFeedback from './FieldFeedback.svelte';
	import { describedBy } from './describedby.ts';

	interface Props {
		id: string;
		label: string;
		value: string | null;
		options: { value: string; label: string }[];
		/** Label of the empty option; omit to have no empty option. */
		placeholder?: string;
		required?: boolean;
		disabled?: boolean;
		help?: string;
		errors?: Violation[];
		/** Name of the native input, when the select is part of a submitted form (SvelteAdmin). */
		name?: string;
	}

	let {
		id,
		label,
		value = $bindable(),
		options,
		placeholder,
		required = false,
		disabled = false,
		help,
		errors = [],
		name
	}: Props = $props();
</script>

<div class="mb-3">
	<label class="form-label" for={id}>
		{label}{#if required}<span class="text-danger" aria-hidden="true"> *</span>{/if}
	</label>
	<select
		{id}
		{name}
		class="form-select"
		class:is-invalid={errors.length > 0}
		bind:value
		{required}
		{disabled}
		aria-invalid={errors.length > 0 ? 'true' : undefined}
		aria-describedby={describedBy(id, errors, help)}
	>
		{#if placeholder !== undefined}
			<option value={null}>{placeholder}</option>
		{/if}
		{#each options as option (option.value)}
			<option value={option.value}>{option.label}</option>
		{/each}
	</select>
	<FieldFeedback {id} {errors} {help} />
</div>
