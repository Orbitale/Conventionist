<script lang="ts">
	/** Aperçu de l'impact avant de déplacer une séance : inscrits prévenus, bénévoles liés (PROG-04, PROG-08). */
	import { Checkbox, Select, SelectItem, TextArea } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import type { SessionChangeImpactJsonld } from '#lib/api/generated/model/index.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import { timeRange } from './days.ts';
	import type { ImpactChoice, ShiftAction } from './impact.ts';

	let {
		impact,
		choice = $bindable(),
		timeZone
	}: { impact: SessionChangeImpactJsonld; choice: ImpactChoice; timeZone: string } = $props();

	const uid = $props.id();
	const ACTIONS: ShiftAction[] = ['shift', 'keep', 'unlink'];
</script>

<div class="impact" data-testid="change-impact">
	<h3>{$_('schedule.impact.title')}</h3>
	<p>
		{$_('schedule.impact.people', {
			values: { registrations: impact.registrationCount, seats: impact.attendeeCount }
		})}
	</p>
	{#each impact.linkedShifts as shift (shift.shiftId)}
		<Select
			id="{uid}-{shift.shiftId}"
			labelText={$_('schedule.impact.shift', {
				values: {
					post: shift.postName,
					time: timeRange(shift, timeZone, $_('schedule.nextDay')),
					count: shift.assignedCount
				}
			})}
			bind:selected={
				() => choice.shifts[shift.shiftId] ?? 'shift',
				(value) => (choice.shifts[shift.shiftId] = value as ShiftAction)
			}
		>
			{#each ACTIONS as action (action)}
				<SelectItem value={action} text={$_(`schedule.impact.action.${action}`)} />
			{/each}
		</Select>
	{/each}
	<Checkbox labelText={$_('schedule.impact.notify')} bind:checked={choice.notify} />
	{#if choice.notify}
		<TextArea
			labelText={$_('schedule.impact.reason')}
			rows={2}
			maxCount={LIMITS.text}
			bind:value={choice.reason}
		/>
	{/if}
</div>

<style>
	.impact {
		display: flex;
		flex-direction: column;
		gap: 1rem;
		margin-top: 1rem;
		padding: 1rem;
		border-left: 3px solid var(--cds-support-info, #0043ce);
		background: var(--cds-layer-02, #fff);
	}
	h3 {
		font-size: 1rem;
		font-weight: 600;
	}
</style>
