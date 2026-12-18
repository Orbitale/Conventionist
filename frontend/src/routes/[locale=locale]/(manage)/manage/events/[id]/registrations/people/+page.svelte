<script lang="ts">
	/**
	 * Inscriptions par personne (FS INS-12) : regroupées par compte ou adresse, annulation groupée,
	 * blocage d'un compte ou d'une adresse pour cet évènement.
	 */
	import { Tag } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		cancelRegistrantRegistrations,
		createRegistrationBlock,
		deleteRegistrationBlock,
		listEventRegistrants,
		listRegistrationBlocks
	} from '#lib/api/generated/endpoints/registration/registration.ts';
	import type {
		RegistrantForManagerJsonld,
		RegistrationBlockForManagerJsonld
	} from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { fetchAll } from '#lib/events/api.ts';
	import { notifyEventError, submitting } from '#lib/events/errors.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { formatDate } from '#lib/i18n/format.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import CancelModal from '#lib/registrations/CancelModal.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { confirm, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import DataList from '#lib/ui/list/DataList.svelte';
	import { collection } from '#lib/ui/list/hydra.ts';
	import { useListState } from '#lib/ui/list/use-list-state.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const workspace = useEvent();
	const list = useListState();
	const people = createQuery(async () =>
		collection<RegistrantForManagerJsonld>(
			await api(
				listEventRegistrants(
					workspace.id,
					list.apiParams('search') as Parameters<typeof listEventRegistrants>[1]
				)
			)
		)
	);
	const blocks = createQuery(() =>
		fetchAll<RegistrationBlockForManagerJsonld>((range) =>
			api(listRegistrationBlocks(workspace.id, range))
		)
	);

	let cancelling = $state.raw<RegistrantForManagerJsonld>();

	/** Un compte est désigné par son identifiant ; une personne sans compte, par son adresse. */
	const target = (person: RegistrantForManagerJsonld) =>
		person.userId ? { userId: person.userId } : { email: person.email ?? null };

	const reload = () => Promise.all([people.reload(), blocks.reload()]);

	async function block(person: RegistrantForManagerJsonld) {
		const agreed = await confirm({
			title: $_('registrations.block.title', { values: { name: person.name } }),
			message: $_('registrations.block.text'),
			danger: true,
			confirmLabel: $_('registrations.block.action')
		});
		if (!agreed) return;
		try {
			await api(createRegistrationBlock(workspace.id, target(person)));
			notifySuccess($_('registrations.block.done', { values: { name: person.name } }));
		} catch (error) {
			notifyEventError(error);
		}
		await reload();
	}

	async function unblock(item: RegistrationBlockForManagerJsonld) {
		try {
			await api(deleteRegistrationBlock(item.id));
			notifySuccess($_('registrations.block.removed'));
		} catch (error) {
			notifyEventError(error);
		}
		await reload();
	}

	const form = createForm({
		initial: { email: '' },
		validate: ({ email }) => ({
			email: /^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email.trim())
				? undefined
				: $_('events.violation.email_invalid')
		}),
		submit: ({ email }) =>
			submitting(() => api(createRegistrationBlock(workspace.id, { email: email.trim() }))),
		onSuccess: async (_result, { email }) => {
			notifySuccess($_('registrations.block.done', { values: { name: email.trim() } }));
			form.reset({ email: '' });
			await reload();
		}
	});

	const columns = $derived([
		{ key: 'name', label: $_('registrations.people.name') },
		{ key: 'count', label: $_('registrations.people.count') },
		{ key: 'seats', label: $_('registrations.people.seats') }
	]);
</script>

