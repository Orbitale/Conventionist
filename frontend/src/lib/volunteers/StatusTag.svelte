<script lang="ts">
	/** Statut d'une affectation, d'une candidature, d'un souhait ou d'une demande, en toutes lettres. */
	import { Tag } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';

	let { of, status }: { of: 'assignment' | 'person' | 'wish' | 'request'; status: string } =
		$props();

	const TYPES: Record<string, 'green' | 'red' | 'blue' | 'gray' | 'teal' | 'outline'> = {
		accepted: 'green',
		present: 'green',
		done: 'teal',
		assigned: 'blue',
		pending: 'blue',
		open: 'blue',
		absent: 'red',
		declined: 'red'
	};
</script>

<span data-testid="status" data-status={status}>
	<Tag type={TYPES[status] ?? 'gray'} size="sm">{$_(`volunteers.status.${of}.${status}`)}</Tag>
</span>

<style>
	span :global(.bx--tag) {
		margin: 0;
		white-space: nowrap;
	}
</style>
