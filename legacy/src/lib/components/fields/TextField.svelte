<script lang="ts">
	import type { Violation } from '#lib/types.ts';
	import FieldFeedback from './FieldFeedback.svelte';
	import { describedBy } from './describedby.ts';

	interface Props {
		id: string;
		label: string;
		value: string | null;
		type?: 'text' | 'email' | 'tel' | 'url' | 'password' | 'search';
		required?: boolean;
		disabled?: boolean;
		help?: string;
		errors?: Violation[];
		autocomplete?: HTMLInputElement['autocomplete'];
		maxlength?: number;
		/** Id of another element describing the field (e.g. the password rules, Q-08). */
		describedby?: string;
	}

	let {
		id,
		label,
		value = $bindable(),
		type = 'text',
		required = false,
		disabled = false,
		help,
		errors = [],
		autocomplete,
		maxlength = 255,
		describedby
	}: Props = $props();
</script>

<div class="mb-3">
	<label class="form-label" for={id}>
		{label}{#if required}<span class="text-danger" aria-hidden="true"> *</span>{/if}
	</label>
	<input
		{id}
		{type}
		class="form-control"
		class:is-invalid={errors.length > 0}
		bind:value
		{required}
		{disabled}
		{autocomplete}
		{maxlength}
		aria-invalid={errors.length > 0 ? 'true' : undefined}
		aria-describedby={[describedBy(id, errors, help), describedby].filter(Boolean).join(' ') ||
			undefined}
	/>
	<FieldFeedback {id} {errors} {help} />
</div>
