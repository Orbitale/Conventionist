<script lang="ts">
	/**
	 * Dates et lieu (FS EVT-09). Le déplacement se simule d'abord (`dryRun`) : les créneaux
	 * bénévoles qui sortiraient des nouvelles dates sont listés avant validation ; les créneaux du
	 * programme hors dates bloquent et sont nommés.
	 */
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { changeEventVenue, rescheduleEvent } from '#lib/api/generated/endpoints/event/event.ts';
	import { listOrganizableVenues } from '#lib/api/generated/endpoints/venue/venue.ts';
	import type {
		EventForManagerJsonld,
		ShiftWarningJsonld,
		VenueForOrganizerJsonld
	} from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import ActionModal from '#lib/events/ActionModal.svelte';
	import { fetchAll, fetchLocations } from '#lib/events/api.ts';
	import { periodErrors } from '#lib/events/dates.ts';
	import { conflictCode, conflictNumber, submitting } from '#lib/events/errors.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import PeriodFields from '#lib/events/PeriodFields.svelte';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { timeZoneOptions } from '#lib/events/timezones.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { formatDateTime } from '#lib/i18n/format.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import ConflictList from '#lib/schedule/ConflictList.svelte';
	import { rezone } from '#lib/schedule/days.ts';
	import { conflictingSlots, type SlotConflict } from '#lib/schedule/overlap.ts';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import SelectField from '#lib/ui/form/SelectField.svelte';

	const workspace = useEvent();
	const values = (event: EventForManagerJsonld) => ({
		timezone: event.timezone,
		startsAt: event.startsAt,
		endsAt: event.endsAt,
		version: event.version
	});

	/** Le fuseau ne change plus une fois l'évènement publié (EVT-04). */
	const locked = $derived(workspace.event.status !== 'draft');
	const locations = createQuery(() => fetchLocations(workspace.event.venueId));
	const venues = createQuery(() =>
		fetchAll<VenueForOrganizerJsonld>((range) => api(listOrganizableVenues(range)))
	);

	let blocked = $state.raw<{ slots: SlotConflict[]; count: number }>();
	let warnings = $state.raw<ShiftWarningJsonld[]>();

	const dates = createForm({
		initial: values(workspace.event),
		validate: ({ startsAt, endsAt }) => periodErrors(startsAt, endsAt),
		// Simulation : rien n'est changé tant que la modale n'est pas validée.
		submit: async (input) => {
			blocked = undefined;
			return submitting(async () => {
				try {
					return await api(rescheduleEvent(workspace.id, input, { dryRun: true }));
				} catch (error) {
					if (conflictCode(error) === 'slots_out_of_range') {
						blocked = {
							slots: conflictingSlots(error) ?? [],
							count: conflictNumber(error, 'count')
						};
					}
					throw error;
				}
			});
		},
		onSuccess: (result) => {
			warnings = result.shiftWarnings;
		}
	});

	async function apply() {
		await api(rescheduleEvent(workspace.id, $state.snapshot(dates.values)));
		await workspace.reload();
		dates.reset(values(workspace.event));
		notifySuccess($_('events.reschedule.saved'));
	}

	async function reload() {
		await workspace.reload();
		dates.reset(values(workspace.event));
		venue.reset({ venueId: workspace.event.venueId });
	}

	let zone = workspace.event.timezone;
	$effect(() => {
		const next = dates.values.timezone;
		if (next === zone) return;
		const previous = zone;
		zone = next;
		if (dates.dirty) {
			dates.values.startsAt = rezone(dates.values.startsAt, previous, next);
			dates.values.endsAt = rezone(dates.values.endsAt, previous, next);
		}
	});

	const venue = createForm({
		initial: { venueId: workspace.event.venueId },
		submit: ({ venueId }) =>
			submitting(() =>
				api(changeEventVenue(workspace.id, { venueId, version: workspace.event.version }))
			),
		onSuccess: (event) => {
			workspace.set(event);
			venue.reset({ venueId: event.venueId });
			dates.reset(values(event));
			notifySuccess($_('events.venue.saved', { values: { name: event.venueName } }));
		}
	});

	const venueOptions = (list: VenueForOrganizerJsonld[]) => [
		...(list.some(({ id }) => id === workspace.event.venueId)
			? []
			: [{ value: workspace.event.venueId, label: workspace.event.venueName }]),
		...list.map(({ id, name, city }) => ({ value: id, label: city ? `${name} (${city})` : name }))
	];

	const dateTime = (value: string) =>
		formatDateTime(value, $locale ?? DEFAULT_LOCALE, dates.values.timezone);
