<script lang="ts">
	/**
	 * Un créneau : son besoin, qui y est affecté (pointage, retrait) et qui peut le compléter
	 * (FS BENO-07). C'est la page qui comble un manque repéré dans la couverture.
	 */
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { deleteVolunteerShift } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { navigate } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import { dayOf, timeOf } from '#lib/schedule/days.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { confirmDeletion, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { removeAssignment } from '#lib/volunteers/actions.ts';
	import { fetchAccepted, fetchAssignments, fetchPosts, fetchShift } from '#lib/volunteers/api.ts';
	import AttendanceActions from '#lib/volunteers/AttendanceActions.svelte';
	import Candidates from '#lib/volunteers/Candidates.svelte';
	import ContactButton from '#lib/volunteers/ContactButton.svelte';
	import DuplicateModal from '#lib/volunteers/DuplicateModal.svelte';
	import { volunteerErrors } from '#lib/volunteers/errors.ts';
	import { whenText } from '#lib/volunteers/format.ts';
	import NotFoundNotice from '#lib/volunteers/NotFoundNotice.svelte';
	import { coverageOf, isActive, placeOf } from '#lib/volunteers/staffing.ts';
	import Staffing from '#lib/volunteers/Staffing.svelte';
	import StatusTag from '#lib/volunteers/StatusTag.svelte';
	import type { Assignment, Shift } from '#lib/volunteers/types.ts';
	import VolunteersPage from '#lib/volunteers/VolunteersPage.svelte';

	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}/volunteers`);
	const zone = $derived(workspace.summary.timezone);
	const lang = $derived($locale ?? DEFAULT_LOCALE);
	const shiftId = $derived(page.params.shiftId ?? '');

	const query = createQuery(async () => {
		const [id, wanted] = [workspace.id, shiftId];
		const shift = await fetchShift(id, wanted);
		if (!shift) return { shift, posts: [], assignments: [], people: [] };
		const [posts, assignments, people] = await Promise.all([
			fetchPosts(id),
			fetchAssignments(id, { shiftId: wanted }),
			fetchAccepted(id)
		]);
		return { shift, posts, assignments, people };
	});
	const shift = $derived(query.data?.shift);
	let duplicating = $state(false);

	const reload = () => query.reload();

	async function remove(assignment: Assignment) {
		if (await removeAssignment(assignment)) await reload();
	}

	async function destroy(target: Shift) {
		if (!(await confirmDeletion(`${target.postName}, ${whenText(target, zone, lang)}`))) return;
		try {
			await api(deleteVolunteerShift(target.id));
			notifySuccess($_('volunteers.shift.deleted'));
			await navigate(`${base}/planning?day=${dayOf(target.startsAt, zone)}`);
		} catch (error) {
			volunteerErrors.notify(error);
		}
	}
</script>

<VolunteersPage
	title={shift?.postName ?? $_('volunteers.shift.title')}
	subtitle={shift ? whenText(shift, zone, lang) : undefined}
	crumbs={[{ label: $_('volunteers.nav.planning'), to: '/volunteers/planning' }]}
>
	<QueryView {query}>
		{#snippet children(data)}
			{#if !shift}
				<NotFoundNotice />
			{:else}
				{const post = $derived(data.posts.find(({ id }) => id === shift.postId))}
				{const active = $derived(data.assignments.filter(isActive))}
				{const others = $derived(data.assignments.filter((item) => !isActive(item)))}
				<div class="summary">
					<Staffing {shift} detailed />
					<dl>
						{#if placeOf(post)}
							<div>
								<dt>{$_('volunteers.posts.place')}</dt>
								<dd>{placeOf(post)}</dd>
							</div>
						{/if}
						{#if shift.sessionTitle}
							<div>
								<dt>{$_('volunteers.shift.session')}</dt>
								<dd>{shift.sessionTitle}</dd>
							</div>
						{/if}
						<div>
							<dt>{$_('volunteers.shift.selfServiceShort')}</dt>
							<dd>{shift.selfService ? $_('volunteers.yes') : $_('volunteers.no')}</dd>
						</div>
						{#if post?.instructions}
							<div class="wide">
								<dt>{$_('volunteers.posts.instructions')}</dt>
								<dd>{post.instructions}</dd>
							</div>
						{/if}
					</dl>
				</div>

				<ReadOnly>
					<div class="commands">
						<AppLink
							to={`${base}/shifts/${shift.id}/edit`}
							class="bx--btn bx--btn--sm bx--btn--tertiary"
						>
							{$_('volunteers.shift.editAction')}
						</AppLink>
						<ActionButton kind="ghost" size="small" onclick={() => (duplicating = true)}>
							{$_('volunteers.shift.duplicate')}
						</ActionButton>
						<ActionButton kind="danger-tertiary" size="small" onclick={() => void destroy(shift)}>
							{$_('volunteers.shift.delete')}
						</ActionButton>
					</div>

					<section aria-labelledby="assigned-title">
						<h2 id="assigned-title">
							{$_('volunteers.assign.assigned', { values: { count: active.length } })}
						</h2>
						{#if active.length === 0}
							<p class="muted">{$_('volunteers.assign.empty')}</p>
						{:else}
							<ul class="rows" data-testid="assigned">
								{#each active as assignment (assignment.id)}
									{const person = $derived(
										data.people.find(({ id }) => id === assignment.volunteerId)
									)}
									<li data-testid="assignment">
										<div class="who">
											{#if workspace.manager}
												<AppLink to={`${base}/people/${assignment.volunteerId}`}>
													{assignment.volunteerName}
												</AppLink>
											{:else}
												<strong>{assignment.volunteerName}</strong>
											{/if}
											<StatusTag of="assignment" status={assignment.status} />
											{#if assignment.arrivedAt}
												<span class="meta">
													{$_(
														assignment.leftAt
															? 'volunteers.attendance.fromTo'
															: 'volunteers.attendance.since',
														{
															values: {
																from: timeOf(assignment.arrivedAt, zone),
																to: assignment.leftAt ? timeOf(assignment.leftAt, zone) : ''
															}
														}
													)}
												</span>
											{/if}
											{#if person?.contactReadable}
												<ContactButton personId={person.id} name={person.name} />
											{/if}
										</div>
										<div class="row-actions">
											<AttendanceActions {assignment} onchange={reload} />
											{#if assignment.status === 'assigned'}
												<ActionButton
													kind="danger-tertiary"
													size="small"
													onclick={() => void remove(assignment)}
													testid="assignment-remove"
												>
													{$_('volunteers.assign.remove')}
													<span class="bx--visually-hidden">: {assignment.volunteerName}</span>
												</ActionButton>
											{/if}
										</div>
									</li>
								{/each}
							</ul>
						{/if}
						{#if others.length > 0}
							<ul class="others">
								{#each others as assignment (assignment.id)}
									<li>
										{assignment.volunteerName}
										<StatusTag of="assignment" status={assignment.status} />
										{#if assignment.status === 'absent'}
											<AttendanceActions {assignment} onchange={reload} />
										{/if}
									</li>
								{/each}
							</ul>
						{/if}
					</section>

					<section aria-labelledby="assign" data-testid="assign-section">
						<h2 id="assign" tabindex="-1">{$_('volunteers.assign.title')}</h2>
						{#if coverageOf(shift) === 'full'}
							<p class="muted">{$_('volunteers.assign.full')}</p>
						{:else}
							<Candidates {shift} people={data.people} onassigned={reload} />
						{/if}
					</section>
				</ReadOnly>
			{/if}
		{/snippet}
	</QueryView>
</VolunteersPage>

{#if duplicating && shift}
	<DuplicateModal
		{shift}
		onclose={() => (duplicating = false)}
		ondone={(copy) => {
			notifySuccess($_('volunteers.shift.duplicated'));
			void navigate(`${base}/shifts/${copy.id}`);
		}}
	/>
{/if}

<style>
	.summary {
		display: flex;
		flex-wrap: wrap;
		gap: 1rem 3rem;
	}
	dl {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem 2.5rem;
		margin: 0;
		font-size: 0.875rem;
	}
	dt {
		color: var(--cds-text-secondary, #525252);
	}
	dd {
		margin: 0;
		overflow-wrap: anywhere;
		white-space: pre-line;
	}
	.wide {
		max-width: 40rem;
	}
	.commands {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		margin-block: 1.5rem;
	}
	section {
		max-width: 60rem;
		margin-block: 2rem;
	}
	h2 {
		margin-bottom: 0.75rem;
		scroll-margin-top: 4rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.muted {
		color: var(--cds-text-secondary, #525252);
	}
	.rows,
	.others {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.rows {
		border-top: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.rows li {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1rem;
		align-items: center;
		justify-content: space-between;
		padding-block: 0.75rem;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.who {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem 0.75rem;
		align-items: center;
		min-width: 0;
		overflow-wrap: anywhere;
	}
	.who :global(a) {
		color: var(--cds-link-primary, #0f62fe);
		font-weight: 600;
	}
	.meta {
		font-size: 0.875rem;
	}
	.row-actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem;
	}
	.others {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1.5rem;
		margin-top: 0.75rem;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.others li {
		display: inline-flex;
		gap: 0.5rem;
		align-items: center;
	}
</style>
