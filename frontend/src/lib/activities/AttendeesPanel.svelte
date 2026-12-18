<script lang="ts">
	/**
	 * Inscrits de ma séance (FS PROP-10) : pointage d'un geste (cibles ≥ 44 px, A11Y-07), ajout sur
	 * place, annulation, liste imprimable. Jamais d'e-mail ni de téléphone.
	 */
	import { NumberInput, TextInput } from 'carbon-components-svelte';
	import Printer from 'carbon-icons-svelte/lib/Printer.svelte';
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		addAttendeeOnSite,
		cancelAttendee,
		checkInAttendee,
		listSessionAttendees
	} from '#lib/api/generated/endpoints/registration/registration.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { notifyAccountError, submitting } from '#lib/account/errors.ts';
	import { allPages } from '#lib/account/pages.ts';
	import Section from '#lib/account/Section.svelte';
	import StatusTag from '#lib/account/StatusTag.svelte';
	import type { Attendee, HostedSession } from '#lib/account/types.ts';
	import { when } from '#lib/account/when.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import EmptyState from '#lib/ui/states/EmptyState.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { attendanceTotals, isExpected } from './attendance.ts';
	import { toneOf } from './status.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	let {
		session,
		editable,
		onchanged
	}: { session: HostedSession; editable: boolean; onchanged: () => Promise<void> } = $props();

	const uid = $props.id();
	const query = createQuery(() =>
		allPages<Attendee>((params) => api(listSessionAttendees(session.id, params)))
	);
	const manageable = $derived(editable && session.canManageAttendees);

	let busy = $state<string>();
	let cancelling = $state<string>();
	let reason = $state('');

	async function refresh() {
		await Promise.all([query.reload(), onchanged()]);
	}

	async function act(id: string, work: () => Promise<unknown>, done?: string) {
		busy = id;
		try {
			await work();
			if (done) notifySuccess(done);
			return true;
		} catch (error) {
			notifyAccountError(error);
			return false;
		} finally {
			busy = undefined;
			await refresh();
		}
	}

	const check = (attendee: Attendee) =>
		act(attendee.id, () => api(checkInAttendee(attendee.id, { present: !attendee.attended })));

	async function cancel(attendee: Attendee) {
		const done = await act(
			attendee.id,
			() => api(cancelAttendee(attendee.id, { reason: reason.trim() || null })),
			$_('activities.attendees.cancelled', { values: { name: attendee.name } })
		);
		if (done) cancelling = undefined;
	}

	const form = createForm({
		initial: { name: '', partySize: 1 as number | null },
		validate: (values) => ({
			name: values.name.trim() ? undefined : $_('account.violation.required'),
			partySize:
				values.partySize !== null && Number.isInteger(values.partySize) && values.partySize >= 1
					? undefined
					: $_('activities.attendees.sizeInvalid')
		}),
		submit: (values) =>
			submitting(
				api(
					addAttendeeOnSite(session.id, {
						name: values.name.trim(),
						partySize: values.partySize ?? 1
					})
				)
			),
		onSuccess: async (attendee) => {
			notifySuccess($_('activities.attendees.added', { values: { name: attendee.name } }));
			form.reset({ name: '', partySize: 1 });
			await refresh();
		}
	});
	$effect(() =>
		form.registerField('partySize', { label: $_('activities.attendees.size'), id: `${uid}-size` })
	);
</script>

