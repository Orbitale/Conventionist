<script lang="ts">
	/**
	 * Déplacer une séance vers un autre créneau vide (FS PROG-08) : choix du jour puis du créneau,
	 * impact sur les inscrits et les bénévoles, message. Le créneau d'origine redevient vide.
	 */
	import { RadioButton, RadioButtonGroup } from 'carbon-components-svelte';
	import { untrack } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		getSessionChangeImpact,
		moveSession
	} from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import type {
		LocationNodeJsonld,
		SessionForManagerJsonld
	} from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { notifyEventError } from '#lib/events/errors.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import DayPicker from './DayPicker.svelte';
	import { dayOf, timeRange } from './days.ts';
	import { choiceInput, defaultChoice, type ImpactChoice } from './impact.ts';
	import ImpactFields from './ImpactFields.svelte';
	import { locationName } from './slot-text.ts';
	import { fetchSlots } from './slots.ts';

	let {
		session,
		eventId,
		days,
		timeZone,
		locations,
		onmoved
	}: {
		session: SessionForManagerJsonld;
		eventId: string;
		days: string[];
		timeZone: string;
		locations: LocationNodeJsonld[];
		onmoved: (session: SessionForManagerJsonld) => void;
	} = $props();

	let day = $state(untrack(() => dayOf(session.startsAt, timeZone)));
	let target = $state<string>();
	let choice = $state<ImpactChoice>();
	let busy = $state(false);

	const slots = createQuery(() => fetchSlots(eventId, day, { state: 'empty' }));
	const impact = createQuery(async () => {
		const result = await api(getSessionChangeImpact(session.id));
		choice = defaultChoice(result);
		return result;
	});

	async function move() {
		if (!target || !choice) return;
		busy = true;
		try {
			const moved = await api(
				moveSession(session.id, {
					timeSlotId: target,
					version: session.version,
					...choiceInput($state.snapshot(choice))
				})
			);
			target = undefined;
			onmoved(moved);
		} catch (error) {
			notifyEventError(error);
			await slots.reload();
		} finally {
			busy = false;
		}
	}
</script>

<div class="move" data-testid="move-session">
	<DayPicker
		{days}
		value={day}
		onchange={(next) => {
			day = next;
			target = undefined;
		}}
	/>
	<QueryView
		query={slots}
		isEmpty={(list) => list.length === 0}
		emptyTitle={$_('schedule.moveSession.none')}
		emptyText={$_('schedule.moveSession.noneText')}
	>
		{#snippet children(list)}
			<RadioButtonGroup
				legendText={$_('schedule.moveSession.choose')}
				orientation="vertical"
				bind:selected={() => target, (value) => (target = value as string)}
			>
				{#each list as slot (slot.id)}
					<RadioButton
						value={slot.id}
						labelText={`${timeRange(slot, timeZone, $_('schedule.nextDay'))} — ${locationName(locations, slot.locationId)}`}
					/>
				{/each}
			</RadioButtonGroup>
		{/snippet}
	</QueryView>
	{#if target && impact.data && choice}
		<ImpactFields impact={impact.data} bind:choice {timeZone} />
	{/if}
	<ActionButton
		kind="tertiary"
		size="field"
		disabled={!target || !choice}
		loading={busy}
		onclick={() => void move()}
		testid="session-move"
	>
		{$_('schedule.moveSession.submit')}
	</ActionButton>
</div>

<style>
	.move {
		display: flex;
		flex-direction: column;
		gap: 1rem;
		align-items: flex-start;
		max-width: 44rem;
	}
</style>
