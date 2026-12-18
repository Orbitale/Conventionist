<script lang="ts">
	import { t } from '#lib/i18n/index.ts';
	import type { Role } from '#lib/types.ts';

	let { roles }: { roles: Role[] } = $props();

	const LABELS: Record<Role, string> = {
		ROLE_ADMIN: 'labels.role_admin',
		ROLE_USER: 'labels.role_user'
	};
</script>

{#each roles as role (role)}
	<span class="badge text-bg-secondary me-1">{$t(LABELS[role] ?? role)}</span>
{/each}