<EventPage title={$_('registrations.people.title')} section="registrations">
	<DataList
		{list}
		query={people}
		caption={$_('registrations.people.title')}
		{columns}
		rowKey={(person) => person.userId ?? person.email ?? person.name}
		searchLabel={$_('registrations.search')}
		emptyTitle={$_('registrations.people.empty')}
		emptyText={$_('registrations.people.emptyText')}
	>
		{#snippet cell(person, column)}
			{#if column.key === 'name'}
				<strong>{person.name}</strong>
				{#if person.blocked}<Tag type="red" size="sm">{$_('registrations.block.tag')}</Tag>{/if}
				{#if person.email}<span class="meta">{person.email}</span>{/if}
			{:else if column.key === 'count'}
				{person.registrationCount}
			{:else}
				{person.seatCount}
			{/if}
		{/snippet}
		{#snippet rowActions(person)}
			{#if !workspace.readonly && (person.userId || person.email)}
				<div class="buttons">
					{#if person.registrationCount > 0}
						<ActionButton
							kind="ghost"
							size="small"
							onclick={() => (cancelling = person)}
							testid="person-cancel"
						>
							{$_('registrations.people.cancelAll')}<span class="bx--visually-hidden">
								&nbsp;: {person.name}
							</span>
						</ActionButton>
					{/if}
					{#if !person.blocked}
						<ActionButton
							kind="ghost"
							size="small"
							onclick={() => void block(person)}
							testid="person-block"
						>
							{$_('registrations.block.action')}<span class="bx--visually-hidden">
								&nbsp;: {person.name}
							</span>
						</ActionButton>
					{/if}
				</div>
			{/if}
		{/snippet}
	</DataList>

	<section aria-labelledby="blocks-title">
		<h2 id="blocks-title">{$_('registrations.block.listTitle')}</h2>
		<p class="hint">{$_('registrations.block.help')}</p>
		<ReadOnly>
			<QueryView
				query={blocks}
				isEmpty={(items) => items.length === 0}
				emptyTitle={$_('registrations.block.empty')}
			>
				{#snippet children(items)}
					<ul data-testid="registration-blocks">
						{#each items as item (item.id)}
							{const name = $derived(item.displayName ?? item.email ?? '')}
							<li>
								<span>
									<strong>{name}</strong>
									<span class="meta">
										{$_('registrations.block.since', {
											values: { date: formatDate(item.createdAt, $locale ?? DEFAULT_LOCALE) }
										})}
									</span>
								</span>
								<ActionButton
									kind="ghost"
									size="small"
									onclick={() => void unblock(item)}
									testid="block-remove"
								>
									{$_('registrations.block.remove')}<span class="bx--visually-hidden">
										&nbsp;: {name}
									</span>
								</ActionButton>
							</li>
						{/each}
					</ul>
				{/snippet}
			</QueryView>
			<Form
				{form}
				label={$_('registrations.block.addTitle')}
				submitLabel={$_('registrations.block.action')}
				guard={false}
			>
				<TextField
					{form}
					name="email"
					type="email"
					label={$_('registrations.block.email')}
					autocomplete="off"
					maxlength={LIMITS.email}
					required
				/>
			</Form>
		</ReadOnly>
	</section>
</EventPage>

{#if cancelling}
	{const person = $derived(cancelling)}
	<CancelModal
		heading={$_('registrations.people.cancelTitle', { values: { name: person.name } })}
		text={$_('registrations.people.cancelText', { values: { count: person.registrationCount } })}
		submit={async (reason) => {
			const { cancelled } = await api(
				cancelRegistrantRegistrations(workspace.id, { ...target(person), reason })
			);
			notifySuccess($_('registrations.people.cancelled', { values: { count: cancelled } }));
			await reload();
		}}
		onclose={() => (cancelling = undefined)}
	/>
{/if}

<style>
	section {
		margin-top: 3rem;
	}
	h2 {
		margin-bottom: 0.5rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.hint {
		max-width: 44rem;
		margin-bottom: 1rem;
	}
	.hint,
	.meta {
		color: var(--cds-text-secondary, #525252);
	}
	.meta {
		display: block;
		font-size: 0.75rem;
	}
	.buttons {
		display: flex;
		flex-wrap: wrap;
	}
	ul {
		max-width: 44rem;
		margin: 0 0 1.5rem;
		padding: 0;
		list-style: none;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1rem;
		align-items: center;
		justify-content: space-between;
		padding: 0.75rem 1rem;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
		background: var(--cds-layer-01, #f4f4f4);
		overflow-wrap: anywhere;
	}
</style>
