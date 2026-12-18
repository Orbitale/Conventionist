<script lang="ts">
	/**
	 * Zone des évènements : nourrit le sélecteur d'évènement courant (FS P-2) avec les évènements que
	 * le compte gère ou dont il dirige une équipe bénévole. L'échec de cette lecture n'empêche pas les pages de s'afficher.
	 */
	import type { Snippet } from 'svelte';
	import { api } from '#lib/api/errors.ts';
	import { listMyEvents } from '#lib/api/generated/endpoints/event/event.ts';
	import type { EventSummaryForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { setManageEvents } from '#lib/manage/layout/manage-context.svelte.ts';
	import RequireRight from '#lib/session/RequireRight.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { collection } from '#lib/ui/list/hydra.ts';
	import { fetchMyTeams } from '#lib/volunteers/api.ts';

	let { children }: { children: Snippet } = $props();

	const mine = createQuery(async () => {
		const [events, teams] = await Promise.all([
			api(listMyEvents({ itemsPerPage: 100 })).then(
				(data) => collection<EventSummaryForManagerJsonld>(data).member
			),
			session.account?.leadsTeam ? fetchMyTeams() : []
		]);
		return { events, teams };
	});
	$effect(() => {
		if (!mine.data) return;
		const { events, teams } = mine.data;
		const names = new Map([
			...events
				.filter((event) => event.status !== 'archived')
				.map(({ id, name }) => [id, name] as const),
			...teams.map(({ eventId, eventName }) => [eventId, eventName] as const)
		]);
		setManageEvents([...names].map(([id, name]) => ({ id, name })));
	});
</script>

<RequireRight right="events">{@render children()}</RequireRight>
