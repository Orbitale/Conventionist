<script lang="ts">
	/**
	 * Un créneau (FS PROG-04, PROG-05, PROG-10) : le pourvoir s'il est vide, le modifier, le supprimer.
	 * Déplacer un créneau pourvu montre d'abord l'impact sur les inscrits et les bénévoles.
	 */
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import {
		deleteTimeSlot,
		getSessionChangeImpact,
		updateTimeSlot
	} from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import type {
		SessionChangeImpactJsonld,
		TimeSlotForManagerJsonld
	} from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { fetchLocations } from '#lib/events/api.ts';
	import { forForm, notifyEventError } from '#lib/events/errors.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import { navigate } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { confirm, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm, type FormController } from '#lib/ui/form/form.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { dayLabel, dayOf, timeRange } from './days.ts';
	import { choiceInput, defaultChoice, type ImpactChoice } from './impact.ts';
	import ImpactFields from './ImpactFields.svelte';
	import { conflictingSlots, type SlotConflict } from './overlap.ts';
	import PlaceActivity from './PlaceActivity.svelte';
	import { accessText, locationName } from './slot-text.ts';
	import SlotFields from './SlotFields.svelte';
	import { findSlot, slotValues, type SlotValues } from './slots.ts';
	import { slotErrors } from './validate.ts';

	let { slotId }: { slotId: string } = $props();

	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}/schedule`);
	const zone = $derived(workspace.event.timezone);

	let current = $state.raw<TimeSlotForManagerJsonld>();
	let impact = $state.raw<SessionChangeImpactJsonld>();
	let choice = $state<ImpactChoice>();
	let refused = $state.raw<SlotConflict[]>();

	const form: FormController<SlotValues> = createForm<SlotValues, TimeSlotForManagerJsonld>({
		initial: {
			locationId: '',
			startsAt: '',
			endsAt: '',
			exclusive: true,
			proposable: false,
			equipment: '',
			version: 0
		},
		validate: slotErrors,
		submit: async (values) => {
			refused = undefined;
			try {
				return await api(
					updateTimeSlot(slotId, {
						...values,
						equipment: values.equipment.trim() || null,
						...(moved && choice ? choiceInput($state.snapshot(choice)) : {})
					})
				);
			} catch (error) {
				refused = conflictingSlots(error);
				throw forForm(error);
			}
		},
		onSuccess: async () => {
			notifySuccess($_('schedule.form.saved'));
			await query.reload();
		}
	});

	const query = createQuery(async () => {
		const hint = page.url.searchParams.get('day');
		const [found, locations] = await Promise.all([
			findSlot(workspace.id, slotId, zone, hint),
			fetchLocations(workspace.event.venueId)
		]);
		impact = found.slot.session
			? await api(getSessionChangeImpact(found.slot.session.id))
			: undefined;
		choice = impact ? defaultChoice(impact) : undefined;
		current = found.slot;
		form.reset(slotValues(found.slot));
		return { ...found, locations };
	});

	const moved: boolean = $derived(
		current !== undefined &&
			(form.values.locationId !== current.locationId ||
				Date.parse(form.values.startsAt) !== Date.parse(current.startsAt) ||
				Date.parse(form.values.endsAt) !== Date.parse(current.endsAt))
	);

	$effect(() => {
		void [form.values.locationId, form.values.startsAt, form.values.endsAt, form.values.exclusive];
		refused = undefined;
	});

	async function remove(slot: TimeSlotForManagerJsonld, name: string) {
		const agreed = await confirm({
			title: $_('schedule.delete.title'),
			message: $_('schedule.delete.text', {
				values: { location: name, time: timeRange(slot, zone, $_('schedule.nextDay')) }
			}),
			danger: true,
			confirmLabel: $_('schedule.delete.action')
		});
		if (!agreed) return;
		try {
			await api(deleteTimeSlot(slot.id));
			notifySuccess($_('schedule.delete.done'));
			form.reset(slotValues(slot));
			await navigate(`${base}?day=${dayOf(slot.startsAt, zone)}`);
		} catch (error) {
			notifyEventError(error);
			await query.reload();
		}
	}

	const title = $derived(
		current?.session?.title ?? $_(current ? 'schedule.slot.empty' : 'schedule.slot.slot')
	);
</script>

<EventPage {title} crumbs={[{ label: $_('schedule.title'), to: '/schedule' }]}>
	<QueryView {query}>
		{#snippet children({ slot, siblings, day, locations })}
			{const name = $derived(locationName(locations, slot.locationId))}
			<p class="when" data-testid="slot-when">
				<strong>{name}</strong><br />
				{dayLabel(day, $locale ?? DEFAULT_LOCALE)},
				{timeRange(slot, zone, $_('schedule.nextDay'))}
			</p>
			<p>
				<AppLink to={`${base}?day=${day}`}>{$_('schedule.backToDay')}</AppLink>
			</p>
			{#if slot.otherEventOverlaps.length > 0}
				<p class="other">
					{$_('schedule.slot.otherEventTimes', {
						values: {
							times: slot.otherEventOverlaps
								.map((range) => timeRange(range, zone, $_('schedule.nextDay')))
								.join(', ')
						}
					})}
				</p>
			{/if}

			{#if slot.session}
				<section aria-labelledby="session-title">
					<h2 id="session-title">{$_('schedule.slot.session')}</h2>
					<p>
						{[slot.session.hosts.join(', '), accessText(slot.session)].filter(Boolean).join(' · ')}
					</p>
					<p>
						<AppLink to={`${base}/sessions/${slot.session.id}`}>
							{$_('schedule.slot.openSession')}
						</AppLink>
					</p>
				</section>
			{:else}
				<section aria-labelledby="place-title" data-testid="place-activity">
					<h2 id="place-title">{$_('schedule.place.title')}</h2>
					<ReadOnly>
						<PlaceActivity
							eventId={workspace.id}
							target={slot}
							onplaced={(sessionId) => {
								notifySuccess($_('schedule.place.done'));
								void navigate(`${base}/sessions/${sessionId}`);
							}}
						/>
					</ReadOnly>
				</section>
			{/if}

			<section aria-labelledby="edit-title" data-testid="slot-edit">
				<h2 id="edit-title">{$_('schedule.form.editTitle')}</h2>
				<ReadOnly>
					<Form {form} label={$_('schedule.form.editTitle')} onreload={() => query.reload()}>
						<SlotFields
							{form}
							{locations}
							timeZone={zone}
							known={siblings}
							{slotId}
							{refused}
							scheduleBase={base}
						/>
						{#if moved && impact && choice}
							<ImpactFields {impact} bind:choice timeZone={zone} />
						{/if}
					</Form>
				</ReadOnly>
			</section>

			{#if !workspace.readonly}
				<section aria-labelledby="delete-title">
					<h2 id="delete-title">{$_('schedule.delete.heading')}</h2>
					<p class="hint">
						{$_(slot.session ? 'schedule.delete.filled' : 'schedule.delete.help')}
					</p>
					<ActionButton
						kind="danger-tertiary"
						size="field"
						disabled={Boolean(slot.session)}
						onclick={() => void remove(slot, name)}
						testid="slot-delete"
					>
						{$_('schedule.delete.action')}
					</ActionButton>
				</section>
			{/if}
		{/snippet}
	</QueryView>
</EventPage>

<style>
	section {
		margin-top: 2.5rem;
	}
	h2 {
		margin-bottom: 0.75rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.when {
		margin-bottom: 0.5rem;
		font-size: 1.125rem;
	}
	.other {
		max-width: 44rem;
		margin-top: 1rem;
		padding: 0.75rem 1rem;
		border-left: 3px solid var(--cds-support-warning, #f1c21b);
		background: var(--cds-layer-01, #f4f4f4);
	}
	.hint {
		max-width: 44rem;
		margin-bottom: 1rem;
		color: var(--cds-text-secondary, #525252);
	}
</style>
