<script lang="ts">
	/**
	 * Fiche d'une personne (FS BENO-06, BENO-07) : décision, ce qu'elle a déclaré, ses souhaits, ses
	 * créneaux et ceux qui lui conviendraient, coordonnées et notes internes.
	 */
	import { InlineNotification } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api, NotFoundError } from '#lib/api/errors.ts';
	import {
		deleteVolunteer,
		getVolunteer
	} from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { navigate } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { confirmDeletion, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { acceptPerson } from '#lib/volunteers/accept.ts';
	import { assignPerson, removeAssignment } from '#lib/volunteers/actions.ts';
	import { fetchAssignments, fetchShifts } from '#lib/volunteers/api.ts';
	import DecisionModal from '#lib/volunteers/DecisionModal.svelte';
	import { volunteerErrors } from '#lib/volunteers/errors.ts';
	import { hoursText, whenText } from '#lib/volunteers/format.ts';
	import NotFoundNotice from '#lib/volunteers/NotFoundNotice.svelte';
	import PersonFacts from '#lib/volunteers/PersonFacts.svelte';
	import PersonForm from '#lib/volunteers/PersonForm.svelte';
	import { rankShifts } from '#lib/volunteers/staffing.ts';
	import Staffing from '#lib/volunteers/Staffing.svelte';
	import StatusTag from '#lib/volunteers/StatusTag.svelte';
	import type { Assignment, Person, PersonWish, Shift, Wish } from '#lib/volunteers/types.ts';
	import VolunteersPage from '#lib/volunteers/VolunteersPage.svelte';
	import WishRow from '#lib/volunteers/WishRow.svelte';

	const STEP = 8;
	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}/volunteers`);
	const zone = $derived(workspace.summary.timezone);
	const lang = $derived($locale ?? DEFAULT_LOCALE);
	const personId = $derived(page.params.personId ?? '');

	const query = createQuery(async () => {
		// Un responsable d'équipe n'ouvre pas les fiches : l'écran d'accès refusé suffit.
		if (!workspace.manager) return undefined;
		const [id, person] = [workspace.id, personId];
		try {
			const [sheet, shifts, assignments] = await Promise.all([
				api(getVolunteer(person)),
				fetchShifts(id),
				fetchAssignments(id, { volunteerId: person })
			]);
			return sheet.eventId === id ? { person: sheet, shifts, assignments } : { person: undefined };
		} catch (error) {
			if (error instanceof NotFoundError) return { person: undefined };
			throw error;
		}
	});
	const person = $derived(query.data?.person);

	let busy = $state(false);
	let decision = $state<'accept' | 'decline' | 'reset'>();
	let limit = $state(STEP);
	const reload = () => query.reload();

	async function act(action: () => Promise<boolean>) {
		busy = true;
		try {
			if (await action()) await reload();
		} finally {
			busy = false;
		}
	}
	async function destroy(target: Person) {
		if (!(await confirmDeletion(target.name, $_('volunteers.people.deleteText')))) return;
		try {
			await api(deleteVolunteer(target.id));
			notifySuccess($_('volunteers.people.deleted', { values: { name: target.name } }));
			await navigate(`${base}/people`);
		} catch (error) {
			volunteerErrors.notify(error);
		}
	}
	const asWish = (wish: PersonWish, of: Person) =>
		({ ...wish, volunteerId: of.id, volunteerName: of.name, createdAt: of.createdAt }) as Wish;
</script>

{#snippet assignments(list: Assignment[])}
	<ul class="rows" data-testid="person-assignments">
		{#each list as assignment (assignment.id)}
			<li>
				<AppLink to={`${base}/shifts/${assignment.shiftId}`}>
					{whenText(assignment, zone, lang)} · {assignment.postName}
				</AppLink>
				<span class="row-actions">
					<StatusTag of="assignment" status={assignment.status} />
					{#if assignment.status === 'assigned'}
						<ActionButton
							kind="danger-tertiary"
							size="small"
							disabled={busy}
							onclick={() => void act(() => removeAssignment(assignment))}
						>
							{$_('volunteers.assign.remove')}
							<span class="bx--visually-hidden">: {assignment.postName}</span>
						</ActionButton>
					{/if}
				</span>
			</li>
		{/each}
	</ul>
{/snippet}

{#snippet proposals(sheet: Person, shifts: Shift[])}
	{const ranked = $derived(rankShifts(sheet, shifts, new Date()))}
	{#if ranked.length === 0}
		<p class="muted">{$_('volunteers.people.noShift')}</p>
	{:else}
		<ul class="rows" data-testid="person-shifts">
			{#each ranked.slice(0, limit) as { shift, fit } (shift.id)}
				<li>
					<div>
						<AppLink to={`${base}/shifts/${shift.id}`}>
							{whenText(shift, zone, lang)} · {shift.postName}
						</AppLink>
						<Staffing {shift} />
						{#if fit.wish !== 'none' || fit.verdict === 'force'}
							<p class="muted">
								{[
									fit.wish === 'none' ? '' : $_(`volunteers.fit.wish.${fit.wish}`),
									fit.verdict === 'force' ? $_('volunteers.fit.availability.no') : ''
								]
									.filter(Boolean)
									.join(' · ')}
							</p>
						{/if}
					</div>
					<ActionButton
						kind={fit.verdict === 'ready' ? 'tertiary' : 'ghost'}
						size="small"
						disabled={busy}
						onclick={() => void act(() => assignPerson(shift, sheet, fit.verdict === 'force'))}
						testid="assign"
					>
						{$_(fit.verdict === 'ready' ? 'volunteers.assign.action' : 'volunteers.assign.force')}
						<span class="bx--visually-hidden">
							: {shift.postName}, {whenText(shift, zone, lang)}
						</span>
					</ActionButton>
				</li>
			{/each}
		</ul>
		{#if ranked.length > limit}
			<ActionButton kind="ghost" write={false} onclick={() => (limit += STEP)}>
				{$_('volunteers.assign.more', { values: { count: ranked.length - limit } })}
			</ActionButton>
		{/if}
	{/if}
{/snippet}

<VolunteersPage
	title={person?.name ?? $_('volunteers.people.sheet')}
	crumbs={[{ label: $_('volunteers.nav.people'), to: '/volunteers/people' }]}
	managerOnly
>
	<QueryView {query}>
		{#snippet children(data)}
			{#if !data?.person}
				<NotFoundNotice />
			{:else}
				{const sheet = $derived(data.person)}
				{const pending = $derived(sheet.wishes.filter(({ status }) => status === 'pending'))}
				<ReadOnly>
					<div class="decision">
						<StatusTag of="person" status={sheet.status} />
						{#if sheet.status !== 'accepted'}
							<ActionButton
								size="small"
								loading={busy}
								onclick={() => void act(() => acceptPerson(sheet))}
								testid="person-accept"
							>
								{$_('volunteers.people.accept')}
							</ActionButton>
							<ActionButton
								kind="ghost"
								size="small"
								onclick={() => (decision = 'accept')}
								testid="person-accept-message"
							>
								{$_('volunteers.people.acceptWithMessage')}
							</ActionButton>
						{/if}
						{#if sheet.status === 'pending' || sheet.status === 'accepted'}
							<ActionButton
								kind="danger-tertiary"
								size="small"
								onclick={() => (decision = 'decline')}
								testid="person-decline"
							>
								{$_('volunteers.people.decline')}
							</ActionButton>
						{/if}
						{#if sheet.status === 'accepted' || sheet.status === 'declined'}
							<ActionButton
								kind="ghost"
								size="small"
								onclick={() => (decision = 'reset')}
								testid="person-reset"
							>
								{$_('volunteers.people.reset')}
							</ActionButton>
						{/if}
						{#if sheet.status === 'accepted'}
							<span data-testid="person-hours">
								{$_('volunteers.people.hoursOf', {
									values: {
										planned: hoursText(sheet.plannedHours, lang),
										done: hoursText(sheet.doneHours, lang)
									}
								})}
							</span>
						{/if}
					</div>
					{#if sheet.deletionRequested}
						<InlineNotification
							kind="warning"
							lowContrast
							hideCloseButton
							title={$_('volunteers.people.deletionRequested')}
							subtitle={$_('volunteers.people.deletionRequestedText')}
							statusIconDescription=""
						/>
					{/if}

					<section aria-labelledby="facts-title">
						<h2 id="facts-title">{$_('volunteers.people.declared')}</h2>
						<PersonFacts person={sheet} withWishes={sheet.anywhere && pending.length === 0} />
					</section>

					{#if pending.length > 0}
						<section aria-labelledby="wishes-title">
							<h2 id="wishes-title">{$_('volunteers.people.wishes')}</h2>
							{#if sheet.status !== 'accepted'}
								<p class="muted">{$_('volunteers.wishes.acceptFirst')}</p>
							{/if}
							<ul class="plain">
								{#each pending as wish (wish.id)}
									<WishRow
										wish={asWish(wish, sheet)}
										shifts={data.shifts ?? []}
										showName={false}
										acceptable={sheet.status === 'accepted'}
										onchange={reload}
									/>
								{/each}
							</ul>
						</section>
					{/if}

					{#if (data.assignments ?? []).length > 0}
						<section aria-labelledby="shifts-title">
							<h2 id="shifts-title">{$_('volunteers.people.shifts')}</h2>
							{@render assignments(data.assignments ?? [])}
						</section>
					{/if}
					{#if sheet.status === 'accepted'}
						<section aria-labelledby="propose-title">
							<h2 id="propose-title">{$_('volunteers.people.propose')}</h2>
							{@render proposals(sheet, data.shifts ?? [])}
						</section>
					{/if}

					<section aria-labelledby="sheet-title">
						<h2 id="sheet-title">{$_('volunteers.people.sheet')}</h2>
						{#key sheet.version}<PersonForm person={sheet} onsaved={reload} />{/key}
					</section>
					<section aria-labelledby="delete-title">
						<h2 id="delete-title">{$_('volunteers.people.deleteTitle')}</h2>
						<p class="muted">{$_('volunteers.people.deleteText')}</p>
						<ActionButton
							kind="danger-tertiary"
							size="field"
							onclick={() => void destroy(sheet)}
							testid="person-delete"
						>
							{$_('volunteers.people.delete')}
						</ActionButton>
					</section>
				</ReadOnly>
			{/if}
		{/snippet}
	</QueryView>
</VolunteersPage>

{#if decision && person}
	<DecisionModal {person} {decision} onclose={() => (decision = undefined)} ondone={reload} />
{/if}

<style>
	.decision {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 0.75rem;
		align-items: center;
		margin-bottom: 1rem;
	}
	section {
		max-width: 60rem;
		margin-block: 2rem;
	}
	h2 {
		margin-bottom: 0.75rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.muted {
		margin-block: 0.25rem;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	section > .muted {
		margin-bottom: 0.75rem;
	}
	.rows,
	.plain {
		margin: 0;
		padding: 0;
		border-top: 1px solid var(--cds-border-subtle, #c6c6c6);
		list-style: none;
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
	.rows :global(a) {
		display: block;
		color: var(--cds-link-primary, #0f62fe);
		overflow-wrap: anywhere;
	}
	.row-actions {
		display: flex;
		gap: 0.5rem;
		align-items: center;
	}
</style>
