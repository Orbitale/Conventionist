<script lang="ts">
	import { goto } from '$app/navigation';
	import { adminUrl, adminUrls } from '#lib/admin/paths.ts';
	import { api_call, ApiError } from '#lib/api.ts';
	import Spinner from '#lib/components/display/Spinner.svelte';
	import PageTitle from '#lib/components/PageTitle.svelte';
	import { paths } from '#lib/components/public/paths.ts';
	import { errorMessage } from '#lib/errors.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import { toast } from '#lib/toast.svelte.ts';
	import type { Ref, Volunteer, VolunteerStatus, VolunteeringOverview } from '#lib/types.ts';
	import { VOLUNTEER_STATUSES } from '#lib/types.ts';
	import { formatDateRange, formatDateTimeRange } from '#lib/utils/format.ts';
	import {
		csvFileName,
		downloadCsv,
		planningCsv,
		shiftsCsv,
		volunteersCsv
	} from '#lib/volunteering/csv.ts';
	import {
		FILL_COLORS,
		fillRate,
		formatMinutes,
		shiftFillText
	} from '#lib/volunteering/planning.ts';
	import ShiftModal from './ShiftModal.svelte';
	import VolunteerCalendar from './VolunteerCalendar.svelte';

	interface Props {
		eventId: string;
	}

	let { eventId }: Props = $props();

	// The "Bénévolat" page of an event (docs/VOLUNTEERS.md C.4): dashboard (V-13), planning (V-14),
	// assignment and attendance per shift (V-09, V-11, V-12), applications (V-08), exports (V-16).
	const TABS = ['dashboard', 'planning', 'applications', 'exports'] as const;
	type Tab = (typeof TABS)[number];

	let events: Ref[] = $state([]);
	let overview = $state<VolunteeringOverview | null>(null);
	let error: unknown = $state(null);
	let tab: Tab = $state('dashboard');
	let selectedShiftId: string | null = $state(null);
	let statusFilter: VolunteerStatus | '' = $state('');
	let busyVolunteer: string | null = $state(null);
	/** Bumped after every change: the calendar is re-created with the new data. */
	let version = $state(0);
	let reloadCounter = $state(0);

	$effect(() => {
		api_call<Ref[]>('list_volunteering_events')
			.then((refs) => (events = refs ?? []))
			.catch(() => (events = []));
	});

	$effect(() => {
		void reloadCounter;
		const id = eventId;
		error = null;
		api_call<VolunteeringOverview>('get_volunteering_overview', { eventId: id })
			.then((result) => {
				overview = result;
				version++;
			})
			.catch(async (e: unknown) => {
				if (e instanceof ApiError && e.code === 'not_found') {
					toast($t('calendar.event_not_found'), 'warning');
					await goto($adminUrls.volunteering(), { replace: true });
					return;
				}
				error = e;
			});
	});

	function reload() {
		reloadCounter++;
	}

	let selectedShift = $derived(
		overview?.shifts.find((shift) => shift.id === selectedShiftId) ?? null
	);
	let understaffed = $derived(
		overview?.shifts.filter((shift) => shift.fill_status === 'understaffed') ?? []
	);
	let unassigned = $derived(
		overview
			? overview.volunteers.filter((v) => overview?.unassigned_volunteer_ids.includes(v.id))
			: []
	);
	let applications = $derived(
		overview?.volunteers.filter((v) => !statusFilter || v.status === statusFilter) ?? []
	);
	let registrationUrl = $derived(
		overview?.event.is_published && overview.event.allow_volunteer_registration
			? paths.volunteering($locale, overview.event.slug)
			: null
	);

	function canEditShift(teamId: string): boolean {
		return overview?.managed_team_ids.includes(teamId) ?? false;
	}

	function crudList(
		crud: 'volunteer-teams' | 'volunteer-posts' | 'volunteer-shifts' | 'volunteers'
	) {
		return adminUrl($locale, crud, 'list', { 'filters[event]': eventId });
	}

	/** ARIA tabs (F-28): arrows, Home and End move between tabs. */
	function tabKeydown(event: KeyboardEvent) {
		const index = TABS.indexOf(tab);
		const moves: Record<string, number> = {
			ArrowRight: index + 1,
			ArrowLeft: index - 1,
			Home: 0,
			End: TABS.length - 1
		};
		if (!(event.key in moves)) {
			return;
		}
		event.preventDefault();
		tab = TABS[(moves[event.key] + TABS.length) % TABS.length];
		document.getElementById(`volunteering-tab-${tab}`)?.focus();
	}

	async function setStatus(volunteer: Volunteer, status: VolunteerStatus) {
		busyVolunteer = volunteer.id;
		try {
			await api_call('set_volunteer_status', { volunteerId: volunteer.id, status });
			toast($t(`volunteering.applications.set_${status}`, { name: volunteer.name }));
			reload();
		} catch (e) {
			toast(errorMessage(e, $t), 'danger');
		} finally {
			busyVolunteer = null;
		}
	}

	function describeShift(shiftId: string): string {
		const shift = overview?.shifts.find((s) => s.id === shiftId);
		if (!shift) {
			return '';
		}
		return [
			`${shift.post_name} (${shift.team_name})`,
			formatDateTimeRange(shift.starts_at, shift.ends_at, $locale),
			`${$t(`volunteering.fill.${shift.fill_status}`)} · ${shiftFillText(shift)}`,
			...shift.assignments.map((a) =>
				a.status === 'waitlisted'
					? `${a.volunteer_name} (${$t('volunteering.assignment_status.waitlisted')})`
					: a.volunteer_name
			)
		].join('\n');
	}

	function exportCsv(kind: 'planning' | 'volunteers' | 'shifts') {
		if (!overview) {
			return;
		}
		const tr = (key: string, params?: Record<string, string | number>) => $t(key, params);
		const content =
			kind === 'planning'
				? planningCsv(overview, $locale, tr)
				: kind === 'volunteers'
					? volunteersCsv(overview, tr)
					: shiftsCsv(overview, $locale, tr);
		downloadCsv(csvFileName(overview.event.slug, kind), content);
	}

	const STATUS_BADGES: Record<VolunteerStatus, string> = {
		pending: 'warning',
		accepted: 'success',
		rejected: 'danger',
		withdrawn: 'secondary'
	};
