<script lang="ts">
	import PageTitle from '#lib/components/PageTitle.svelte';
	import { goto } from '$app/navigation';
	import { api_call, ApiError } from '#lib/api.ts';
	import { accountsEnabled } from '#lib/instances.svelte.ts';
	import Spinner from '#lib/components/display/Spinner.svelte';
	import FieldFeedback from '#lib/components/fields/FieldFeedback.svelte';
	import { describedBy } from '#lib/components/fields/describedby.ts';
	import { errorMessage } from '#lib/errors.ts';
	import { FormState } from '#lib/forms.svelte.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import { session } from '#lib/stores/session.svelte.ts';
	import { toast } from '#lib/toast.svelte.ts';
	import type { AttendeeRegistrationPayload, PublicScheduledActivityPage } from '#lib/types.ts';
	import EmailField from './EmailField.svelte';
	import SlotSummary from './SlotSummary.svelte';
	import { paths } from './paths.ts';

	interface Props {
		scheduledActivityId: string;
		/** Data already loaded by the route (`loadOr404`, Q-04); fetched here when absent. */
		initial?: PublicScheduledActivityPage | null;
	}

	let { scheduledActivityId, initial = null }: Props = $props();

	// Port of templates/event/register_to_activity.html.twig + ActivityAttendeeRegisterController (PUB-006).
	let data: PublicScheduledActivityPage | null = $state(null);
	let loadError: unknown = $state(null);
	const form = new FormState();

	let email = $state('');
	let name = $state('');
	let numberOfAttendees: number | null = $state(1);

	async function leave(slug: string, key: string) {
		toast($t(key), 'danger');
		await goto(paths.event($locale, slug), { replace: true });
	}

	$effect(() => {
		const id = scheduledActivityId;
		data = null;
		loadError = null;
		(initial
			? Promise.resolve(initial)
			: api_call<PublicScheduledActivityPage>('get_public_scheduled_activity', {
					scheduledActivityId: id
				})
		)
			.then(async (result) => {
				if (!result.scheduled_activity.can_be_registered_to) {
					await leave(result.event.slug, 'event.error.cannot_register_to_activity');
					return;
				}
				if (result.already_registered) {
					await leave(result.event.slug, 'event.error.already_registered_to_activity');
					return;
				}
				data = result;
				// BR-032: the name defaults to the username; not in the local targets, whose user is the
				// built-in "local-admin" (Q-33).
				name = accountsEnabled() ? (session.user?.username ?? '') : '';
			})
			.catch((e: unknown) => (loadError = e));
	});

	async function submit(event: SubmitEvent) {
		event.preventDefault();
		if (!data) {
			return;
		}
		const payload: AttendeeRegistrationPayload = {
			name,
			number_of_attendees: numberOfAttendees ?? 0
		};
		if (!session.user) {
			payload.email = email;
		}
		const slug = data.event.slug;
		const result = await form.submit(() =>
			api_call('register_attendee', { scheduledActivityId, payload, locale: $locale })
		);
		if (result !== undefined) {
			toast($t('event.activity.register_as_attendee.success'));
			await goto(paths.event($locale, slug));
		} else if (form.error instanceof ApiError && form.error.code === 'already_registered') {
			// Q-03: registered meanwhile (another tab): the event page shows "You are registered!".
			await leave(slug, 'event.error.already_registered_to_activity');
		} else if (form.error instanceof ApiError && form.error.code === 'conflict') {
			await leave(slug, 'event.error.cannot_register_to_activity');
		}
	}

	let otherErrors = $derived(form.otherErrors(['email', 'name', 'number_of_attendees']));
</script>

<PageTitle parts={[$t('event.activity_registration'), data?.event.name]} />

{#if loadError}
	<div class="alert alert-danger" role="alert">{errorMessage(loadError, $t)}</div>
{:else if !data}
	<Spinner />
{:else}
	<a href={paths.event($locale, data.event.slug)} class="btn btn-link px-0 mb-2">
		<i class="fas fa-arrow-left" aria-hidden="true"></i>
		{$t('link.back_to_event')}
	</a>
	<h1 class="display-6 fw-bold text-center mb-4">{$t('event.activity_registration')}</h1>

	<div class="row g-4">
		<div class="col-lg-4">
			<SlotSummary
				eventName={data.event.name}
				activityName={data.scheduled_activity.activity_name}
				slot={data.time_slot}
			/>
		</div>
		<div class="col-lg-8">
			<form novalidate onsubmit={submit} aria-label={$t('event.activity_registration')}>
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

				<EmailField id="register-email" bind:value={email} errors={form.errors('email')} />

				<div class="row mb-3">
					<label class="col-sm-4 col-form-label" for="register-name">
						{$t('event.activity.register_as_attendee.form.name')}<span
							class="text-danger"
							aria-hidden="true"
						>
							*
						</span>
					</label>
					<div class="col-sm-8">
						<input
							id="register-name"
							type="text"
							class="form-control"
							class:is-invalid={form.errors('name').length > 0}
							maxlength="255"
							required
							bind:value={name}
							aria-describedby={describedBy('register-name', form.errors('name'))}
						/>
						<FieldFeedback id="register-name" errors={form.errors('name')} />
					</div>
				</div>
				<div class="row mb-3">
					<label class="col-sm-4 col-form-label" for="register-number">
						{$t('event.activity.register_as_attendee.form.numberOfAttendees')}<span
							class="text-danger"
							aria-hidden="true"
						>
							*
						</span>
					</label>
					<div class="col-sm-8">
						<input
							id="register-number"
							type="number"
							min="1"
							step="1"
							class="form-control"
							class:is-invalid={form.errors('number_of_attendees').length > 0}
							required
							bind:value={numberOfAttendees}
							aria-describedby={describedBy('register-number', form.errors('number_of_attendees'))}
						/>
						<FieldFeedback id="register-number" errors={form.errors('number_of_attendees')} />
					</div>
				</div>

				<button type="submit" class="btn btn-primary" disabled={form.submitting}>
					{#if form.submitting}
						<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
					{/if}
					{$t('event.activity.register_as_attendee.submit')}
				</button>
			</form>
		</div>
	</div>
{/if}
