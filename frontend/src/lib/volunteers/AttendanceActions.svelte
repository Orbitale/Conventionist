<script lang="ts">
	/** Pointage d'une affectation : arrivée, départ, absence, annulation (FS BENO-10). */
	import { _ } from 'svelte-i18n';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { attendanceFor, markAttendance, type Attendance } from './actions.ts';
	import type { Assignment } from './types.ts';

	let {
		assignment,
		onchange,
		large = false
	}: {
		assignment: Assignment;
		onchange: () => void | Promise<void>;
		/** Cibles de 48 px (pointage au téléphone, le jour J). */
		large?: boolean;
	} = $props();

	let busy = $state<Attendance>();

	async function run(action: Attendance) {
		busy = action;
		try {
			if (await markAttendance(assignment, action)) await onchange();
		} finally {
			busy = undefined;
		}
	}
</script>

<div class="actions" role="group" aria-label={assignment.volunteerName}>
	{#each attendanceFor(assignment.status) as action (action)}
		<ActionButton
			kind={action === 'checkIn' || action === 'checkOut' ? 'tertiary' : 'ghost'}
			{...large ? {} : { size: 'small' as const }}
			loading={busy === action}
			disabled={busy !== undefined}
			onclick={() => void run(action)}
			testid="attendance-{action}"
		>
			{$_(`volunteers.attendance.${action}`)}
			<span class="bx--visually-hidden">: {assignment.volunteerName}</span>
		</ActionButton>
	{/each}
</div>

<style>
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem;
	}
	.actions :global(.bx--btn) {
		align-items: center;
		padding-block: 0;
		padding-inline-end: 1rem;
	}
</style>
