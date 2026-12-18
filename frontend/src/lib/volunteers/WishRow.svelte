<script lang="ts">
	/** Un souhait à traiter : accepter tel quel, ajuster, décliner avec un message (FS BENO-05). */
	import { TextArea } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		acceptShiftWish,
		declineShiftWish
	} from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { confirm, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import AcceptWishModal from './AcceptWishModal.svelte';
	import { conflictCode, volunteerErrors } from './errors.ts';
	import FormModal from './FormModal.svelte';
	import { whenText } from './format.ts';
	import Staffing from './Staffing.svelte';
	import StatusTag from './StatusTag.svelte';
	import type { Shift, Wish } from './types.ts';

	let {
		wish,
		shifts,
		onchange,
		showName = true,
		acceptable = true
	}: {
		wish: Wish;
		shifts: readonly Shift[];
		onchange: () => void | Promise<void>;
		/** Faux dans la fiche de la personne. */
		showName?: boolean;
		/** Faux si la candidature n’est pas acceptée : l’API refuserait l’affectation. */
		acceptable?: boolean;
	} = $props();

	const workspace = useEvent();
	const zone = $derived(workspace.summary.timezone);
	const lang = $derived($locale ?? DEFAULT_LOCALE);
	const target = $derived(shifts.find(({ id }) => id === wish.shiftId));
	const values = $derived({ name: wish.volunteerName, post: wish.postName });

	let busy = $state(false);
	let modal = $state<'adjust' | 'decline'>();
	let message = $state('');

	async function accept() {
		busy = true;
		const send = (forceAvailability: boolean) =>
			api(
				acceptShiftWish(wish.id, {
					mode: wish.shiftId ? 'assign' : 'create_shift',
					forceAvailability
				})
			);
		try {
			try {
				await send(false);
			} catch (error) {
				if (conflictCode(error) !== 'outside_availability') throw error;
				const forced = await confirm({
					title: $_('volunteers.assign.forceTitle', { values }),
					message: $_('volunteers.assign.forceText', { values }),
					confirmLabel: $_('volunteers.assign.force')
				});
				if (!forced) return;
				await send(true);
			}
			await done('accepted');
		} catch (error) {
			volunteerErrors.notify(error);
		} finally {
			busy = false;
		}
	}
	async function done(outcome: 'accepted' | 'declined') {
		notifySuccess($_(`volunteers.wishes.${outcome}`, { values }));
		await onchange();
	}
</script>

<li data-testid="wish" data-wish={wish.id}>
	<div class="what">
		{#if showName}
			{#if workspace.manager}
				<AppLink to={`/manage/events/${workspace.id}/volunteers/people/${wish.volunteerId}`}>
					{wish.volunteerName}
				</AppLink>
			{:else}
				<strong>{wish.volunteerName}</strong>
			{/if}
		{/if}
		<p>
			<strong>{wish.postName}</strong>
			<span class="when">{whenText(wish, zone, lang)}</span>
		</p>
		<p class="meta">
			{wish.shiftId ? $_('volunteers.wishes.forShift') : $_('volunteers.wishes.freeRange')}
		</p>
		{#if target}<Staffing shift={target} />{/if}
		{#if wish.comment}<p class="comment">« {wish.comment} »</p>{/if}
	</div>
	{#if wish.status === 'pending'}
		<div class="actions">
			{#if acceptable}
				<ActionButton
					size="small"
					loading={busy}
					onclick={() => void accept()}
					testid="wish-accept"
				>
					{wish.shiftId ? $_('volunteers.wishes.accept') : $_('volunteers.wishes.acceptAsIs')}
					<span class="bx--visually-hidden">: {wish.volunteerName}, {wish.postName}</span>
				</ActionButton>
				<ActionButton
					kind="tertiary"
					size="small"
					disabled={busy}
					onclick={() => (modal = 'adjust')}
					testid="wish-adjust"
				>
					{$_('volunteers.wishes.adjust')}
					<span class="bx--visually-hidden">: {wish.volunteerName}, {wish.postName}</span>
				</ActionButton>
			{/if}
			<ActionButton
				kind="ghost"
				size="small"
				disabled={busy}
				onclick={() => (modal = 'decline')}
				testid="wish-decline"
			>
				{$_('volunteers.wishes.decline')}
				<span class="bx--visually-hidden">: {wish.volunteerName}, {wish.postName}</span>
			</ActionButton>
		</div>
	{:else}
		<StatusTag of="wish" status={wish.status} />
	{/if}
	{#if modal === 'adjust'}
		<AcceptWishModal
			{wish}
			{shifts}
			onclose={() => (modal = undefined)}
			ondone={() => done('accepted')}
		/>
	{:else if modal === 'decline'}
		<FormModal
			heading={$_('volunteers.wishes.declineTitle', { values })}
			submitLabel={$_('volunteers.wishes.decline')}
			danger
			submit={async () => {
				await api(declineShiftWish(wish.id, { message: message.trim() || null }));
				await done('declined');
			}}
			onclose={() => (modal = undefined)}
			focus="textarea"
			testid="wish-decline-modal"
		>
			<TextArea
				labelText={$_('volunteers.people.message')}
				helperText={$_('volunteers.people.messageHelp')}
				maxlength={LIMITS.text}
				bind:value={message}
			/>
		</FormModal>
	{/if}
</li>

<style>
	li {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem 1.5rem;
		align-items: center;
		justify-content: space-between;
		padding-block: 1rem;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.what {
		min-width: min(100%, 16rem);
		overflow-wrap: anywhere;
	}
	.what > :global(a) {
		color: var(--cds-link-primary, #0f62fe);
		font-weight: 600;
	}
	p {
		margin: 0;
	}
	.when {
		margin-left: 0.5rem;
		font-variant-numeric: tabular-nums;
	}
	.meta,
	.comment {
		font-size: 0.875rem;
	}
	.meta {
		color: var(--cds-text-secondary, #525252);
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem;
	}
</style>
