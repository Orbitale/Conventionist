<script lang="ts">
	import type { VolunteeringOverview } from '#lib/types.ts';

	// Test double of VolunteerCalendar.svelte (the real one needs a browser layout engine).
	interface Props {
		overview: VolunteeringOverview;
		onSelect: (shiftId: string) => void;
	}

	let { overview, onSelect }: Props = $props();
</script>

<ul data-testid="volunteer-calendar">
	{#each overview.shifts as shift (shift.id)}
		<li>
			<button type="button" onclick={() => onSelect(shift.id)}>calendar {shift.post_name}</button>
		</li>
	{/each}
</ul>
