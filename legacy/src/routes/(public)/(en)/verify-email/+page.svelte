<script lang="ts">
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import { onMount, untrack } from 'svelte';
	import InstanceSiteNotice from '#lib/components/instances/InstanceSiteNotice.svelte';
	import VerifyEmailPage from '#lib/components/auth/VerifyEmailPage.svelte';
	import type { PageProps } from './$types';

	let { data }: PageProps = $props();
	import { withoutToken } from '#lib/components/auth/url-token.ts';

	// Link of the verification e-mail (`src/lib/server/emails.ts`); the token leaves the URL (F-17).
	const token = untrack(() => page.url.searchParams.get('token'));
	onMount(() => {
		if (page.url.searchParams.has('token')) {
			void goto(withoutToken(new URL(page.url.href)), { state: {}, shallow: true, replace: true });
		}
	});
</script>

{#if data.instanceSite}
	<InstanceSiteNotice url={data.instanceSite} />
{:else}
	<VerifyEmailPage {token} />
{/if}
