<script lang="ts">
	import type { Violation } from '#lib/types.ts';
	import FieldFeedback from './FieldFeedback.svelte';
	import { describedBy } from './describedby.ts';

	interface Props {
		id: string;
		label: string;
		checked: boolean;
		disabled?: boolean;
		/** Display as a switch (`form-switch`). */
		switch?: boolean;
		help?: string;
		errors?: Violation[];
	}

	let {
		id,
		label,
		checked = $bindable(),
		disabled = false,
		switch: isSwitch = false,
		help,
		errors = []
	}: Props = $props();
</script>

<div class="mb-3 form-check" class:form-switch={isSwitch}>
	<input
		{id}
		type="checkbox"
		role={isSwitch ? 'switch' : undefined}
		class="form-check-input"
		class:is-invalid={errors.length > 0}
		bind:checked
		{disabled}
		aria-describedby={describedBy(id, errors, help)}
	/>
	<label class="form-check-label" for={id}>{label}</label>
	<FieldFeedback {id} {errors} {help} />
</div>
