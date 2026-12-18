<script lang="ts">
	import PageTitle from '#lib/components/PageTitle.svelte';
	import { goto } from '$app/navigation';
	import { api_call, ApiError } from '#lib/api.ts';
	import Spinner from '#lib/components/display/Spinner.svelte';
	import FieldFeedback from '#lib/components/fields/FieldFeedback.svelte';
	import { describedBy } from '#lib/components/fields/describedby.ts';
	import { errorMessage } from '#lib/errors.ts';
	import { FormState } from '#lib/forms.svelte.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import { session } from '#lib/stores/session.svelte.ts';
	import { toast } from '#lib/toast.svelte.ts';
	import type { ActivitySubmissionPayload, PublicTimeSlotPage } from '#lib/types.ts';
	import EmailField from './EmailField.svelte';
	import SlotSummary from './SlotSummary.svelte';
	import { paths } from './paths.ts';

	interface Props {
		timeSlotId: string;
		/** Data already loaded by the route (`loadOr404`, Q-04); fetched here when absent. */
		initial?: PublicTimeSlotPage | null;
	}

	let { timeSlotId, initial = null }: Props = $props();

	// Port of templates/event/submit_activity_to_slot.html.twig + SubmitActivityToSlotController (PUB-007).
	let data: PublicTimeSlotPage | null = $state(null);
	let loadError: unknown = $state(null);
	const form = new FormState();

	let email = $state('');
	let mode: 'existing' | 'new' = $state('new');
	let activityId: string | null = $state(null);
	let name = $state('');
	let maxParticipants: number | null = $state(null);
	let description = $state('');

	async function refuse(slug: string) {
		toast($t('event.error.cannot_submit_activity_to_slot'), 'danger');
		await goto(paths.event($locale, slug), { replace: true });
	}

	$effect(() => {
		const id = timeSlotId;
		data = null;
		loadError = null;
		(initial
			? Promise.resolve(initial)
			: api_call<PublicTimeSlotPage>('get_public_time_slot', { timeSlotId: id })
		)
			.then(async (result) => {
				// BR-017 + OQ-026: closed slots and events without proposals refuse submissions.
				if (!result.time_slot.can_submit_activity) {
					await refuse(result.event.slug);
					return;
				}
				data = result;
				mode = result.my_activities.length ? 'existing' : 'new';
			})
			.catch((e: unknown) => (loadError = e));
	});

	const DISPLAYED = [
		'email',
		'activity_id',
		'new_activity.name',
		'new_activity.max_number_of_participants',
		'new_activity.description'
	];

	async function submit(event: SubmitEvent) {
		event.preventDefault();
		if (!data) {
			return;
		}
		const payload: ActivitySubmissionPayload = {};
		if (!session.user) {
			payload.email = email;
		}
		if (mode === 'existing' && data.my_activities.length) {
			payload.activity_id = activityId;
		} else {
			payload.new_activity = {
				name,
				description,
				max_number_of_participants: maxParticipants
			};
		}
		const slug = data.event.slug;
		const result = await form.submit(() =>
			api_call('submit_activity_to_slot', { timeSlotId, payload, locale: $locale })
		);
		if (result !== undefined) {
			toast($t('event.activity.submit_activity.success'));
			await goto(paths.event($locale, slug));
		} else if (form.error instanceof ApiError && form.error.code === 'conflict') {
			await refuse(slug);
		}
	}

	let otherErrors = $derived(form.otherErrors(DISPLAYED));
</script>

<PageTitle parts={[$t('event.submit_activity'), data?.event.name]} />

