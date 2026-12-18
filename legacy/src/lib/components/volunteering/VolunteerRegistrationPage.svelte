<script lang="ts">
	import { goto } from '$app/navigation';
	import { api_call, ApiError } from '#lib/api.ts';
	import { accountsEnabled } from '#lib/instances.svelte.ts';
	import Spinner from '#lib/components/display/Spinner.svelte';
	import FieldFeedback from '#lib/components/fields/FieldFeedback.svelte';
	import { describedBy } from '#lib/components/fields/describedby.ts';
	import PageTitle from '#lib/components/PageTitle.svelte';
	import EmailField from '#lib/components/public/EmailField.svelte';
	import { paths } from '#lib/components/public/paths.ts';
	import { errorMessage } from '#lib/errors.ts';
	import { FormState } from '#lib/forms.svelte.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import { session } from '#lib/stores/session.svelte.ts';
	import { toast } from '#lib/toast.svelte.ts';
	import type { VolunteerRegistrationPage, VolunteerRegistrationPayload } from '#lib/types.ts';
	import { formatDateRange, fromDateTimeInput } from '#lib/utils/format.ts';

	interface Props {
		slug: string;
		/** Data already loaded by the route (`loadOr404`, Q-04); fetched here when absent. */
		initial?: VolunteerRegistrationPage | null;
	}

	let { slug, initial = null }: Props = $props();

	// V-06 (docs/VOLUNTEERS.md C.4, COMMANDS.md §12.8): the public volunteer application form.
	let data: VolunteerRegistrationPage | null = $state(null);
	let loadError: unknown = $state(null);
	const form = new FormState();

	let email = $state('');
	let name = $state('');
	let phone = $state('');
	let skills = $state('');
	let message = $state('');
	let teamIds: string[] = $state([]);
	let availabilities: { starts_at: string; ends_at: string }[] = $state([]);
	/** Anonymous web visitors: the application is recorded, an e-mail lets them choose a password. */
	let submitted = $state(false);

	$effect(() => {
		const current = slug;
		data = null;
		loadError = null;
		(initial
			? Promise.resolve(initial)
			: api_call<VolunteerRegistrationPage>('get_volunteer_registration', { slug: current })
		)
			.then((result) => {
				data = result;
				// BR-032 like the attendee form: the username of a web user, never "local-admin" (Q-33).
				name = accountsEnabled() ? (session.user?.username ?? '') : '';
			})
			.catch((e: unknown) => (loadError = e));
	});

	function addAvailability() {
		const day = data?.event.starts_at.slice(0, 10) ?? '';
		availabilities.push({
			starts_at: day ? `${day}T08:00` : '',
			ends_at: day ? `${day}T20:00` : ''
		});
	}

	async function submit(event: SubmitEvent) {
		event.preventDefault();
		if (!data) {
			return;
		}
		const payload: VolunteerRegistrationPayload = {
			name,
			phone: phone.trim() || null,
			skills: skills
				.split(',')
				.map((skill) => skill.trim())
				.filter(Boolean),
			team_ids: teamIds,
			availabilities: availabilities.map((a) => ({
				starts_at: fromDateTimeInput(a.starts_at),
				ends_at: fromDateTimeInput(a.ends_at)
			})),
			message
		};
		if (!session.user) {
			payload.email = email;
		}
		const result = await form.submit(() =>
			api_call('register_volunteer', { eventId: data?.event.id, payload, locale: $locale })
		);
		if (result !== undefined) {
			toast($t('volunteering.public.success'));
			if (session.user) {
				await goto(paths.myVolunteering($locale, data.event.slug));
			} else {
				submitted = true;
			}
		} else if (
			form.error instanceof ApiError &&
			form.error.message === 'errors.volunteer_already_registered'
		) {
			await goto(paths.myVolunteering($locale, data.event.slug));
		}
	}

	let otherErrors = $derived(
		form.otherErrors(['email', 'name', 'phone', 'skills', 'team_ids', 'availabilities'])
	);
</script>

<PageTitle parts={[$t('volunteering.public.title'), data?.event.name]} />

