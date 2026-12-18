<script lang="ts">
	import { page } from '$app/state';
	import { api_call, ApiError } from '#lib/api.ts';
	import NotFound from '#lib/components/display/NotFound.svelte';
	import Spinner from '#lib/components/display/Spinner.svelte';
	import PageTitle from '#lib/components/PageTitle.svelte';
	import { paths } from '#lib/components/public/paths.ts';
	import { confirm } from '#lib/confirm.svelte.ts';
	import { errorMessage } from '#lib/errors.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import { toast } from '#lib/toast.svelte.ts';
	import type {
		MyVolunteerAssignment,
		MyVolunteering,
		OpenVolunteerShift,
		VolunteerStatus
	} from '#lib/types.ts';
	import { formatDateRange, formatDateTimeRange, formatTime } from '#lib/utils/format.ts';
	import { FILL_COLORS, formatMinutes, shiftFillText } from '#lib/volunteering/planning.ts';

	interface Props {
		slug: string;
	}

	let { slug }: Props = $props();

	// V-15 (docs/VOLUNTEERS.md C.4, COMMANDS.md §12.8): the volunteer's own space: application,
	// shifts, self sign-up (V-10) and withdrawals (V-11, BR-V-13).
	let data: MyVolunteering | null = $state(null);
	let error: unknown = $state(null);
	let busy = $state(false);
	let reloadCounter = $state(0);

	$effect(() => {
		void reloadCounter;
		const current = slug;
		error = null;
		api_call<MyVolunteering>('get_my_volunteering', { slug: current })
			.then((result) => (data = result))
			.catch((e: unknown) => (error = e));
	});

	let notFound = $derived(error instanceof ApiError && error.code === 'not_found');
	let mustLogIn = $derived(error instanceof ApiError && error.code === 'unauthenticated');

	const STATUS_BADGES: Record<VolunteerStatus, string> = {
		pending: 'warning',
		accepted: 'success',
		rejected: 'danger',
		withdrawn: 'secondary'
	};

	async function act(action: () => Promise<unknown>, success: string) {
		busy = true;
		try {
			await action();
			toast($t(success));
			reloadCounter++;
		} catch (e) {
			toast(errorMessage(e, $t), 'danger');
		} finally {
			busy = false;
		}
	}

	function signUp(shift: OpenVolunteerShift) {
		return act(
			() => api_call('sign_up_volunteer_shift', { shiftId: shift.id }),
			shift.fill_status === 'full' ? 'volunteering.my.waitlisted' : 'volunteering.my.signed_up'
		);
	}

	async function withdrawShift(assignment: MyVolunteerAssignment) {
		if (
			await confirm($t('volunteering.my.withdraw_shift_confirm', { name: assignment.post_name }))
		) {
			await act(
				() => api_call('withdraw_volunteer_shift', { assignmentId: assignment.id }),
				'volunteering.my.shift_withdrawn'
			);
		}
	}

	async function withdrawApplication(volunteerId: string) {
		if (await confirm($t('volunteering.my.withdraw_application_confirm'))) {
			await act(
				() => api_call('withdraw_volunteer_application', { volunteerId }),
				'volunteering.my.application_withdrawn'
			);
		}
	}
</script>

<PageTitle parts={[$t('volunteering.my.title'), data?.event.name]} />