<Section title={$_('activities.attendees.title')} testid="attendees-panel">
	{#snippet actions()}
		{#if query.data && query.data.length > 0}
			<span class="no-print">
				<ActionButton
					kind="ghost"
					size="field"
					icon={Printer}
					write={false}
					onclick={() => window.print()}
				>
					{$_('activities.attendees.print')}
				</ActionButton>
			</span>
		{/if}
	{/snippet}
	<p class="print-only">
		{session.eventName} — {when(session, $locale ?? 'fr')} — {session.locationFullName}
	</p>
	<QueryView {query}>
		{#snippet children(attendees)}
			{const expected = $derived(attendees.filter(isExpected))}
			{const others = $derived(attendees.filter((attendee) => !isExpected(attendee)))}
			{const totals = $derived(attendanceTotals(attendees))}
			{#if expected.length === 0}
				<EmptyState title={$_('activities.attendees.empty')} />
			{:else}
				<p class="totals" role="status" data-testid="attendance-totals">
					{$_('activities.attendees.totals', { values: totals })}
				</p>
				<ul data-testid="attendees">
					{#each expected as attendee (attendee.id)}
						<li data-testid="attendee" data-present={attendee.attended}>
							<div class="who">
								<strong>{attendee.name}</strong>
								<span>
									{$_('activities.attendees.party', { values: { count: attendee.partySize } })}
									{#if attendee.origin !== 'public'}
										· {$_(`activities.attendees.origin.${attendee.origin}`)}
									{/if}
								</span>
								{#if attendee.status === 'pending'}
									<StatusTag
										tone={toneOf('pending_confirmation')}
										label={$_('activities.attendees.pending')}
									/>
								{/if}
							</div>
							<span class="print-only box" aria-hidden="true"></span>
							{#if manageable}
								<div class="actions no-print">
									<button
										type="button"
										class="check"
										aria-pressed={attendee.attended}
										disabled={busy === attendee.id || attendee.status !== 'confirmed'}
										onclick={() => void check(attendee)}
										data-testid="check-in"
									>
										{$_(
											attendee.attended
												? 'activities.attendees.present'
												: 'activities.attendees.markPresent'
										)}<span class="bx--visually-hidden">&nbsp;: {attendee.name}</span>
									</button>
									<ActionButton
										kind="danger-tertiary"
										write={false}
										onclick={() => {
											reason = '';
											cancelling = cancelling === attendee.id ? undefined : attendee.id;
										}}
										testid="attendee-cancel"
									>
										{$_('activities.attendees.cancel')}<span class="bx--visually-hidden">
											&nbsp;: {attendee.name}
										</span>
									</ActionButton>
								</div>
							{:else if attendee.attended}
								<StatusTag tone="success" label={$_('activities.attendees.present')} />
							{/if}
							{#if cancelling === attendee.id}
								<div class="cancel no-print" data-testid="attendee-cancel-form">
									<TextInput
										labelText={`${$_('activities.attendees.reason')} ${$_('ui.form.optional')}`}
										helperText={$_('activities.attendees.reasonHelp')}
										maxlength={LIMITS.text}
										bind:value={reason}
									/>
									<ActionButton
										kind="danger"
										loading={busy === attendee.id}
										onclick={() => void cancel(attendee)}
										testid="attendee-cancel-confirm"
									>
										{$_('activities.attendees.cancelConfirm', {
											values: { name: attendee.name }
										})}
									</ActionButton>
								</div>
							{/if}
						</li>
					{/each}
				</ul>
			{/if}
			{#if others.length > 0}
				<details class="no-print">
					<summary>
						{$_('activities.attendees.cancelledCount', { values: { count: others.length } })}
					</summary>
					<ul>
						{#each others as attendee (attendee.id)}
							<li>
								<span>{attendee.name}</span>
								<span>
									{$_('activities.attendees.party', { values: { count: attendee.partySize } })}
								</span>
							</li>
						{/each}
					</ul>
				</details>
			{/if}
		{/snippet}
	</QueryView>

	{#if manageable}
		<div class="add no-print" data-testid="add-attendee">
			<h3>{$_('activities.attendees.addTitle')}</h3>
			<p>{$_('activities.attendees.addHelp')}</p>
			<Form
				{form}
				label={$_('activities.attendees.addTitle')}
				submitLabel={$_('activities.attendees.add')}
				guard={false}
			>
				<TextField
					{form}
					name="name"
					label={$_('activities.attendees.name')}
					autocomplete="off"
					maxlength={LIMITS.name}
					required
				/>
				<div class="size">
					<NumberInput
						id={`${uid}-size`}
						labelText={$_('activities.attendees.size')}
						min={1}
						size="xl"
						translateWithId={(key) =>
							$_(key === 'increment' ? 'public.party.increment' : 'public.party.decrement')}
						invalid={form.errorFor('partySize') !== undefined}
						invalidText={form.errorFor('partySize') ?? ''}
						bind:value={
							() => form.values.partySize, (value: number | null) => (form.values.partySize = value)
						}
					/>
				</div>
			</Form>
		</div>
	{/if}
</Section>

<style>
	.totals {
		margin-bottom: 0.75rem;
	}
	ul {
		display: grid;
		gap: 0.5rem;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1rem;
		align-items: center;
		justify-content: space-between;
		padding: 0.75rem 1rem;
		background: var(--cds-layer, #f4f4f4);
	}
	.who {
		display: flex;
		flex: 1 1 10rem;
		flex-direction: column;
		align-items: flex-start;
		min-width: 0;
		overflow-wrap: anywhere;
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
	}
	.check {
		min-width: 9rem;
		min-height: 3rem;
		padding: 0 1rem;
		border: 1px solid var(--cds-link-primary, #0f62fe);
		background: transparent;
		color: var(--cds-link-primary, #0f62fe);
		font: inherit;
		font-size: 0.875rem;
		cursor: pointer;
	}
	.check[aria-pressed='true'] {
		border-color: #198038;
		background: #198038;
		color: #fff;
	}
	.check:focus-visible {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: 2px;
	}
	.check:disabled {
		opacity: 0.6;
		cursor: not-allowed;
	}
	.cancel {
		display: grid;
		flex: 1 1 100%;
		gap: 0.75rem;
		justify-items: start;
	}
	details {
		margin-top: 1rem;
	}
	summary {
		min-height: 2.75rem;
		line-height: 2.75rem;
		cursor: pointer;
	}
	.add {
		margin-top: 2rem;
	}
	h3 {
		margin-bottom: 0.25rem;
		font-size: 1rem;
		font-weight: 600;
	}
	.size {
		max-width: 14rem;
	}
	.print-only {
		display: none;
	}
	@media print {
		:global(.bx--header),
		:global(.bx--side-nav),
		:global(.bx--breadcrumb),
		:global(footer),
		.no-print {
			display: none !important;
		}
		.print-only {
			display: block;
		}
		.box {
			width: 1.25rem;
			height: 1.25rem;
			border: 1px solid #000;
		}
		li {
			padding: 0.25rem 0;
			border-bottom: 1px solid #999;
			break-inside: avoid;
		}
	}
</style>
