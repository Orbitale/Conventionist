<script lang="ts">
	/**
	 * Créer un évènement (FS EVT-02), par étapes : (1) nom, lieu autorisé (ROL-03), description ;
	 * (2) fuseau, dates et ouvertures — l'évènement est créé en brouillon ; (3) facultatif :
	 * co-gestionnaires.
	 */
	import { ProgressIndicator, ProgressStep } from 'carbon-components-svelte';
	import { tick } from 'svelte';
	import { MediaQuery } from 'svelte/reactivity';
	import { _ } from 'svelte-i18n';
	import { api, ValidationError } from '#lib/api/errors.ts';
	import { createEvent } from '#lib/api/generated/endpoints/event/event.ts';
	import { listOrganizableVenues } from '#lib/api/generated/endpoints/venue/venue.ts';
	import type {
		EventForManagerJsonld,
		VenueForOrganizerJsonld
	} from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { fetchAll } from '#lib/events/api.ts';
	import { periodErrors } from '#lib/events/dates.ts';
	import { submitting } from '#lib/events/errors.ts';
	import ManagersPanel from '#lib/events/ManagersPanel.svelte';
	import { navigate } from '#lib/events/navigate.ts';
	import PeriodFields from '#lib/events/PeriodFields.svelte';
	import RichTextField from '#lib/events/RichTextField.svelte';
	import { timeZoneOptions } from '#lib/events/timezones.ts';
	import { rezone } from '#lib/schedule/days.ts';
	import RequireRight from '#lib/session/RequireRight.svelte';
	import { loadSession } from '#lib/session/session.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import CheckboxField from '#lib/ui/form/CheckboxField.svelte';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import SelectField from '#lib/ui/form/SelectField.svelte';
	import TextField from '#lib/ui/form/TextField.svelte';
	import Page from '#lib/ui/Page.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { deviceTimeZone } from '#lib/ui/time/event-time.ts';

	const wide = new MediaQuery('(min-width: 42rem)', true);
	let step = $state<0 | 1 | 2>(0);
	let created = $state.raw<EventForManagerJsonld>();

	const venues = createQuery(() =>
		fetchAll<VenueForOrganizerJsonld>((range) => api(listOrganizableVenues(range)))
	);

	async function goToStep(next: 0 | 1 | 2) {
		step = next;
		await tick();
		document.getElementById(`event-step-${next}`)?.focus();
	}

	const place = createForm({
		initial: { name: '', venueId: '', description: '' },
		validate: ({ name, venueId }) => ({
			name: name.trim() === '' ? $_('events.form.nameRequired') : undefined,
			venueId: venueId === '' ? $_('events.form.venueRequired') : undefined
		}),
		submit: () => Promise.resolve(),
		onSuccess: () => goToStep(1)
	});

	const when = createForm({
		initial: {
			timezone: deviceTimeZone(),
			startsAt: '',
			endsAt: '',
			proposalsOpen: false,
			registrationsOpen: false,
			volunteerApplicationsOpen: false
		},
		validate: ({ startsAt, endsAt }) => periodErrors(startsAt, endsAt),
		submit: async (settings) => {
			const { name, venueId, description } = $state.snapshot(place.values);
			try {
				return await submitting(() =>
					api(
						createEvent({
							name: name.trim(),
							venueId,
							description: description || null,
							...settings
						})
					)
				);
			} catch (error) {
				// Un refus du nom ou du lieu se corrige à l'étape qui les demande.
				const first =
					error instanceof ValidationError
						? error.violations.filter(({ propertyPath }) => propertyPath in place.values)
						: [];
				if (first.length === 0) throw error;
				await goToStep(0);
				place.setErrors(
					Object.fromEntries(first.map(({ propertyPath, message }) => [propertyPath, message]))
				);
				throw error;
			}
		},
		onSuccess: async (event) => {
			created = event;
			notifySuccess($_('events.create.created', { values: { name: event.name } }));
			await loadSession(true).catch(() => undefined);
			await goToStep(2);
		}
	});

	// Changer de fuseau garde les heures saisies : « 10 h » reste « 10 h ».
	let zone = when.values.timezone;
	$effect(() => {
		const next = when.values.timezone;
		if (next === zone) return;
		const previous = zone;
		zone = next;
		when.values.startsAt = rezone(when.values.startsAt, previous, next);
		when.values.endsAt = rezone(when.values.endsAt, previous, next);
	});
</script>

