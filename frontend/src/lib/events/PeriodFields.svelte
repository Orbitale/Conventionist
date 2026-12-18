<script lang="ts" generics="T extends FormValues & { startsAt: string; endsAt: string }">
	/** Début et fin, dans le fuseau de l'évènement, reliés à un formulaire. */
	import { _ } from 'svelte-i18n';
	import type { FormController, FormValues } from '#lib/ui/form/form.svelte.ts';
	import DateTimeField from '#lib/ui/time/DateTimeField.svelte';

	let {
		form,
		timeZone,
		startLabel = undefined,
		endLabel = undefined
	}: {
		form: FormController<T>;
		timeZone: string;
		startLabel?: string;
		endLabel?: string;
	} = $props();

	const uid = $props.id();
	const start = $derived(startLabel ?? $_('events.form.startsAt'));
	const end = $derived(endLabel ?? $_('events.form.endsAt'));
	$effect(() => form.registerField('startsAt', { label: start, id: `${uid}-start` }));
	$effect(() => form.registerField('endsAt', { label: end, id: `${uid}-end` }));
</script>

<div class="period">
	<DateTimeField
		id="{uid}-start"
		name="startsAt"
		label={start}
		{timeZone}
		required
		bind:value={() => form.values.startsAt, (value) => (form.values.startsAt = value)}
		error={form.errorFor('startsAt')}
	/>
	<DateTimeField
		id="{uid}-end"
		name="endsAt"
		label={end}
		{timeZone}
		required
		bind:value={() => form.values.endsAt, (value) => (form.values.endsAt = value)}
		error={form.errorFor('endsAt')}
	/>
</div>

<style>
	.period {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr));
		gap: 1.5rem;
		align-items: start;
	}
</style>
