<script lang="ts">
	/** Tous les évènements de l'instance (FS INST-06). */
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { listMyEvents } from '#lib/api/generated/endpoints/event/event.ts';
	import type { EventSummaryForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { fetchAll } from '#lib/events/api.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import SupervisionList from '#lib/instance/SupervisionList.svelte';
	import type { Supervised } from '#lib/instance/supervision.ts';
	import { eventDates } from '#lib/site/format.ts';
	import Page from '#lib/ui/Page.svelte';

	const query = createQuery(async (): Promise<Supervised[]> => {
		const events = await fetchAll<EventSummaryForManagerJsonld>((page) =>
			api(listMyEvents({ ...page, all: true }))
		);
		return events.map((event) => ({
			id: event.id,
			name: event.name,
			details: [
				eventDates(event, event.timezone, $locale ?? DEFAULT_LOCALE),
				event.venueName,
				$_(`events.status.${event.finished ? 'finished' : event.status}`)
			],
			activeManagers: event.activeManagerCount ?? 0,
			to: `/manage/events/${event.id}`,
			managersTo: `/manage/events/${event.id}/settings/managers`
		}));
	});
</script>

<Page
	title={$_('instance.menu.events')}
	subtitle={$_('instance.supervision.eventsIntro')}
	breadcrumb={[
		{ label: $_('instance.title'), to: '/manage/instance' },
		{ label: $_('instance.menu.events') }
	]}
>
	<SupervisionList {query} emptyTitle={$_('instance.supervision.emptyEvents')} />
</Page>
