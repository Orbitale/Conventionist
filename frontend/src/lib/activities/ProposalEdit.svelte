<script lang="ts">
	/** Modifier une proposition encore « envoyée » (FS PROP-06). */
	import { untrack } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		getMyProposal,
		updateMyProposal
	} from '#lib/api/generated/endpoints/proposal/proposal.ts';
	import { submitting } from '#lib/account/errors.ts';
	import type { MyProposal, PublicEvent } from '#lib/account/types.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import type { ProposalOffer } from './offer.ts';
	import { countProblem, MAX_SESSIONS } from './proposal.ts';
	import ProposalRequest from './ProposalRequest.svelte';
	import { suggestionsOf, toSuggestions, withSuggestedSlots } from './suggestions.ts';

	let {
		proposal,
		event,
		offer,
		oncancel,
		onsaved
	}: {
		proposal: MyProposal;
		event: PublicEvent;
		offer: ProposalOffer;
		oncancel: () => void;
		onsaved: () => Promise<void>;
	} = $props();

	let version = untrack(() => proposal.version);
	const valuesOf = (from: MyProposal) => ({
		desiredSessionCount: from.desiredSessionCount as number | null,
		suggestions: suggestionsOf(from, event.timezone),
		message: from.message ?? ''
	});

	const form = createForm({
		initial: untrack(() => valuesOf(proposal)),
		validate: (values) => {
			const { problem } = toSuggestions(values.suggestions, event);
			return {
				desiredSessionCount: countProblem(values.desiredSessionCount)
					? $_('activities.violation.count', { values: { max: MAX_SESSIONS } })
					: undefined,
				suggestions: problem ? $_(`activities.suggestions.problem.${problem}`) : undefined
			};
		},
		submit: (values) =>
			submitting(
				api(
					updateMyProposal(proposal.id, {
						version,
						desiredSessionCount: values.desiredSessionCount ?? 1,
						suggestions: toSuggestions(values.suggestions, event).suggestions,
						message: values.message.trim() || null
					})
				)
			),
		onSuccess: async () => {
			notifySuccess($_('activities.proposal.saved'));
			await onsaved();
		}
	});

	async function reload() {
		const fresh = await api(getMyProposal(proposal.id));
		version = fresh.version;
		form.reset(valuesOf(fresh));
	}
</script>

<Form {form} label={$_('activities.proposal.edit')} onreload={reload}>
	<ProposalRequest
		{form}
		{event}
		slots={withSuggestedSlots(offer.slots, proposal)}
		locations={offer.locations}
	/>
	{#snippet actions()}
		<ActionButton kind="secondary" write={false} onclick={oncancel}>
			{$_('ui.confirm.cancel')}
		</ActionButton>
	{/snippet}
</Form>
