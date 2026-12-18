<script lang="ts">
	/**
	 * Pourvoir un créneau vide (FS PROG-05) : une proposition reçue, une activité de
	 * l'organisation déjà créée, ou une nouvelle activité de l'organisation.
	 */
	import { RadioButton, RadioButtonGroup, Select, SelectItem } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { listEventProposals } from '#lib/api/generated/endpoints/proposal/proposal.ts';
	import {
		createOrganizationSession,
		listOrganizationActivities,
		placeOrganizationActivity
	} from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import type {
		OrganizationActivityJsonld,
		ProposalForManagerJsonld,
		TimeSlotForManagerJsonld
	} from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { fetchAll } from '#lib/events/api.ts';
	import { notifyEventError, submitting } from '#lib/events/errors.ts';
	import RichTextField from '#lib/events/RichTextField.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import SelectField from '#lib/ui/form/SelectField.svelte';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { activityTypeOptions, type ActivityType } from './activity-types.ts';

	let {
		eventId,
		target,
		onplaced
	}: {
		eventId: string;
		/** Créneau vide à pourvoir. */
		target: TimeSlotForManagerJsonld;
		/** Reçoit l'identifiant de la séance créée. */
		onplaced: (sessionId: string) => void;
	} = $props();

	const uid = $props.id();
	const base = $derived(`/manage/events/${eventId}`);
	const MODES = ['proposal', 'existing', 'new'] as const;
	let mode = $state<(typeof MODES)[number]>('proposal');

	const proposals = createQuery(async () => {
		const id = eventId;
		const lists = await Promise.all(
			(['shortlisted', 'submitted'] as const).map((status) =>
				fetchAll<ProposalForManagerJsonld>((range) =>
					api(listEventProposals(id, { ...range, status }))
				)
			)
		);
		return lists.flat();
	});
	const activities = createQuery(() =>
		fetchAll<OrganizationActivityJsonld>((range) => api(listOrganizationActivities(eventId, range)))
	);

	let activityId = $state('');
	let placing = $state(false);
	async function placeExisting() {
		if (!activityId) return;
		placing = true;
		try {
			const session = await api(placeOrganizationActivity(target.id, { activityId }));
			onplaced(session.id);
		} catch (error) {
			notifyEventError(error);
		} finally {
			placing = false;
		}
	}

	const form = createForm({
		initial: {
			name: '',
			type: 'workshop' as ActivityType,
			description: '',
			audience: '',
			hostDisplayName: '',
			inviteHostEmail: ''
		},
		validate: ({ name }) => ({
			name: name.trim() === '' ? $_('schedule.activity.nameRequired') : undefined
		}),
		submit: (values) =>
			submitting(() =>
				api(
					createOrganizationSession(target.id, {
						name: values.name.trim(),
						type: values.type,
						description: values.description || null,
						audience: values.audience.trim() || null,
						hostDisplayName: values.hostDisplayName.trim() || null,
						inviteHostEmail: values.inviteHostEmail.trim() || null
					})
				)
			),
		onSuccess: (session) => onplaced(session.id)
	});
</script>

<div class="modes">
	<RadioButtonGroup
		legendText={$_('schedule.place.mode')}
		orientation="vertical"
		bind:selected={() => mode, (value) => (mode = value as (typeof MODES)[number])}
	>
		{#each MODES as value (value)}
			<RadioButton {value} labelText={$_(`schedule.place.modes.${value}`)} />
		{/each}
	</RadioButtonGroup>
</div>

{#if mode === 'proposal'}
	<QueryView
		query={proposals}
		isEmpty={(list) => list.length === 0}
		emptyTitle={$_('schedule.place.noProposal')}
	>
		{#snippet children(list)}
			<p class="hint">{$_('schedule.place.proposalHelp')}</p>
			<ul class="choices" data-testid="place-proposals">
				{#each list as proposal (proposal.id)}
					<li>
						<div>
							<strong>{proposal.activityName}</strong>
							<span class="hint">
								{[
									$_(`site.types.${proposal.activityType}`),
									proposal.hosts.join(', '),
									$_(`proposals.status.${proposal.status}`)
								]
									.filter(Boolean)
									.join(' · ')}
							</span>
						</div>
						<AppLink to={`${base}/proposals/${proposal.id}?slot=${target.id}#place`}>
							{$_('schedule.place.examine')}<span class="bx--visually-hidden">
								&nbsp;: {proposal.activityName}
							</span>
						</AppLink>
					</li>
				{/each}
			</ul>
		{/snippet}
	</QueryView>
{:else if mode === 'existing'}
	<QueryView
		query={activities}
		isEmpty={(list) => list.length === 0}
		emptyTitle={$_('schedule.place.noActivity')}
	>
		{#snippet children(list)}
			<div class="existing">
				<Select
					id="{uid}-activity"
					labelText={$_('schedule.place.activity')}
					bind:selected={() => activityId, (value) => (activityId = String(value))}
				>
					<SelectItem value="" text={$_('schedule.place.chooseActivity')} />
					{#each list as activity (activity.id)}
						<SelectItem value={activity.id} text={activity.name} />
					{/each}
				</Select>
				<ActionButton
					onclick={() => void placeExisting()}
					loading={placing}
					disabled={!activityId}
					testid="place-existing"
				>
					{$_('schedule.place.submit')}
				</ActionButton>
			</div>
		{/snippet}
	</QueryView>
{:else}
	<Form
		{form}
		label={$_('schedule.place.modes.new')}
		submitLabel={$_('schedule.place.createSubmit')}
	>
		<TextField
			{form}
			name="name"
			label={$_('schedule.activity.name')}
			maxlength={LIMITS.name}
			required
		/>
		<SelectField
			{form}
			name="type"
			label={$_('schedule.activity.type')}
			options={activityTypeOptions()}
		/>
		<RichTextField {form} name="description" label={$_('schedule.activity.description')} />
		<TextField
			{form}
			name="audience"
			label={$_('schedule.activity.audience')}
			maxlength={LIMITS.line}
		/>
		<TextField
			{form}
			name="hostDisplayName"
			label={$_('schedule.activity.host')}
			help={$_('schedule.activity.hostHelp')}
			maxlength={LIMITS.name}
		/>
		<TextField
			{form}
			name="inviteHostEmail"
			type="email"
			label={$_('schedule.activity.invite')}
			help={$_('schedule.activity.inviteHelp')}
			maxlength={LIMITS.email}
		/>
	</Form>
{/if}

<style>
	.modes {
		margin-bottom: 1rem;
	}
	.hint {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.choices {
		max-width: 44rem;
		margin: 0.5rem 0 0;
		padding: 0;
		list-style: none;
	}
	.choices li {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem 1rem;
		align-items: center;
		justify-content: space-between;
		padding: 0.75rem 1rem;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
		background: var(--cds-layer-01, #f4f4f4);
	}
	.choices li > div {
		display: flex;
		flex-direction: column;
		min-width: 0;
		overflow-wrap: anywhere;
	}
	.existing {
		display: flex;
		flex-wrap: wrap;
		gap: 1rem;
		align-items: flex-end;
		max-width: 44rem;
	}
	.existing :global(.bx--form-item) {
		flex: 1 1 16rem;
	}
</style>
