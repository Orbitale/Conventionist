<script lang="ts">
	import { adminUrls } from '#lib/admin/paths.ts';
	import { api_call } from '#lib/api.ts';
	import Spinner from '#lib/components/display/Spinner.svelte';
	import PageTitle from '#lib/components/PageTitle.svelte';
	import { errorMessage } from '#lib/errors.ts';
	import { t } from '#lib/i18n/index.ts';
	import type { Ref } from '#lib/types.ts';

	// docs/VOLUNTEERS.md C.4: the events whose volunteering the user can see (organiser or lead).
	let events: Ref[] | null = $state(null);
	let error: unknown = $state(null);

	$effect(() => {
		api_call<Ref[]>('list_volunteering_events')
			.then((refs) => (events = refs))
			.catch((e: unknown) => (error = e));
	});
</script>

<PageTitle parts={[$t('volunteering.title')]} admin />

<h1 class="h3 mb-3">{$t('volunteering.title')}</h1>

{#if error}
	<div class="alert alert-danger" role="alert">{errorMessage(error, $t)}</div>
{:else if !events}
	<Spinner />
{:else if events.length === 0}
	<div class="alert alert-info" role="status">{$t('volunteering.no_event')}</div>
{:else}
	<p class="mb-2">{$t('labels.choose_an_event_colon')}</p>
	<div
		class="d-flex flex-wrap gap-2"
		role="toolbar"
		aria-label={$t('labels.choose_an_event_colon')}
	>
		{#each events as event (event.id)}
			<a class="btn btn-secondary" href={$adminUrls.volunteering(event.id)}>{event.name}</a>
		{/each}
	</div>
{/if}