<RequireRight right="events.create">
	<Page
		title={$_('events.create.title')}
		breadcrumb={[
			{ label: $_('events.list.title'), to: '/manage/events' },
			{ label: $_('events.create.title') }
		]}
	>
		<ProgressIndicator
			currentIndex={step}
			vertical={!wide.current}
			spaceEqually={wide.current}
			preventChangeOnClick
		>
			<ProgressStep complete={step > 0} label={$_('events.create.step1')} />
			<ProgressStep complete={step > 1} label={$_('events.create.step2')} />
			<ProgressStep label={$_('events.create.step3')} />
		</ProgressIndicator>

		{#if step === 0}
			<section aria-labelledby="event-step-0">
				<h2 id="event-step-0" tabindex="-1">{$_('events.create.step1')}</h2>
				<QueryView
					query={venues}
					isEmpty={(list) => list.length === 0}
					emptyTitle={$_('events.create.noVenueTitle')}
					emptyText={$_('events.create.noVenueText')}
				>
					{#snippet emptyActions()}
						<AppLink to="/manage/venues">{$_('events.create.toVenues')}</AppLink>
					{/snippet}
					{#snippet children(list)}
						<Form form={place} submitLabel={$_('events.create.next')}>
							<TextField
								form={place}
								name="name"
								label={$_('events.form.name')}
								maxlength={LIMITS.name}
								required
							/>
							<SelectField
								form={place}
								name="venueId"
								label={$_('events.form.venue')}
								help={$_('events.form.venueHelp')}
								required
								options={[
									{ value: '', label: $_('events.form.chooseVenue') },
									...list.map((venue) => ({
										value: venue.id,
										label: venue.city ? `${venue.name} (${venue.city})` : venue.name
									}))
								]}
							/>
							<RichTextField
								form={place}
								name="description"
								label={$_('events.form.description')}
								help={$_('events.form.descriptionLater')}
							/>
						</Form>
					{/snippet}
				</QueryView>
			</section>
		{:else if step === 1}
			<section aria-labelledby="event-step-1">
				<h2 id="event-step-1" tabindex="-1">{$_('events.create.step2')}</h2>
				<p class="hint">{$_('events.create.step2Help')}</p>
				<Form form={when} submitLabel={$_('events.create.submit')}>
					<SelectField
						form={when}
						name="timezone"
						label={$_('events.form.timezone')}
						help={$_('events.form.timezoneHelp')}
						options={timeZoneOptions(when.values.timezone)}
					/>
					<PeriodFields form={when} timeZone={when.values.timezone} />
					<fieldset>
						<legend>{$_('events.create.openings')}</legend>
						<CheckboxField
							form={when}
							name="proposalsOpen"
							label={$_('events.openings.proposalsOpen')}
						/>
						<CheckboxField
							form={when}
							name="registrationsOpen"
							label={$_('events.openings.registrationsOpen')}
						/>
						<CheckboxField
							form={when}
							name="volunteerApplicationsOpen"
							label={$_('events.openings.volunteersOpen')}
							help={$_('events.create.openingsHelp')}
						/>
					</fieldset>
					{#snippet actions()}
						<ActionButton kind="secondary" write={false} onclick={() => void goToStep(0)}>
							{$_('events.create.back')}
						</ActionButton>
					{/snippet}
				</Form>
			</section>
		{:else if created}
			<section aria-labelledby="event-step-2">
				<h2 id="event-step-2" tabindex="-1">{$_('events.create.step3')}</h2>
				<p class="hint">{$_('events.create.step3Help', { values: { name: created.name } })}</p>
				<ActionButton
					write={false}
					onclick={() => void navigate(`/manage/events/${created?.id}`)}
					testid="event-open"
				>
					{$_('events.create.open')}
				</ActionButton>
				<ManagersPanel eventId={created.id} eventName={created.name} />
			</section>
		{/if}
	</Page>
</RequireRight>

<style>
	fieldset {
		display: flex;
		flex-direction: column;
		gap: 0.75rem;
		min-width: 0;
		margin: 0;
		padding: 0;
		border: 0;
	}
	legend {
		margin-bottom: 0.75rem;
		font-size: 0.875rem;
		font-weight: 600;
	}
	section {
		margin-top: 2rem;
	}
	h2 {
		margin-bottom: 0.75rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	h2:focus {
		outline: none;
	}
	.hint {
		max-width: 44rem;
		margin-bottom: 1rem;
		color: var(--cds-text-secondary, #525252);
	}
</style>
