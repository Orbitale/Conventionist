<script lang="ts">
	/** Créer un créneau (FS PROG-02), prérempli depuis la frise ou la liste par l'URL. */
	import { untrack } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { createTimeSlot } from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { fetchLocations } from '#lib/events/api.ts';
	import { forForm } from '#lib/events/errors.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import { navigate } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { dayOf, defaultDay, eventDays, fromWall } from '#lib/schedule/days.ts';
	import { conflictingSlots, type SlotConflict } from '#lib/schedule/overlap.ts';
	import SlotFields from '#lib/schedule/SlotFields.svelte';
	import { fetchSlots, type SlotValues } from '#lib/schedule/slots.ts';
	import { slotErrors } from '#lib/schedule/validate.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}/schedule`);
	const zone = $derived(workspace.event.timezone);

	const initial = untrack((): SlotValues => {
		const params = page.url.searchParams;
		const days = eventDays(workspace.event, zone);
		const day = params.get('day') ?? defaultDay(days, new Date(), zone);
		return {
			locationId: params.get('location') ?? '',
			startsAt: fromWall(params.get('start') ?? `${day}T10:00`, zone) ?? '',
			endsAt: fromWall(params.get('end') ?? `${day}T12:00`, zone) ?? '',
			exclusive: true,
			proposable: false,
			equipment: '',
			version: 0
		};
	});

	let refused = $state.raw<SlotConflict[]>();
	const form = createForm({
		initial,
		validate: slotErrors,
		submit: async ({ locationId, startsAt, endsAt, exclusive, proposable, equipment }) => {
			refused = undefined;
			try {
				return await api(
					createTimeSlot(workspace.id, {
						locationId,
						startsAt,
						endsAt,
						exclusive,
						proposable,
						equipment: equipment.trim() || null
					})
				);
			} catch (error) {
				refused = conflictingSlots(error);
				throw forForm(error);
			}
		},
		onSuccess: async (slot) => {
			notifySuccess($_('schedule.form.created'));
			await navigate(`${base}/slots/${slot.id}?day=${dayOf(slot.startsAt, zone)}`, {
				replace: true
			});
		}
	});

	// Un refus ne vaut que pour les valeurs envoyées.
	$effect(() => {
		void [form.values.locationId, form.values.startsAt, form.values.endsAt, form.values.exclusive];
		refused = undefined;
	});

	const locations = createQuery(() => fetchLocations(workspace.event.venueId));
	const day = $derived(form.values.startsAt ? dayOf(form.values.startsAt, zone) : undefined);
	const known = createQuery(() => (day ? fetchSlots(workspace.id, day) : Promise.resolve([])));
</script>

<EventPage
	title={$_('schedule.actions.newSlot')}
	crumbs={[{ label: $_('schedule.title'), to: '/schedule' }]}
>
	<ReadOnly>
		<QueryView query={locations}>
			{#snippet children(nodes)}
				<Form {form} submitLabel={$_('schedule.form.create')} guard={false}>
					<SlotFields
						{form}
						locations={nodes}
						timeZone={zone}
						known={known.data ?? []}
						{refused}
						scheduleBase={base}
					/>
					{#snippet actions()}
						<ActionButton
							kind="secondary"
							write={false}
							onclick={() => void navigate(day ? `${base}?day=${day}` : base)}
						>
							{$_('ui.confirm.cancel')}
						</ActionButton>
					{/snippet}
				</Form>
			{/snippet}
		</QueryView>
	</ReadOnly>
</EventPage>
