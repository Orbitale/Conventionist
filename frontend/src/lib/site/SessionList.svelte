<script lang="ts">
	/** Séances d'une journée : un titre par heure de début, puis la liste (FS PUB-03). */
	import { groupByTime } from './schedule.ts';
	import SessionItem from './SessionItem.svelte';
	import type { PublicSession } from './types.ts';

	let {
		sessions,
		timeZone,
		now,
		noteFor = undefined
	}: {
		sessions: readonly PublicSession[];
		timeZone: string;
		now: Date;
		noteFor?: (session: PublicSession) => string | undefined;
	} = $props();
</script>

{#each groupByTime(sessions, timeZone) as group (group.key)}
	<h3>{group.key}</h3>
	<ul>
		{#each group.sessions as session (session.id)}
			<SessionItem {session} {timeZone} {now} note={noteFor?.(session)} />
		{/each}
	</ul>
{/each}

<style>
	h3 {
		margin: 1.25rem 0 0.5rem;
		font-size: 1.125rem;
		font-weight: 600;
	}
	ul {
		display: grid;
		gap: 0.5rem;
	}
</style>
