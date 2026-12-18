<script lang="ts">
	import type { Violation } from '#lib/types.ts';
	import { fromDateTimeInput, toDateTimeInput } from '#lib/utils/format.ts';
	import FieldFeedback from './FieldFeedback.svelte';
	import { describedBy } from './describedby.ts';

	interface Props {
		id: string;
		label: string;
		/** Contract format `YYYY-MM-DDTHH:mm:ss` (local wall clock), `''` when empty. */
		value: string;
		required?: boolean;
		disabled?: boolean;
		min?: string;
		max?: string;
		help?: string;
		errors?: Violation[];
	}

	let {
		id,
		label,
		value = $bindable(),
		required = false,
		disabled = false,
		min,
		max,
		help,
		errors = []
	}: Props = $props();

	function handleInput(event: Event) {
		value = fromDateTimeInput((event.currentTarget as HTMLInputElement).value);
	}
</script>

<div class="mb-3">
	<label class="form-label" for={id}>
		{label}{#if required}<span class="text-danger" aria-hidden="true"> *</span>{/if}
	</label>
	<input
		{id}
		type="datetime-local"
		class="form-control"
		class:is-invalid={errors.length > 0}
		value={toDateTimeInput(value)}
		oninput={handleInput}
		min={min ? toDateTimeInput(min) : undefined}
		max={max ? toDateTimeInput(max) : undefined}
		step="60"
		{required}
		{disabled}
		aria-invalid={errors.length > 0 ? 'true' : undefined}
		aria-describedby={describedBy(id, errors, help)}
	/>
	<FieldFeedback {id} {errors} {help} />
</div>
