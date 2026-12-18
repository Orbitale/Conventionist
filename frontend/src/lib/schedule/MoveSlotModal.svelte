<script lang="ts">
	/**
	 * Confirmation d'un glisser ou d'un redimensionnement de la frise (FS PROG-14) : d'où, vers où,
	 * ce qui gêne, l'occurrence voulue si l'heure est répétée (RT-01), et l'impact si une séance occupe le créneau. Rien n'est écrit avant validation.
	 */
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		getSessionChangeImpact,
		updateTimeSlot
	} from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import type {
		LocationNodeJsonld,
		TimeSlotForManagerJsonld
	} from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import ActionModal from '#lib/events/ActionModal.svelte';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import DateTimeField from '#lib/ui/time/DateTimeField.svelte';
	import { occurrencesOf } from '#lib/ui/time/event-time.ts';
	import ConflictList from './ConflictList.svelte';
	import { dayLabel, dayOf, timeRange, type Period } from './days.ts';
	import { choiceInput, defaultChoice, type ImpactChoice } from './impact.ts';
	import ImpactFields from './ImpactFields.svelte';
	import { conflictingSlots, findConflicts } from './overlap.ts';
	import { locationName } from './slot-text.ts';

	let {
		slot,
		target: asked,
		locations,
		known,
		timeZone,
		scheduleBase,
		onclose,
		onmoved
	}: {
		slot: TimeSlotForManagerJsonld;
		target: Period & { locationId: string };
		locations: LocationNodeJsonld[];
		known: TimeSlotForManagerJsonld[];
		timeZone: string;
		scheduleBase: string;
		onclose: () => void;
		onmoved: () => void;
	} = $props();

	// svelte-ignore state_referenced_locally (valeur de départ : la modale est recréée à chaque geste)
	let target = $state({ ...asked });
	const repeated = $derived({
		start: occurrencesOf(asked.startsAt, timeZone) !== undefined,
		end: occurrencesOf(asked.endsAt, timeZone) !== undefined
	});

	let choice = $state<ImpactChoice>();
	const impact = createQuery(async () => {
		const sessionId = slot.session?.id;
		if (!sessionId) return null;
		const result = await api(getSessionChangeImpact(sessionId));
		choice = defaultChoice(result);
		return result;
	});

	const conflicts = $derived(
		findConflicts({ ...target, exclusive: slot.exclusive }, known, locations, slot.id)
	);
	const describe = (place: Period & { locationId: string }) =>
		`${locationName(locations, place.locationId)}, ` +
		`${dayLabel(dayOf(place.startsAt, timeZone), $locale ?? DEFAULT_LOCALE, 'short')} ` +
		timeRange(place, timeZone, $_('schedule.nextDay'));

	async function submit() {
		await api(
			updateTimeSlot(slot.id, {
				...target,
				version: slot.version,
				exclusive: slot.exclusive,
				proposable: slot.proposable,
				equipment: slot.equipment ?? null,
				...(choice ? choiceInput($state.snapshot(choice)) : {})
			})
		);
		onmoved();
	}
</script>

<ActionModal
	heading={$_('schedule.move.title', {
		values: { title: slot.session?.title ?? $_('schedule.slot.empty') }
	})}
	submitLabel={$_('schedule.move.confirm')}
	disabled={impact.pending || !(Date.parse(target.endsAt) > Date.parse(target.startsAt))}
	{submit}
	{onclose}
	testid="move-slot-modal"
>
	{#snippet errorDetails(error)}
		{const refused = $derived(conflictingSlots(error))}
		{#if refused && refused.length > 0}
			<ConflictList
				slots={refused}
				{locations}
				{timeZone}
				{known}
				title={$_('schedule.conflict.refused')}
				{scheduleBase}
			/>
		{/if}
	{/snippet}
	<dl>
		<dt>{$_('schedule.move.from')}</dt>
		<dd>{describe(slot)}</dd>
		<dt>{$_('schedule.move.to')}</dt>
		<dd><strong>{describe(target)}</strong></dd>
	</dl>
	{#if repeated.start}
		<DateTimeField
			label={$_('events.form.startsAt')}
			{timeZone}
			required
			bind:value={target.startsAt}
		/>
	{/if}
	{#if repeated.end}
		<DateTimeField
			label={$_('events.form.endsAt')}
			{timeZone}
			required
			bind:value={target.endsAt}
		/>
	{/if}
	{#if conflicts.length > 0}
		<ConflictList
			slots={conflicts}
			{locations}
			{timeZone}
			{known}
			title={$_('schedule.conflict.expected')}
		/>
	{/if}
	<QueryView query={impact}>
		{#snippet children(result)}
			{#if result && choice}<ImpactFields impact={result} bind:choice {timeZone} />{/if}
		{/snippet}
	</QueryView>
</ActionModal>

<style>
	dl {
		display: grid;
		grid-template-columns: auto minmax(0, 1fr);
		gap: 0.25rem 1rem;
		margin-bottom: 1rem;
	}
	dt {
		color: var(--cds-text-secondary, #525252);
	}
</style>
