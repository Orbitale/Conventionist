<script lang="ts">
	import { page } from '$app/state';
	import VolunteerRegistrationPage from '#lib/components/volunteering/VolunteerRegistrationPage.svelte';
	import type { PageProps } from './$types';

	let { data }: PageProps = $props();
</script>

{#key page.params.slug}
	<VolunteerRegistrationPage slug={page.params.slug ?? ''} initial={data.initial} />
{/key}