{#if notFound}
	<NotFound
		message={$t('public.not_found.event')}
		href={paths.home($locale)}
		backLabel={$t('link.back_home')}
	/>
{:else if mustLogIn}
	<h1 class="display-6 fw-bold text-center mb-4">{$t('volunteering.my.title')}</h1>
	<div class="alert alert-info" role="status">
		{$t('volunteering.my.login_required')}
		<a class="alert-link" href={paths.login($locale, page.url.pathname)}>
			{$t('public.existing_account.log_in')}
		</a>
	</div>
{:else if error}
	<div class="alert alert-danger" role="alert">{errorMessage(error, $t)}</div>
{:else if !data}
	<Spinner />
{:else}
	<a href={paths.event($locale, data.event.slug)} class="btn btn-link px-0 mb-2">
		<i class="fas fa-arrow-left" aria-hidden="true"></i>
		{$t('link.back_to_event')}
	</a>
	<h1 class="display-6 fw-bold text-center mb-1">{$t('volunteering.my.title')}</h1>
	<p class="text-center text-body-secondary mb-4">
		{data.event.name} · {formatDateRange(data.event.starts_at, data.event.ends_at, $locale)}
	</p>

	{#if !data.application}
		<div class="alert alert-info" role="status">
			{$t('volunteering.my.no_application')}
			{#if data.allow_volunteer_registration}
				<a class="alert-link" href={paths.volunteering($locale, data.event.slug)}>
					{$t('volunteering.public.become')}
				</a>
			{/if}
		</div>
	{:else}
		{@const application = data.application}
		<section class="card mb-4" aria-labelledby="my-application-title">
			<div class="card-body">
				<div class="d-flex flex-wrap gap-2 align-items-center mb-2">
					<h2 class="h5 mb-0 me-auto" id="my-application-title">
						{$t('volunteering.my.application')}
					</h2>
					<span class="badge text-bg-{STATUS_BADGES[application.status]}">
						{$t(`volunteering.status.${application.status}`)}
					</span>
				</div>
				<p class="mb-1">{$t(`volunteering.my.status_help.${application.status}`)}</p>
				{#if application.teams.length}
					<p class="mb-1 small">
						{$t('volunteering.fields.preferred_teams')} :
						{application.teams.map((team) => team.name).join(', ')}
					</p>
				{/if}
				<p class="mb-2 small">
					{$t('volunteering.fields.planned_hours')} :
					<strong>{formatMinutes(data.planned_minutes)}</strong>
					· {$t('volunteering.fields.worked_hours')} :
					<strong>{formatMinutes(data.worked_minutes)}</strong>
				</p>
				{#if application.status === 'pending' || application.status === 'accepted'}
					<button
						type="button"
						class="btn btn-sm btn-outline-danger"
						disabled={busy}
						onclick={() => withdrawApplication(application.id)}
					>
						{$t('volunteering.my.withdraw_application')}
					</button>
				{/if}
			</div>
		</section>

		<section class="mb-4" aria-labelledby="my-shifts-title">
			<h2 class="h5" id="my-shifts-title">{$t('volunteering.my.shifts')}</h2>
			{#if data.assignments.length === 0}
				<p class="text-body-secondary">{$t('volunteering.my.no_shift')}</p>
			{:else}
				<ul class="list-group">
					{#each data.assignments as assignment (assignment.id)}
						<li class="list-group-item">
							<div class="d-flex flex-wrap gap-2 align-items-center">
								<span class="me-auto">
									<strong>{assignment.post_name}</strong>
									<span class="text-body-secondary">· {assignment.team_name}</span>
									<span class="d-block small">
										<i class="fas fa-clock" aria-hidden="true"></i>
										{formatDateTimeRange(assignment.starts_at, assignment.ends_at, $locale)}
										{#if assignment.booth_label}
											· <i class="fas fa-location-dot" aria-hidden="true"></i>
											{assignment.booth_label}
										{/if}
									</span>
								</span>
								{#if assignment.status === 'waitlisted'}
									<span class="badge text-bg-warning">
										{$t('volunteering.assignment_status.waitlisted')}
									</span>
								{:else}
									<span class="badge text-bg-success">
										{$t('volunteering.assignment_status.confirmed')}
									</span>
								{/if}
								{#if assignment.checked_in_at}
									<span class="badge text-bg-info">
										{$t('volunteering.attendance.present', {
											in: formatTime(assignment.checked_in_at, $locale)
										})}
									</span>
								{/if}
								{#if assignment.can_withdraw}
									<button
										type="button"
										class="btn btn-sm btn-outline-danger"
										disabled={busy}
										onclick={() => withdrawShift(assignment)}
									>
										{$t('volunteering.my.withdraw_shift')}
									</button>
								{/if}
							</div>
							{#if assignment.post_instructions}
								<p class="small text-body-secondary mb-0 mt-1 text-pre-line">
									{assignment.post_instructions}
								</p>
							{/if}
						</li>
					{/each}
				</ul>
			{/if}
		</section>

		{#if application.status === 'accepted'}
			<section aria-labelledby="open-shifts-title">
				<h2 class="h5" id="open-shifts-title">{$t('volunteering.my.open_shifts')}</h2>
				{#if data.open_shifts.length === 0}
					<p class="text-body-secondary">{$t('volunteering.my.no_open_shift')}</p>
				{:else}
					<ul class="list-group">
						{#each data.open_shifts as shift (shift.id)}
							<li class="list-group-item">
								<div class="d-flex flex-wrap gap-2 align-items-center">
									<span class="me-auto">
										<strong>{shift.post_name}</strong>
										<span class="text-body-secondary">· {shift.team_name}</span>
										<span class="d-block small">
											<i class="fas fa-clock" aria-hidden="true"></i>
											{formatDateTimeRange(shift.starts_at, shift.ends_at, $locale)}
											{#if shift.booth_label}
												· <i class="fas fa-location-dot" aria-hidden="true"></i>
												{shift.booth_label}
											{/if}
										</span>
										{#if shift.required_skills.length}
											<span class="d-block small">
												{$t('volunteering.fields.required_skills')} : {shift.required_skills.join(
													', '
												)}
											</span>
										{/if}
										{#if shift.overlaps}
											<span class="d-block small text-danger">
												{$t('volunteering.my.overlaps')}
											</span>
										{:else if !shift.available}
											<span class="d-block small text-warning-emphasis">
												{$t('volunteering.my.unavailable')}
											</span>
										{/if}
									</span>
									<span class="badge text-bg-{FILL_COLORS[shift.fill_status]}">
										{shiftFillText(shift)}
									</span>
									<button
										type="button"
										class="btn btn-sm {shift.fill_status === 'full'
											? 'btn-outline-primary'
											: 'btn-primary'}"
										disabled={busy || shift.overlaps || !shift.available}
										aria-label={$t('volunteering.my.sign_up_named', {
											name: shift.post_name,
											when: formatDateTimeRange(shift.starts_at, shift.ends_at, $locale)
										})}
										onclick={() => signUp(shift)}
									>
										{shift.fill_status === 'full'
											? $t('volunteering.my.join_waitlist')
											: $t('volunteering.my.sign_up')}
									</button>
								</div>
								{#if shift.post_instructions}
									<p class="small text-body-secondary mb-0 mt-1 text-pre-line">
										{shift.post_instructions}
									</p>
								{/if}
							</li>
						{/each}
					</ul>
				{/if}
			</section>
		{/if}
	{/if}
{/if}
