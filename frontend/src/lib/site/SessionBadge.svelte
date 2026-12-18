<script lang="ts">
	/** État d'une séance en mots (jamais la couleur seule, A11Y-03). */
	import { Tag } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { sessionState, type SessionState } from './schedule.ts';
	import { stateText } from './session-text.ts';
	import type { PublicSession } from './types.ts';

	let { session, now }: { session: PublicSession; now: Date } = $props();

	const COLORS = {
		cancelled: 'red',
		finished: 'gray',
		ongoing: 'gray',
		free: 'teal',
		full: 'high-contrast',
		closed: 'gray',
		open: 'green'
	} as const satisfies Record<SessionState, string>;

	const current = $derived(sessionState(session, now));
</script>

<span class="badge" data-testid="session-state" data-state={current}>
	<Tag type={COLORS[current]}>{stateText(session, now, $_)}</Tag>
</span>

<style>
	.badge :global(.bx--tag) {
		max-width: none;
		margin: 0;
		font-size: 0.8125rem;
	}
</style>