{#if loadError}
	<div class="alert alert-danger" role="alert">{errorMessage(loadError, $t)}</div>
{:else if !data}
	<Spinner />
{:else}
	<a href={paths.event($locale, data.event.slug)} class="btn btn-link px-0 mb-2">
		<i class="fas fa-arrow-left" aria-hidden="true"></i>
		{$t('link.back_to_event')}
	</a>
	<h1 class="display-6 fw-bold text-center mb-1">{$t('volunteering.public.title')}</h1>
	<p class="text-center text-body-secondary mb-4">
		{data.event.name} · {formatDateRange(data.event.starts_at, data.event.ends_at, $locale)}
	</p>

	{#if data.application_status}
		<div class="alert alert-info" role="status">
			{$t('volunteering.public.already_applied', {
				status: $t(`volunteering.status.${data.application_status}`)
			})}
			<a href={paths.myVolunteering($locale, data.event.slug)} class="alert-link">
				{$t('volunteering.my.title')}
			</a>
		</div>
	{:else if !data.is_open}
		<div class="alert alert-warning" role="status">
			{$t('event.error.cannot_register_volunteer')}
		</div>
	{:else if submitted}
		<div class="alert alert-success" role="status">
			<p class="mb-1">{$t('volunteering.public.success')}</p>
			<p class="mb-0">{$t('volunteering.public.success_anonymous')}</p>
		</div>
	{:else}
		<div class="row justify-content-center">
			<div class="col-lg-9">
				<p>{$t('volunteering.public.intro')}</p>
				<form novalidate onsubmit={submit} aria-label={$t('volunteering.public.title')}>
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

					<EmailField id="volunteer-email" bind:value={email} errors={form.errors('email')} />

					<div class="row mb-3">
						<label class="col-sm-4 col-form-label" for="volunteer-name">
							{$t('labels.name')}<span class="text-danger" aria-hidden="true"> *</span>
						</label>
						<div class="col-sm-8">
							<input
								id="volunteer-name"
								type="text"
								class="form-control"
								class:is-invalid={form.errors('name').length > 0}
								maxlength="255"
								required
								autocomplete="name"
								bind:value={name}
								aria-describedby={describedBy('volunteer-name', form.errors('name'))}
							/>
							<FieldFeedback id="volunteer-name" errors={form.errors('name')} />
						</div>
					</div>

					<div class="row mb-3">
						<label class="col-sm-4 col-form-label" for="volunteer-phone">
							{$t('volunteering.fields.phone')}
						</label>
						<div class="col-sm-8">
							<input
								id="volunteer-phone"
								type="tel"
								class="form-control"
								class:is-invalid={form.errors('phone').length > 0}
								maxlength="255"
								autocomplete="tel"
								bind:value={phone}
								aria-describedby={describedBy('volunteer-phone', form.errors('phone'))}
							/>
							<FieldFeedback id="volunteer-phone" errors={form.errors('phone')} />
						</div>
					</div>

					{#if data.teams.length > 0}
						<fieldset class="row mb-3" aria-describedby="volunteer-teams-help">
							<legend class="col-sm-4 col-form-label pt-0 fs-6">
								{$t('volunteering.fields.preferred_teams')}
							</legend>
							<div class="col-sm-8">
								{#each data.teams as team (team.id)}
									<div class="form-check">
										<input
											class="form-check-input"
											class:is-invalid={form.errors('team_ids').length > 0}
											type="checkbox"
											id="volunteer-team-{team.id}"
											value={team.id}
											bind:group={teamIds}
										/>
										<label class="form-check-label" for="volunteer-team-{team.id}">
											{team.name}
											{#if team.description}
												<span class="small text-body-secondary d-block">{team.description}</span>
											{/if}
										</label>
									</div>
								{/each}
								<div id="volunteer-teams-help" class="form-text">
									{$t('volunteering.public.teams_help')}
								</div>
								<FieldFeedback id="volunteer-teams" errors={form.errors('team_ids')} />
							</div>
						</fieldset>
					{/if}

					<div class="row mb-3">
						<label class="col-sm-4 col-form-label" for="volunteer-skills">
							{$t('volunteering.fields.skills')}
						</label>
						<div class="col-sm-8">
							<input
								id="volunteer-skills"
								type="text"
								class="form-control"
								class:is-invalid={form.errors('skills').length > 0}
								bind:value={skills}
								aria-describedby={describedBy(
									'volunteer-skills',
									form.errors('skills'),
									$t('volunteering.public.skills_help')
								)}
							/>
							<FieldFeedback
								id="volunteer-skills"
								errors={form.errors('skills')}
								help={$t('volunteering.public.skills_help')}
							/>
						</div>
					</div>

					<fieldset class="row mb-3">
						<legend class="col-sm-4 col-form-label pt-0 fs-6">
							{$t('volunteering.fields.availabilities')}
						</legend>
						<div class="col-sm-8">
							<p class="form-text mt-0">{$t('volunteering.public.availabilities_help')}</p>
							{#each availabilities as availability, index (index)}
								<div class="d-flex flex-wrap gap-2 align-items-end mb-2">
									<div>
										<label class="form-label small mb-0" for="volunteer-availability-start-{index}">
											{$t('labels.starts_at')}
										</label>
										<input
											id="volunteer-availability-start-{index}"
											type="datetime-local"
											class="form-control form-control-sm"
											class:is-invalid={form.errors('availabilities').length > 0}
											bind:value={availability.starts_at}
										/>
									</div>
									<div>
										<label class="form-label small mb-0" for="volunteer-availability-end-{index}">
											{$t('labels.ends_at')}
										</label>
										<input
											id="volunteer-availability-end-{index}"
											type="datetime-local"
											class="form-control form-control-sm"
											class:is-invalid={form.errors('availabilities').length > 0}
											bind:value={availability.ends_at}
										/>
									</div>
									<button
										type="button"
										class="btn btn-sm btn-outline-danger"
										aria-label={$t('volunteering.public.remove_availability', { index: index + 1 })}
										onclick={() => availabilities.splice(index, 1)}
									>
										<i class="fas fa-trash" aria-hidden="true"></i>
									</button>
								</div>
							{/each}
							<button
								type="button"
								class="btn btn-sm btn-outline-secondary"
								onclick={addAvailability}
							>
								<i class="fas fa-plus" aria-hidden="true"></i>
								{$t('volunteering.public.add_availability')}
							</button>
							<FieldFeedback id="volunteer-availabilities" errors={form.errors('availabilities')} />
						</div>
					</fieldset>

					<div class="row mb-3">
						<label class="col-sm-4 col-form-label" for="volunteer-message">
							{$t('volunteering.fields.message')}
						</label>
						<div class="col-sm-8">
							<textarea id="volunteer-message" class="form-control" rows="3" bind:value={message}
							></textarea>
						</div>
					</div>

					<button type="submit" class="btn btn-primary" disabled={form.submitting}>
						{#if form.submitting}
							<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
						{/if}
						{$t('volunteering.public.submit')}
					</button>
				</form>
			</div>
		</div>
	{/if}
{/if}
