<script lang="ts">
	/**
	 * Bénévoles de ma séance (FS PROP-11) : noms et pointage déclaré par l'animateur (± 2 h), puis
	 * demandes de renfort. L'animateur n'affecte jamais personne : l'organisation décide.
	 */
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		hostCheckInShiftAssignment,
		hostCheckOutShiftAssignment,
		listMyVolunteerRequests,
		listSessionVolunteers,
		requestVolunteers
	} from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import CardList from '#lib/account/CardList.svelte';
	import { notifyAccountError, submitting } from '#lib/account/errors.ts';
	import ItemCard from '#lib/account/ItemCard.svelte';
	import { allPages } from '#lib/account/pages.ts';
	import Section from '#lib/account/Section.svelte';
	import StatusTag from '#lib/account/StatusTag.svelte';
	import type { HostedSession, MyVolunteerRequest, SessionVolunteer } from '#lib/account/types.ts';
	import { shortWhen, wallTime } from '#lib/account/when.ts';
	import { createClock } from '#lib/site/clock.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { collection } from '#lib/ui/list/hydra.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { inCheckWindow } from './attendance.ts';
	import { toneOf } from './status.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	let { session, editable }: { session: HostedSession; editable: boolean } = $props();

	const clock = createClock();
	const query = createQuery(async () => {
		const [volunteers, requests] = await Promise.all([
			api(listSessionVolunteers(session.id)),
			allPages<MyVolunteerRequest>((params) => api(listMyVolunteerRequests(session.id, params)))
		]);
		return { volunteers: collection<SessionVolunteer>(volunteers).member, requests };
	});

	let busy = $state<string>();
	let asking = $state(false);

	async function check(volunteer: SessionVolunteer) {
		const leaving = volunteer.status === 'present';
		busy = volunteer.id;
		try {
			await api(
				leaving
					? hostCheckOutShiftAssignment(volunteer.id)
					: hostCheckInShiftAssignment(volunteer.id)
			);
			notifySuccess(
				$_(leaving ? 'activities.volunteers.departureDone' : 'activities.volunteers.arrivalDone', {
					values: { name: volunteer.name }
				})
			);
		} catch (error) {
			notifyAccountError(error);
		} finally {
			busy = undefined;
			await query.reload();
		}
	}

	const form = createForm({
		initial: { count: 1 as number | null, instructions: '' },
		validate: ({ count }) => ({
			count:
				count !== null && Number.isInteger(count) && count >= 1 && count <= 100
					? undefined
					: $_('activities.volunteers.countInvalid')
		}),
		submit: (values) =>
			submitting(
				api(
					requestVolunteers(session.id, {
						count: values.count ?? 1,
						instructions: values.instructions.trim() || null
					})
				)
			),
		onSuccess: async () => {
			notifySuccess($_('activities.volunteers.requested'));
			form.reset({ count: 1, instructions: '' });
			asking = false;
			await query.reload();
		}
	});
</script>

<Section title={$_('activities.volunteers.title')} testid="session-volunteers">
	<QueryView {query}>
		{#snippet children({ volunteers, requests })}
			{#if volunteers.length > 0}
				<CardList items={volunteers} key={({ id }) => id}>
					{#snippet children(volunteer)}
						<ItemCard title={volunteer.name} testid="session-volunteer">
							{#snippet tags()}
								<StatusTag
									tone={toneOf(volunteer.status)}
									label={$_(`account.volunteering.assignment.${volunteer.status}`)}
								/>
							{/snippet}
							<p>{volunteer.postName} · {shortWhen(volunteer, $locale ?? 'fr')}</p>
							{#if volunteer.arrivedAt}
								<p class="meta">
									{$_('activities.volunteers.arrivedAt', {
										values: { time: wallTime(volunteer.arrivedAt) }
									})}{#if volunteer.leftAt}, {$_('activities.volunteers.leftAt', {
											values: { time: wallTime(volunteer.leftAt) }
										})}{/if}
								</p>
							{/if}
							{#snippet actions()}
								{#if (volunteer.status === 'assigned' || volunteer.status === 'present') && session.eventAvailable && inCheckWindow(volunteer, clock.now)}
									<ActionButton
										kind={volunteer.status === 'present' ? 'tertiary' : 'primary'}
										loading={busy === volunteer.id}
										onclick={() => void check(volunteer)}
										testid="volunteer-check"
									>
										{$_(
											volunteer.status === 'present'
												? 'activities.volunteers.departure'
												: 'activities.volunteers.arrival'
										)}<span class="bx--visually-hidden">&nbsp;: {volunteer.name}</span>
									</ActionButton>
								{/if}
							{/snippet}
						</ItemCard>
					{/snippet}
				</CardList>
				<p class="hint">{$_('activities.volunteers.checkHelp')}</p>
			{:else}
				<p>{$_('activities.volunteers.none')}</p>
			{/if}

			{#if requests.length > 0}
				<h3>{$_('activities.volunteers.requests')}</h3>
				<CardList items={requests} key={({ id }) => id} testid="volunteer-requests">
					{#snippet children(request)}
						<ItemCard
							title={$_('activities.volunteers.requestCount', {
								values: { count: request.count }
							})}
							testid="volunteer-request"
						>
							{#snippet tags()}
								<StatusTag
									tone={toneOf(request.status)}
									label={$_(`activities.request.${request.status}`)}
								/>
							{/snippet}
							{#if request.instructions}<p>{request.instructions}</p>{/if}
							{#if request.decisionMessage}
								<p>
									<strong>{$_('activities.proposal.organizerMessage')}</strong>
									{request.decisionMessage}
								</p>
							{/if}
						</ItemCard>
					{/snippet}
				</CardList>
			{/if}
		{/snippet}
	</QueryView>

	{#if editable}
		<div class="ask">
			{#if asking}
				<Form
					{form}
					label={$_('activities.volunteers.ask')}
					submitLabel={$_('activities.volunteers.send')}
				>
					<TextField
						{form}
						name="count"
						type="number"
						label={$_('activities.volunteers.count')}
						required
					/>
					<TextField
						{form}
						name="instructions"
						label={$_('activities.volunteers.instructions')}
						help={$_('activities.volunteers.instructionsHelp')}
						multiline
						rows={3}
						maxlength={LIMITS.text}
					/>
					{#snippet actions()}
						<ActionButton kind="secondary" write={false} onclick={() => (asking = false)}>
							{$_('ui.confirm.cancel')}
						</ActionButton>
					{/snippet}
				</Form>
			{:else}
				<ActionButton
					kind="tertiary"
					write={false}
					onclick={() => (asking = true)}
					testid="ask-volunteers"
				>
					{$_('activities.volunteers.ask')}
				</ActionButton>
			{/if}
		</div>
	{/if}
</Section>

<style>
	h3 {
		margin: 1.5rem 0 0.5rem;
		font-size: 1rem;
		font-weight: 600;
	}
	.hint {
		margin-top: 0.5rem;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.ask {
		margin-top: 1rem;
	}
</style>
