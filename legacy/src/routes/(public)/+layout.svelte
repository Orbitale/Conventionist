<script lang="ts">
	import type { Snippet } from 'svelte';
	import { onMount } from 'svelte';
	import PublicNavbar from '#lib/components/public/PublicNavbar.svelte';
	import { errorMessage } from '#lib/errors.ts';
	import { t } from '#lib/i18n/index.ts';
	import { loadSession } from '#lib/stores/session.svelte.ts';
	import { toast } from '#lib/toast.svelte.ts';

	let { children }: { children: Snippet } = $props();

	onMount(() => {
		loadSession().catch((error: unknown) => toast(errorMessage(error, $t), 'danger'));
	});
</script>

<PublicNavbar />

<main class="container my-4 my-lg-5">
	{@render children()}
</main>
