<script lang="ts">
	import { adminUrls } from '#lib/admin/paths.ts';
	import { t } from '#lib/i18n/index.ts';
	import type { Ref } from '#lib/types.ts';

	interface Props {
		events: Ref[];
		currentId?: string | null;
	}

	let { events, currentId = null }: Props = $props();
</script>

<!-- Port of templates/admin/calendar/_choose_event_list.html.twig (ADM-015). -->
<p class="mb-2">{$t('labels.choose_an_event_colon')}</p>
<div class="d-flex flex-wrap gap-2" role="toolbar" aria-label={$t('labels.choose_an_event_colon')}>
	{#each events as event (event.id)}
		<a
			class="btn {event.id === currentId ? 'btn-primary' : 'btn-secondary'}"
			href={$adminUrls.calendar(event.id)}
			aria-current={event.id === currentId ? 'page' : undefined}
		>
			{event.name}
		</a>
	{:else}
		<button type="button" class="btn btn-danger" disabled>
			{$t('calendar.modal.no_upcoming_event')}
		</button>
	{/each}
	<a href={$adminUrls.create('events')} class="btn btn-info">
		<i class="fas fa-plus" aria-hidden="true"></i>
		{$t('button.create_new')}
	</a>
</div>
