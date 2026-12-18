<script lang="ts">
	/**
	 * Proposer une activité à un évènement (FS PROP-04) : une activité existante ou une nouvelle, le
	 * nombre de séances, des suggestions, un message. Sans compte, la saisie est gardée sur
	 * l'appareil et la suite passe par la connexion ou la création de compte.
	 */
	import { untrack } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { submitProposal } from '#lib/api/generated/endpoints/proposal/proposal.ts';
	import { instance } from '#lib/api/instance.svelte.ts';
	import { submitting } from '#lib/account/errors.ts';
	import { navigate } from '#lib/account/navigate.ts';
	import type { MyActivity, MyProposal, PublicEvent } from '#lib/account/types.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import LinkButton from '#lib/site/LinkButton.svelte';
	import Panel from '#lib/site/Panel.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import SelectField from '#lib/ui/form/SelectField.svelte';
	import { splitLocale } from '#lib/i18n/index.ts';
	import ActivityFields from './ActivityFields.svelte';
	import { activityProblems } from './activity.ts';
	import { clearProposalDraft, readProposalDraft, saveProposalDraft } from './draft.ts';
	import type { ProposalOffer } from './offer.ts';
	import {
		countProblem,
		emptyProposal,
		flattenActivityErrors,
		isActiveProposal,
		MAX_SESSIONS,
		NEW_ACTIVITY,
		toSubmitInput,
		type ProposalValues
	} from './proposal.ts';
	import ProposalRequest from './ProposalRequest.svelte';
	import { toSuggestions } from './suggestions.ts';

	let {
		event,
		offer,
		activities,
		proposals,
		activityId = undefined
	}: {
		event: PublicEvent;
		offer: ProposalOffer;
		activities: readonly MyActivity[];
		/** Mes propositions déjà faites à cet évènement. */
		proposals: readonly MyProposal[];
		/** Activité choisie d'avance. */
		activityId?: string;
	} = $props();

	const taken = $derived(
		new Set(proposals.filter(isActiveProposal).map((item) => item.activityId))
	);
	const available = $derived(
		activities.filter(({ id, proposable }) => proposable && !taken.has(id))
	);

	const restored = untrack(() => readProposalDraft(event.slug));
	let gate = $state(false);

	function initial(): ProposalValues {
		if (restored) return restored;
		const chosen = available.find(({ id }) => id === activityId) ?? available[0];
		return emptyProposal(chosen?.id ?? NEW_ACTIVITY);
	}

	const form = createForm({
		initial: untrack(initial),
		validate: (values) => {
			const errors: Record<string, string | undefined> = {};
			if (values.activityId === NEW_ACTIVITY) {
				for (const [field, key] of Object.entries(activityProblems(values))) {
					errors[field] = $_(`activities.violation.${key}`);
				}
			}
			if (countProblem(values.desiredSessionCount)) {
				errors.desiredSessionCount = $_('activities.violation.count', {
					values: { max: MAX_SESSIONS }
				});
			}
			const { problem } = toSuggestions(values.suggestions, event);
			if (problem) errors.suggestions = $_(`activities.suggestions.problem.${problem}`);
			return errors;
		},
		submit: async (values) => {
			if (!session.authenticated) {
				saveProposalDraft(event.slug, values);
				return undefined;
			}
			const { suggestions } = toSuggestions(values.suggestions, event);
			try {
				return await submitting(api(submitProposal(event.id, toSubmitInput(values, suggestions))));
			} catch (error) {
				throw flattenActivityErrors(error);
			}
		},
		onSuccess: async (proposal) => {
			if (!proposal) {
				gate = true;
				return;
			}
			clearProposalDraft();
			notifySuccess($_('activities.propose.sent', { values: { event: event.name } }));
			await navigate(`/account/proposals/${proposal.id}`);
		}
	});

	const isNew = $derived(form.values.activityId === NEW_ACTIVITY);
	const options = $derived([
		...available.map(({ id, name }) => ({ value: id, label: name })),
		{ value: NEW_ACTIVITY, label: $_('activities.propose.newActivity') }
	]);
	const locale = $derived(splitLocale(page.url.pathname).locale ?? 'fr');
	const returnTo = $derived(
		`?returnTo=${encodeURIComponent(`/${locale}/account/propose?event=${event.slug}`)}`
	);
</script>

{#if gate}
	<Panel title={$_('activities.propose.gateTitle')} tone="success" focus testid="propose-gate">
		<p>{$_('activities.propose.gateText')}</p>
		<div class="gate">
			<LinkButton to={`/account/login${returnTo}`} testid="to-login">
				{$_('session.login.submit')}
			</LinkButton>
			{#if instance.info?.registrationOpen}
				<LinkButton to={`/account/register${returnTo}`} kind="tertiary" testid="to-register">
					{$_('account.register.title')}
				</LinkButton>
			{/if}
		</div>
	</Panel>
{:else}
	{#if restored}
		<p class="restored" role="status" data-testid="draft-restored">
			{$_('activities.propose.restored')}
		</p>
	{/if}
	<Form
		{form}
		label={$_('activities.propose.title')}
		submitLabel={session.authenticated
			? $_('activities.propose.submit')
			: $_('activities.propose.continue')}
	>
		{#if available.length > 0}
			<SelectField
				{form}
				name="activityId"
				label={$_('activities.propose.activity')}
				help={taken.size > 0 ? $_('activities.propose.taken') : ''}
				{options}
				required
			/>
		{/if}
		{#if isNew}
			<ActivityFields {form} />
		{/if}
		<ProposalRequest
			{form}
			{event}
			slots={offer.slots}
			locations={offer.locations}
			slotsHint={session.authenticated || event.schedulePublished
				? undefined
				: $_('activities.suggestions.slotsLogin')}
		/>
	</Form>
{/if}

<style>
	.gate {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem;
	}
	.restored {
		max-width: 44rem;
		padding: 0.75rem 1rem;
		background: var(--cds-layer, #f4f4f4);
	}
</style>