</script>

<EventPage title={$_('events.reschedule.title')} section="settings">
	<ReadOnly>
		<section aria-labelledby="dates-title">
			<h2 id="dates-title">{$_('events.reschedule.dates')}</h2>
			<p class="hint">{$_('events.reschedule.help')}</p>
			<Form
				form={dates}
				label={$_('events.reschedule.dates')}
				submitLabel={$_('events.reschedule.check')}
				onreload={reload}
			>
				{#if locked}
					<p class="locked">
						<span>{$_('events.form.timezone')}</span>
						<strong>{dates.values.timezone}</strong>
						<span>{$_('events.form.timezoneLocked')}</span>
					</p>
				{:else}
					<SelectField
						form={dates}
						name="timezone"
						label={$_('events.form.timezone')}
						help={$_('events.form.timezoneHelp')}
						options={timeZoneOptions(dates.values.timezone)}
					/>
				{/if}
				<PeriodFields form={dates} timeZone={dates.values.timezone} />
				{#if blocked}
					<ConflictList
						slots={blocked.slots}
						locations={locations.data ?? []}
						timeZone={workspace.event.timezone}
						title={$_('events.reschedule.outside', { values: { count: blocked.count } })}
						hidden={blocked.count - blocked.slots.length}
						scheduleBase={`/manage/events/${workspace.id}/schedule`}
					/>
				{/if}
			</Form>
		</section>

		<section aria-labelledby="venue-title">
			<h2 id="venue-title">{$_('events.venue.title')}</h2>
			<p class="hint">{$_('events.venue.help')}</p>
			<Form form={venue} label={$_('events.venue.title')} submitLabel={$_('events.venue.submit')}>
				<SelectField
					form={venue}
					name="venueId"
					label={$_('events.form.venue')}
					options={venueOptions(venues.data ?? [])}
				/>
			</Form>
		</section>
	</ReadOnly>
</EventPage>

{#if warnings}
	<ActionModal
		heading={$_('events.reschedule.confirmTitle')}
		submitLabel={$_('events.reschedule.confirm')}
		submit={apply}
		onclose={() => (warnings = undefined)}
		testid="reschedule-confirm"
	>
		<p>
			{$_('events.reschedule.confirmText', {
				values: { start: dateTime(dates.values.startsAt), end: dateTime(dates.values.endsAt) }
			})}
		</p>
		{#if warnings.length > 0}
			<p class="warn">{$_('events.reschedule.shifts', { values: { count: warnings.length } })}</p>
			<ul>
				{#each warnings as shift (shift.shiftId)}
					<li>{shift.postName} — {dateTime(shift.startsAt)}</li>
				{/each}
			</ul>
		{/if}
	</ActionModal>
{/if}

<style>
	.locked {
		display: flex;
		flex-direction: column;
	}
	.locked span {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.75rem;
	}
	section {
		margin-bottom: 3rem;
	}
	h2 {
		margin-bottom: 0.5rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.hint {
		max-width: 44rem;
		color: var(--cds-text-secondary, #525252);
	}
	.warn {
		margin-block: 1rem 0.5rem;
		font-weight: 600;
	}
	ul {
		margin-left: 1.25rem;
		list-style: disc;
	}
</style>
