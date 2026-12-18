<script lang="ts">
	import RoleBadges from '#lib/components/users/RoleBadges.svelte';
	import type { Role } from '#lib/types.ts';

	let { value }: { value: unknown } = $props();
</script>

<RoleBadges roles={Array.isArray(value) ? (value as Role[]) : []} />