</script>

<PageTitle parts={[overview?.event.name, $t('volunteering.title')]} admin />

<h1 class="h3 mb-3">{$t('volunteering.title')}</h1>

<p class="mb-2">{$t('labels.choose_an_event_colon')}</p>
<div
	class="d-flex flex-wrap gap-2 mb-3"
	role="toolbar"
	aria-label={$t('labels.choose_an_event_colon')}
>
	{#each events as event (event.id)}
		<a
			class="btn btn-sm {event.id === eventId ? 'btn-primary' : 'btn-secondary'}"
			href={$adminUrls.volunteering(event.id)}
			aria-current={event.id === eventId ? 'page' : undefined}
		>
			{event.name}
		</a>
	{/each}
</div>

{#if error}
	<div class="alert alert-danger" role="alert">{errorMessage(error, $t)}</div>
{:else if !overview}
	<Spinner />
{:else}
	<div class="d-flex flex-wrap align-items-baseline gap-2 mb-3">
		<h2 class="h4 mb-0 me-auto">
			{overview.event.name}
			<small class="text-body-secondary fs-6">
				{formatDateRange(overview.event.starts_at, overview.event.ends_at, $locale)}
			</small>
		</h2>
		{#if overview.event.allow_volunteer_registration}
			<span class="badge text-bg-success">{$t('volunteering.registration_open')}</span>
		{:else}
			<span class="badge text-bg-secondary">{$t('volunteering.registration_closed')}</span>
		{/if}
		{#if registrationUrl}
			<a class="btn btn-sm btn-outline-secondary" href={registrationUrl}>
				<i class="fas fa-globe" aria-hidden="true"></i>
				{$t('volunteering.public_form')}
			</a>
		{/if}
		<a
			class="btn btn-sm btn-outline-secondary"
			href={adminUrl($locale, 'events', 'view', { id: eventId })}
		>
			<i class="fas fa-calendar-days" aria-hidden="true"></i>
			{$t('labels.event')}
		</a>
	</div>
	<nav class="d-flex flex-wrap gap-2 mb-3" aria-label={$t('volunteering.manage_links')}>
		<a class="btn btn-sm btn-outline-primary" href={crudList('volunteer-teams')}>
			<i class="fas fa-users" aria-hidden="true"></i>
			{$t('volunteering.nav.teams')}
		</a>
		<a class="btn btn-sm btn-outline-primary" href={crudList('volunteer-posts')}>
			<i class="fas fa-clipboard-list" aria-hidden="true"></i>
			{$t('volunteering.nav.posts')}
		</a>
		<a class="btn btn-sm btn-outline-primary" href={crudList('volunteer-shifts')}>
			<i class="fas fa-clock" aria-hidden="true"></i>
			{$t('volunteering.nav.shifts')}
		</a>
		<a class="btn btn-sm btn-outline-primary" href={crudList('volunteers')}>
			<i class="fas fa-hand-holding-heart" aria-hidden="true"></i>
			{$t('volunteering.nav.volunteers')}
		</a>
	</nav>

	<ul class="nav nav-tabs mb-3" role="tablist" aria-label={$t('volunteering.title')}>
		{#each TABS as name (name)}
			<li class="nav-item" role="presentation">
				<button
					type="button"
					class="nav-link"
					class:active={tab === name}
					id="volunteering-tab-{name}"
					role="tab"
					aria-selected={tab === name}
					aria-controls="volunteering-panel-{name}"
					tabindex={tab === name ? 0 : -1}
					onclick={() => (tab = name)}
					onkeydown={tabKeydown}
				>
					{$t(`volunteering.tabs.${name}`)}
					{#if name === 'applications' && overview.status_counts.pending > 0}
						<span class="badge text-bg-warning">{overview.status_counts.pending}</span>
					{/if}
				</button>
			</li>
		{/each}
	</ul>

	<div
		id="volunteering-panel-{tab}"
		role="tabpanel"
		aria-labelledby="volunteering-tab-{tab}"
		tabindex="0"
	>
		{#if tab === 'dashboard'}
			<div class="row g-3 mb-4">
				<div class="col-6 col-lg-3">
					<div class="card h-100">
						<div class="card-body">
							<div class="small text-body-secondary">{$t('volunteering.dashboard.fill')}</div>
							<div class="fs-4 fw-bold">{fillRate(overview.totals)} %</div>
							<div class="small">
								{$t('volunteering.dashboard.places', {
									confirmed: overview.totals.confirmed,
									needed: overview.totals.needed,
									capacity: overview.totals.capacity
								})}
							</div>
						</div>
					</div>
				</div>
				<div class="col-6 col-lg-3">
					<div class="card h-100">
						<div class="card-body">
							<div class="small text-body-secondary">
								{$t('volunteering.dashboard.understaffed')}
							</div>
							<div class="fs-4 fw-bold">
								{overview.totals.understaffed_count} / {overview.totals.shifts_count}
							</div>
						</div>
					</div>
				</div>
				<div class="col-6 col-lg-3">
					<div class="card h-100">
						<div class="card-body">
							<div class="small text-body-secondary">{$t('volunteering.dashboard.volunteers')}</div>
							<ul class="list-unstyled small mb-0">
								{#each VOLUNTEER_STATUSES as status (status)}
									<li>
										{$t(`volunteering.status.${status}`)} :
										<strong>{overview.status_counts[status]}</strong>
									</li>
								{/each}
							</ul>
						</div>
					</div>
				</div>
				<div class="col-6 col-lg-3">
					<div class="card h-100">
						<div class="card-body">
							<div class="small text-body-secondary">{$t('volunteering.dashboard.hours')}</div>
							<div class="small">
								{$t('volunteering.fields.planned_hours')} :
								<strong>{formatMinutes(overview.totals.planned_minutes)}</strong>
							</div>
							<div class="small">
								{$t('volunteering.fields.worked_hours')} :
								<strong>{formatMinutes(overview.totals.worked_minutes)}</strong>
							</div>
						</div>
					</div>
				</div>
			</div>

			<h3 class="h5">{$t('volunteering.dashboard.by_team')}</h3>
			{#if overview.teams.length === 0}
				<p class="text-body-secondary">{$t('volunteering.dashboard.no_team')}</p>
			{:else}
				<div class="table-responsive mb-4">
					<table class="table table-sm align-middle">
						<thead>
							<tr>
								<th scope="col">{$t('volunteering.team')}</th>
								<th scope="col">{$t('volunteering.shifts')}</th>
								<th scope="col">{$t('volunteering.dashboard.places_short')}</th>
								<th scope="col" class="w-25">{$t('volunteering.dashboard.fill')}</th>
							</tr>
						</thead>
						<tbody>
							{#each overview.teams as team (team.id)}
								<tr>
									<th scope="row">
										{#if team.color}
											<span
												class="team-swatch"
												style:background-color={team.color}
												aria-hidden="true"
											></span>
										{/if}
										{team.name}
									</th>
									<td>
										{team.shifts_count}
										{#if team.understaffed_count > 0}
											<span class="badge text-bg-danger">
												{$t('volunteering.dashboard.missing', { count: team.understaffed_count })}
											</span>
										{/if}
									</td>
									<td>{team.confirmed} / {team.needed} ({team.capacity})</td>
									<td>
										<div
											class="progress"
											role="progressbar"
											aria-label={$t('volunteering.dashboard.fill_of', { name: team.name })}
											aria-valuenow={fillRate(team)}
											aria-valuemin="0"
											aria-valuemax="100"
										>
											<div
												class="progress-bar bg-{fillRate(team) < 100 ? 'danger' : 'success'}"
												style:width="{fillRate(team)}%"
											>
												{fillRate(team)} %
											</div>
										</div>
									</td>
								</tr>
							{/each}
						</tbody>
					</table>
				</div>
			{/if}

			<div class="row g-4">
				<div class="col-lg-6">
					<h3 class="h5">{$t('volunteering.dashboard.understaffed_shifts')}</h3>
					{#if understaffed.length === 0}
						<p class="text-body-secondary">{$t('volunteering.dashboard.all_staffed')}</p>
					{:else}
						<ul class="list-group">
							{#each understaffed as shift (shift.id)}
								<li class="list-group-item d-flex gap-2 align-items-center">
									<span class="me-auto">
										<strong>{shift.post_name}</strong>
										<span class="small text-body-secondary d-block">
											{formatDateTimeRange(shift.starts_at, shift.ends_at, $locale)}
										</span>
									</span>
									<span class="badge text-bg-danger">{shiftFillText(shift)}</span>
									<button
										type="button"
										class="btn btn-sm btn-outline-primary"
										onclick={() => (selectedShiftId = shift.id)}
									>
										{$t('volunteering.planning.open')}
									</button>
								</li>
							{/each}
						</ul>
					{/if}
				</div>
				<div class="col-lg-6">
					<h3 class="h5">{$t('volunteering.dashboard.unassigned')}</h3>
					{#if unassigned.length === 0}
						<p class="text-body-secondary">{$t('volunteering.dashboard.everyone_assigned')}</p>
					{:else}
						<ul class="list-group">
							{#each unassigned as volunteer (volunteer.id)}
								<li class="list-group-item">
									{volunteer.name}
									{#if volunteer.teams.length}
										<span class="small text-body-secondary">
											· {volunteer.teams.map((team) => team.name).join(', ')}
										</span>
									{/if}
								</li>
							{/each}
						</ul>
					{/if}
				</div>
			</div>
		{:else if tab === 'planning'}
			<p class="small text-body-secondary">
				<i class="fas fa-circle-info" aria-hidden="true"></i>
				{$t('volunteering.planning.help')}
			</p>
			{#if overview.shifts.length === 0}
				<div class="alert alert-info" role="status">{$t('volunteering.planning.empty')}</div>
			{:else}
				{#key version}
					<VolunteerCalendar
						{overview}
						locale={$locale}
						describe={describeShift}
						onSelect={(id) => (selectedShiftId = id)}
					/>
				{/key}
				<h3 class="h5 mt-4">{$t('volunteering.planning.list')}</h3>
				<div class="table-responsive">
					<table class="table table-sm align-middle">
						<thead>
							<tr>
								<th scope="col">{$t('volunteering.planning.when')}</th>
								<th scope="col">{$t('volunteering.post')}</th>
								<th scope="col" class="d-none d-md-table-cell">{$t('volunteering.team')}</th>
								<th scope="col">{$t('volunteering.fields.fill')}</th>
								<th scope="col" class="d-none d-lg-table-cell">
									{$t('volunteering.assign.assigned')}
								</th>
								<th scope="col"><span class="visually-hidden">{$t('common.actions')}</span></th>
							</tr>
						</thead>
						<tbody>
							{#each overview.shifts as shift (shift.id)}
								<tr>
									<td>{formatDateTimeRange(shift.starts_at, shift.ends_at, $locale)}</td>
									<td>
										{shift.post_name}
										{#if !shift.is_open}
											<span class="badge text-bg-secondary">{$t('volunteering.closed_shift')}</span>
										{/if}
									</td>
									<td class="d-none d-md-table-cell">{shift.team_name}</td>
									<td>
										<span class="badge text-bg-{FILL_COLORS[shift.fill_status]}">
											{shiftFillText(shift)}
										</span>
									</td>
									<td class="d-none d-lg-table-cell small">
										{shift.assignments
											.filter((a) => a.status === 'confirmed')
											.map((a) => a.volunteer_name)
											.join(', ')}
									</td>
									<td class="text-end">
										<button
											type="button"
											class="btn btn-sm btn-outline-primary"
											aria-label={$t('volunteering.planning.open_named', { name: shift.post_name })}
											onclick={() => (selectedShiftId = shift.id)}
										>
											{canEditShift(shift.team_id)
												? $t('volunteering.planning.manage')
												: $t('volunteering.planning.open')}
										</button>
									</td>
								</tr>
							{/each}
						</tbody>
					</table>
				</div>
			{/if}
		{:else if tab === 'applications'}
			<div class="d-flex flex-wrap gap-2 align-items-center mb-3">
				<label class="form-label mb-0" for="volunteering-status-filter">
					{$t('volunteering.fields.status')}
				</label>
				<select
					id="volunteering-status-filter"
					class="form-select form-select-sm w-auto"
					bind:value={statusFilter}
				>
					<option value="">{$t('volunteering.filters.all_statuses')}</option>
					{#each VOLUNTEER_STATUSES as status (status)}
						<option value={status}>
							{$t(`volunteering.status.${status}`)} ({overview.status_counts[status]})
						</option>
					{/each}
				</select>
				{#if overview.can_manage}
					<a
						class="btn btn-sm btn-primary ms-auto"
						href={$adminUrls.create('volunteers', { event: eventId })}
					>
						<i class="fas fa-plus" aria-hidden="true"></i>
						{$t('volunteering.applications.add')}
					</a>
				{/if}
			</div>
			{#if applications.length === 0}
				<p class="text-body-secondary">{$t('crud.no_results')}</p>
			{:else}
				<div class="table-responsive">
					<table class="table table-sm align-middle">
						<thead>
							<tr>
								<th scope="col">{$t('labels.name')}</th>
								<th scope="col" class="d-none d-md-table-cell">
									{$t('volunteering.applications.contact')}
								</th>
								<th scope="col" class="d-none d-lg-table-cell">
									{$t('volunteering.fields.preferred_teams')}
								</th>
								<th scope="col" class="d-none d-xl-table-cell">
									{$t('volunteering.fields.skills')}
								</th>
								<th scope="col">{$t('volunteering.fields.status')}</th>
								<th scope="col"><span class="visually-hidden">{$t('common.actions')}</span></th>
							</tr>
						</thead>
						<tbody>
							{#each applications as volunteer (volunteer.id)}
								<tr>
									<td>
										<a href={$adminUrls.view('volunteers', volunteer.id)}>{volunteer.name}</a>
										{#if volunteer.message}
											<span class="small text-body-secondary d-block text-pre-line">
												{volunteer.message}
											</span>
										{/if}
									</td>
									<td class="d-none d-md-table-cell small">
										{volunteer.email ?? ''}{#if volunteer.phone}<br />{volunteer.phone}{/if}
									</td>
									<td class="d-none d-lg-table-cell small">
										{volunteer.teams.map((team) => team.name).join(', ')}
									</td>
									<td class="d-none d-xl-table-cell small">{volunteer.skills.join(', ')}</td>
									<td>
										<span class="badge text-bg-{STATUS_BADGES[volunteer.status]}">
											{$t(`volunteering.status.${volunteer.status}`)}
										</span>
									</td>
									<td class="text-end text-nowrap">
										{#if overview.can_manage}
											{#if volunteer.status !== 'accepted'}
												<button
													type="button"
													class="btn btn-sm btn-outline-success"
													disabled={busyVolunteer !== null}
													aria-label={$t('volunteering.applications.accept_named', {
														name: volunteer.name
													})}
													onclick={() => setStatus(volunteer, 'accepted')}
												>
													<i class="fas fa-check" aria-hidden="true"></i>
													{$t('volunteering.applications.accept')}
												</button>
											{/if}
											{#if volunteer.status === 'pending' || volunteer.status === 'accepted'}
												<button
													type="button"
													class="btn btn-sm btn-outline-danger"
													disabled={busyVolunteer !== null}
													aria-label={$t('volunteering.applications.reject_named', {
														name: volunteer.name
													})}
													onclick={() => setStatus(volunteer, 'rejected')}
												>
													<i class="fas fa-xmark" aria-hidden="true"></i>
													{$t('volunteering.applications.reject')}
												</button>
											{/if}
										{/if}
									</td>
								</tr>
							{/each}
						</tbody>
					</table>
				</div>
			{/if}
		{:else}
			<p>{$t('volunteering.exports.help')}</p>
			<div class="d-flex flex-wrap gap-2">
				<button type="button" class="btn btn-outline-primary" onclick={() => exportCsv('planning')}>
					<i class="fas fa-file-csv" aria-hidden="true"></i>
					{$t('volunteering.exports.planning')}
				</button>
				<button
					type="button"
					class="btn btn-outline-primary"
					onclick={() => exportCsv('volunteers')}
				>
					<i class="fas fa-file-csv" aria-hidden="true"></i>
					{$t('volunteering.exports.volunteers')}
				</button>
				<button type="button" class="btn btn-outline-primary" onclick={() => exportCsv('shifts')}>
					<i class="fas fa-file-csv" aria-hidden="true"></i>
					{$t('volunteering.exports.shifts')}
				</button>
			</div>
		{/if}
	</div>

	{#if selectedShift}
		<ShiftModal
			{overview}
			shift={selectedShift}
			canEdit={canEditShift(selectedShift.team_id)}
			onClose={() => (selectedShiftId = null)}
			onChanged={reload}
		/>
	{/if}
{/if}

<style>
	.team-swatch {
		display: inline-block;
		width: 0.75rem;
		height: 0.75rem;
		border-radius: 50%;
		margin-inline-end: 0.25rem;
		vertical-align: baseline;
	}
</style>
