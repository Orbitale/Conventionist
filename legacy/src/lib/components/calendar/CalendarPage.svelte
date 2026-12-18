<script lang="ts">
	import { adminUrls } from '#lib/admin/paths.ts';
	import { goto } from '$app/navigation';
	import {
		eventTooltip,
		statesQuery,
		type CalendarSelection,
		type CalendarViewState
	} from '#lib/admin/calendar.ts';
	import { decideSchedule } from '#lib/admin/schedules.ts';
	import { api_call, ApiError } from '#lib/api.ts';
	import Spinner from '#lib/components/display/Spinner.svelte';
	import PageTitle from '#lib/components/PageTitle.svelte';
	import { errorMessage } from '#lib/errors.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import { toast } from '#lib/toast.svelte.ts';
	import type { CalendarData, ScheduledActivityState, TimeSlot } from '#lib/types.ts';
	import { formatDateTimeRange, toLocalDateTime } from '#lib/utils/format.ts';
	import CalendarFilters from './CalendarFilters.svelte';
	import CalendarModal from './CalendarModal.svelte';
	import CalendarSlotForm from './CalendarSlotForm.svelte';
	import EventCalendar from './EventCalendar.svelte';
	import EventPicker from './EventPicker.svelte';

	interface Props {
		eventId: string;
		states: ScheduledActivityState[];
	}

	let { eventId, states }: Props = $props();

	// Port of templates/admin/calendar/calendar_event.html.twig + CalendarController (ADM-016).
	let data: CalendarData | null = $state(null);
	/** Bumped on every load: the calendar is re-created, so that no draft survives (Q-27). */
	let version = $state(0);
	let error: unknown = $state(null);
	let selection: CalendarSelection | null = $state(null);
	let busy = $state(false);
	let calendar: EventCalendar | undefined = $state();
	let reloadCounter = $state(0);
	/** Day and scroll of the calendar before it is re-created, restored by the new one (N-05). */
	let restore: CalendarViewState | null = $state(null);

	$effect(() => {
		void reloadCounter;
		const params = { eventId, states: [...states] };
		error = null;
		api_call<CalendarData>('get_calendar_data', params)
			.then((result) => {
				restore = calendar?.viewState() ?? null;
				data = result;
				version++;
			})
			.catch(async (e: unknown) => {
				if (e instanceof ApiError && e.code === 'not_found') {
					// Legacy: flash warning "Event not found." + back to the event picker.
					toast($t('calendar.event_not_found'), 'warning');
					await goto($adminUrls.calendar(), { replace: true });
					return;
				}
				error = e;
			});
	});

	function reload() {
		selection = null;
		reloadCounter++;
	}

	async function decide(id: string, decision: 'accept' | 'reject') {
		busy = true;
		try {
			if (await decideSchedule(id, decision)) {
				reload();
			}
		} finally {
			busy = false;
		}
	}

	function createSlot(slot: { boothId: string; startsAt: string; endsAt: string }) {
		return api_call<TimeSlot>('create_time_slot_from_calendar', { eventId, ...slot });
	}

	/**
	 * ADM-017: save a slot drawn on a booth row (same validation as the CRUD, BR-046). The modal's
	 * Save button is the confirmation (Q-29).
	 */
	async function saveSlot(slot: Extract<CalendarSelection, { kind: 'new_slot' }>) {
		busy = true;
		try {
			await createSlot({
				boothId: slot.boothId,
				startsAt: toLocalDateTime(slot.start),
				endsAt: toLocalDateTime(slot.end)
			});
			toast($t('calendar.slot_created'));
			calendar?.removeEvent(slot.id);
			reload();
		} catch (e) {
			const violations = e instanceof ApiError ? e.violations.filter((v) => v.message) : [];
			toast(
				violations.length
					? violations.map((v) => $t(v.message, v.params)).join(' ')
					: errorMessage(e, $t),
				'danger'
			);
		} finally {
			busy = false;
		}
	}

	/** Q-30: the form alternative to drawing; errors stay on the form. */
	async function createFromForm(slot: { boothId: string; startsAt: string; endsAt: string }) {
		const created = await createSlot(slot);
		toast($t('calendar.slot_created'));
		reload();
		return created;
	}

	/** A draft was never saved: removing it needs no confirmation (Q-29). */
	function removeSlot(id: string) {
		calendar?.removeEvent(id);
		selection = null;
	}

	function applyFilters(next: ScheduledActivityState[]) {
		void goto(`${$adminUrls.calendar(eventId)}${statesQuery(next)}`);
	}

	/** Q-26: full name, state and period of an event, as its tooltip. */
	function describe(
		event: {
			title: unknown;
			start: Date;
			end: Date;
			id: string | number;
			extendedProps: Record<string, unknown>;
		},
		timeText: string
	): string {
		const props = event.extendedProps;
		const period =
			formatDateTimeRange(toLocalDateTime(event.start), toLocalDateTime(event.end), $locale) ||
			timeText;
		if (props.type === 'activity') {
			const state =
				typeof props.state === 'string' ? $t(`scheduled_activity.state.${props.state}`) : '';
			return eventTooltip([typeof event.title === 'string' ? event.title : '', state, period]);
		}
		return eventTooltip([
			String(event.id).startsWith('{generated-')
				? $t('calendar.tooltip.unsaved')
				: $t('calendar.tooltip.empty_slot'),
			period
		]);
	}
</script>

<PageTitle parts={[data?.event.name, $t('labels.calendar')]} admin />

<h1 class="h3 mb-3">{$t('labels.calendar')}</h1>

{#if error}
	<div class="alert alert-danger" role="alert">{errorMessage(error, $t)}</div>
{:else if !data}
	<Spinner />
{:else}
	<EventPicker events={data.events} currentId={data.event.id} />
	<hr />
	<h2 class="h4">{$t('labels.event_colon')} {data.event.name}</h2>
	{#key data.filter_states.join()}
		<CalendarFilters states={data.filter_states} onApply={applyFilters} />
	{/key}
	{#if data.can_create_time_slots}
		<p class="small text-body-secondary">
			<i class="fas fa-circle-info" aria-hidden="true"></i>
			{$t('calendar.selection_help')}
		</p>
		{#if data.resources.length > 0}
			<CalendarSlotForm
				resources={data.resources}
				startsAt={data.event.starts_at}
				onCreate={createFromForm}
			/>
		{/if}
	{/if}
	{#if data.resources.length === 0}
		<div class="alert alert-info" role="status">{$t('calendar.no_resources')}</div>
	{/if}
	{#key version}
		<EventCalendar
			bind:this={calendar}
			resources={data.resources}
			entries={data.entries}
			locale={$locale}
			startsAt={data.event.starts_at}
			endsAt={data.event.ends_at}
			hours={data.hours}
			selectable={data.can_create_time_slots}
			unsavedTitle={$t('calendar.modal.unconfigured_timeslot')}
			freeLabel={$t('calendar.free_slot')}
			{restore}
			{describe}
			onSelect={(value) => (selection = value)}
		/>
	{/key}
{/if}

<CalendarModal
	{selection}
	{busy}
	onClose={() => (selection = null)}
	onAccept={(id) => decide(id, 'accept')}
	onReject={(id) => decide(id, 'reject')}
	onSaveSlot={saveSlot}
	onRemoveSlot={removeSlot}
/>
