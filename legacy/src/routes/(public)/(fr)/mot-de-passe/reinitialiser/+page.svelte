<script lang="ts">
	import PasswordResetPage from '#lib/components/auth/PasswordResetPage.svelte';
	import InstanceSiteNotice from '#lib/components/instances/InstanceSiteNotice.svelte';
	import type { PageProps } from './$types';

	let { data }: PageProps = $props();
</script>

{#if data.instanceSite}
	<InstanceSiteNotice url={data.instanceSite} />
{:else}
	<PasswordResetPage />
{/if}
