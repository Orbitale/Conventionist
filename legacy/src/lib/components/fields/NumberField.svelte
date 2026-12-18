<script lang="ts">
	import type { Violation } from '#lib/types.ts';
	import FieldFeedback from './FieldFeedback.svelte';
	import { describedBy } from './describedby.ts';

	interface Props {
		id: string;
		label: string;
		/** `null` when the input is empty. */
		value: number | null;
		min?: number;
		max?: number;
		step?: number;
		required?: boolean;
		disabled?: boolean;
		help?: string;
		errors?: Violation[];
	}

	let {
		id,
		label,
		value = $bindable(),
		min,
		max,
		step = 1,
		required = false,
		disabled = false,
		help,
		errors = []
	}: Props = $props();
</script>

<div class="mb-3">
	<label class="form-label" for={id}>
		{label}{#if required}<span class="text-danger" aria-hidden="true"> *</span>{/if}
	</label>
	<input
		{id}
		type="number"
		class="form-control"
		class:is-invalid={errors.length > 0}
		bind:value
		{min}
		{max}
		{step}
		{required}
		{disabled}
		aria-invalid={errors.length > 0 ? 'true' : undefined}
		aria-describedby={describedBy(id, errors, help)}
	/>
	<FieldFeedback {id} {errors} {help} />
</div>