{#if loadError}
	<div class="alert alert-danger" role="alert">{errorMessage(loadError, $t)}</div>
{:else if !data}
	<Spinner />
{:else}
	<a href={paths.event($locale, data.event.slug)} class="btn btn-link px-0 mb-2">
		<i class="fas fa-arrow-left" aria-hidden="true"></i>
		{$t('link.back_to_event')}
	</a>
	<h1 class="display-6 fw-bold text-center mb-4">{$t('event.submit_activity')}</h1>

	<div class="row g-4">
		<div class="col-lg-4">
			<SlotSummary eventName={data.event.name} slot={data.time_slot} />
		</div>
		<div class="col-lg-8">
			<form novalidate onsubmit={submit} aria-label={$t('event.submit_activity')}>
				{#if form.error && !(form.error instanceof ApiError && form.error.code === 'validation_failed')}
					<div class="alert alert-danger" role="alert">{errorMessage(form.error, $t)}</div>
				{/if}
				{#if otherErrors.length}
					<div class="alert alert-danger" role="alert">
						{#each otherErrors as violation, index (index)}
							<div>{$t(violation.message, violation.params)}</div>
						{/each}
					</div>
				{/if}

				<EmailField id="submit-email" bind:value={email} errors={form.errors('email')} />

				{#snippet newActivityFields()}
					<div class="row mb-3">
						<label class="col-sm-4 col-form-label" for="new-activity-name">
							{$t('labels.name')}<span class="text-danger" aria-hidden="true"> *</span>
						</label>
						<div class="col-sm-8">
							<input
								id="new-activity-name"
								type="text"
								class="form-control"
								class:is-invalid={form.errors('new_activity.name').length > 0}
								maxlength="255"
								bind:value={name}
								required
								aria-describedby={describedBy(
									'new-activity-name',
									form.errors('new_activity.name')
								)}
							/>
							<FieldFeedback id="new-activity-name" errors={form.errors('new_activity.name')} />
						</div>
					</div>
					<div class="row mb-3">
						<label class="col-sm-4 col-form-label" for="new-activity-max">
							{$t('labels.max_number_of_participants')}
						</label>
						<div class="col-sm-8">
							<input
								id="new-activity-max"
								type="number"
								min="0"
								step="1"
								class="form-control"
								class:is-invalid={form.errors('new_activity.max_number_of_participants').length > 0}
								bind:value={maxParticipants}
								aria-describedby={describedBy(
									'new-activity-max',
									form.errors('new_activity.max_number_of_participants')
								)}
							/>
							<FieldFeedback
								id="new-activity-max"
								errors={form.errors('new_activity.max_number_of_participants')}
							/>
						</div>
					</div>
					<div class="row mb-3">
						<label class="col-sm-4 col-form-label" for="new-activity-description">
							{$t('labels.description')}
						</label>
						<div class="col-sm-8">
							<textarea
								id="new-activity-description"
								class="form-control"
								rows="5"
								bind:value={description}></textarea>
						</div>
					</div>
				{/snippet}

				{#if data.my_activities.length}
					<div class="accordion mb-3">
						<div class="accordion-item">
							<h2 class="accordion-header">
								<button
									type="button"
									class="accordion-button"
									class:collapsed={mode !== 'existing'}
									aria-expanded={mode === 'existing'}
									aria-controls="select-activity"
									onclick={() => (mode = 'existing')}
								>
									{$t('event.activity.submit_activity.select_existing_activity')}
								</button>
							</h2>
							<div
								id="select-activity"
								class="accordion-collapse collapse"
								class:show={mode === 'existing'}
							>
								<div class="accordion-body">
									<label class="form-label" for="my-activity">
										{$t('event.activity.submit_activity.selected_activity')}
									</label>
									<select
										id="my-activity"
										class="form-select"
										class:is-invalid={form.errors('activity_id').length > 0}
										bind:value={activityId}
										aria-describedby={describedBy('my-activity', form.errors('activity_id'))}
									>
										<option value={null}></option>
										{#each data.my_activities as activity (activity.id)}
											<option value={activity.id}>{activity.name}</option>
										{/each}
									</select>
									<FieldFeedback id="my-activity" errors={form.errors('activity_id')} />
								</div>
							</div>
						</div>
						<div class="accordion-item">
							<h2 class="accordion-header">
								<button
									type="button"
									class="accordion-button"
									class:collapsed={mode !== 'new'}
									aria-expanded={mode === 'new'}
									aria-controls="create-activity"
									onclick={() => (mode = 'new')}
								>
									{$t('event.activity.submit_activity.create_new_activity')}
								</button>
							</h2>
							<div
								id="create-activity"
								class="accordion-collapse collapse"
								class:show={mode === 'new'}
							>
								<div class="accordion-body">
									{@render newActivityFields()}
								</div>
							</div>
						</div>
					</div>
				{:else}
					<fieldset>
						<legend class="h5">{$t('event.activity.submit_activity.create_new_activity')}</legend>
						{@render newActivityFields()}
					</fieldset>
				{/if}

				<button type="submit" class="btn btn-primary" disabled={form.submitting}>
					{#if form.submitting}
						<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
					{/if}
					{$t('event.activity.submit_activity.submit_button')}
				</button>
			</form>
		</div>
	</div>
{/if}
