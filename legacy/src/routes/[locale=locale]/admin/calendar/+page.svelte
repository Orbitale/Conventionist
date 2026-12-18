<script lang="ts">
	import { api_call } from '#lib/api.ts';
	import EventPicker from '#lib/components/calendar/EventPicker.svelte';
	import Spinner from '#lib/components/display/Spinner.svelte';
	import PageTitle from '#lib/components/PageTitle.svelte';
	import { errorMessage } from '#lib/errors.ts';
	import { t } from '#lib/i18n/index.ts';
	import type { Ref } from '#lib/types.ts';

	// ADM-015: upcoming events the user manages.
	let events: Ref[] | null = $state(null);
	let error: unknown = $state(null);

	$effect(() => {
		api_call<Ref[]>('list_upcoming_events')
			.then((refs) => (events = refs))
			.catch((e: unknown) => (error = e));
	});
</script>

<PageTitle parts={[$t('labels.calendar')]} admin />

<h1 class="h3 mb-3">{$t('labels.calendar')}</h1>

{#if error}
	<div class="alert alert-danger" role="alert">{errorMessage(error, $t)}</div>
{:else if !events}
	<Spinner />
{:else}
	<EventPicker {events} />
	<hr />
	<div class="alert alert-info">
		<i class="fas fa-arrow-up" aria-hidden="true"></i>
		{$t('calendar.modal.choose_an_event')}
	</div>
{/if}
