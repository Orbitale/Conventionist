<script lang="ts">
	/** Demander l'annulation de ma séance (FS PROP-13) : une demande, décidée par l'organisation. */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		listMySessionCancellationRequests,
		requestSessionCancellation
	} from '#lib/api/generated/endpoints/proposal/proposal.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import CardList from '#lib/account/CardList.svelte';
	import { submitting } from '#lib/account/errors.ts';
	import ItemCard from '#lib/account/ItemCard.svelte';
	import { allPages } from '#lib/account/pages.ts';
	import Section from '#lib/account/Section.svelte';
	import StatusTag from '#lib/account/StatusTag.svelte';
	import type { HostedSession, MyCancellationRequest } from '#lib/account/types.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { toneOf } from './status.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	let { session, editable }: { session: HostedSession; editable: boolean } = $props();

	const query = createQuery(() =>
		allPages<MyCancellationRequest>((params) =>
			api(listMySessionCancellationRequests(session.id, params))
		)
	);
	const requests = $derived(query.data ?? []);
	const waiting = $derived(requests.some(({ status }) => status === 'open'));
	let asking = $state(false);

	const form = createForm({
		initial: { reason: '' },
		submit: ({ reason }) =>
			submitting(api(requestSessionCancellation(session.id, { reason: reason.trim() || null }))),
		onSuccess: async () => {
			notifySuccess($_('activities.cancellation.sent'));
			form.reset({ reason: '' });
			asking = false;
			await query.reload();
		}
	});
</script>

{#if requests.length > 0 || editable}
	<Section
		title={$_('activities.cancellation.title')}
		intro={$_('activities.cancellation.intro')}
		testid="cancellation-panel"
	>
		{#if requests.length > 0}
			<CardList items={requests} key={({ id }) => id}>
				{#snippet children(request)}
					<ItemCard title={$_('activities.cancellation.request')} testid="cancellation-request">
						{#snippet tags()}
							<StatusTag
								tone={toneOf(request.status)}
								label={$_(`activities.request.${request.status}`)}
							/>
						{/snippet}
						{#if request.reason}<p>{request.reason}</p>{/if}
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
		{#if editable && !waiting}
			<div class="ask">
				{#if asking}
					<Form
						{form}
						label={$_('activities.cancellation.title')}
						submitLabel={$_('activities.cancellation.send')}
					>
						<TextField
							{form}
							name="reason"
							label={$_('activities.cancellation.reason')}
							help={$_('activities.cancellation.reasonHelp')}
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
						kind="danger-tertiary"
						write={false}
						onclick={() => (asking = true)}
						testid="ask-cancellation"
					>
						{$_('activities.cancellation.ask')}
					</ActionButton>
				{/if}
			</div>
		{/if}
	</Section>
{/if}

<style>
	.ask {
		margin-top: 0.75rem;
	}
</style>
