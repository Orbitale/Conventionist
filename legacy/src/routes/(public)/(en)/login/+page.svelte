<script lang="ts">
	import { page } from '$app/state';
	import LoginPage from '#lib/components/auth/LoginPage.svelte';
</script>

<LoginPage target={page.url.searchParams.get('target')} />
