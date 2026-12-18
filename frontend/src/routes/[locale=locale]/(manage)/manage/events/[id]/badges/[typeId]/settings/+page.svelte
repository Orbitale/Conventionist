<script lang="ts">
	/** Modèle d'une liste de badges ; copie et suppression (les listes fournies ne se suppriment pas). */
	import { TextInput } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { deleteBadgeType, duplicateBadgeType } from '#lib/api/generated/endpoints/badge/badge.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { fetchBadgeTypes } from '#lib/badges/api.ts';
	import BadgesPage from '#lib/badges/BadgesPage.svelte';
	import { badgeErrors } from '#lib/badges/errors.ts';
	import TypeForm from '#lib/badges/TypeForm.svelte';
	import type { BadgeType } from '#lib/badges/types.ts';
	import { navigate } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { confirmDeletion, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import FormModal from '#lib/volunteers/FormModal.svelte';
	import NotFoundNotice from '#lib/volunteers/NotFoundNotice.svelte';

	const uid = $props.id();
	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}/badges`);
	const typeId = $derived(page.params.typeId ?? '');
	const query = createQuery(async () => (workspace.manager ? fetchBadgeTypes(workspace.id) : []));
	const type = $derived(query.data?.find(({ id }) => id === typeId));

	let copying = $state(false);
	let copyName = $state('');

	async function destroy(target: BadgeType) {
		const consequence = $_('badges.type.deleteText', { values: { count: target.entryCount } });
		if (!(await confirmDeletion(target.name, consequence))) return;
		try {
			await api(deleteBadgeType(target.id));
			notifySuccess($_('badges.type.deleted', { values: { name: target.name } }));
			await navigate(base);
		} catch (error) {
			badgeErrors.notify(error);
		}
	}
</script>

<BadgesPage
	title={$_('badges.type.edit')}
	subtitle={type?.name}
	crumbs={type ? [{ label: type.name, to: `/badges/${type.id}` }] : []}
>
	<QueryView {query}>
		{#if !type}
			<NotFoundNotice />
		{:else}
			<ReadOnly>
				{#key type.version}
					<TypeForm
						{type}
						onsaved={async () => {
							notifySuccess($_('badges.type.saved'));
							await navigate(`${base}/${typeId}`);
						}}
						onreload={() => query.reload()}
					/>
				{/key}
				<section aria-labelledby="more-title">
					<h2 id="more-title">{$_('badges.type.more')}</h2>
					<p>
						{$_(type.kind === 'custom' ? 'badges.type.moreText' : 'badges.type.providedText')}
					</p>
					<div>
						<ActionButton
							kind="tertiary"
							size="field"
							onclick={() => {
								copyName = $_('badges.type.copyName', { values: { name: type.name } });
								copying = true;
							}}
						>
							{$_('badges.type.duplicate')}
						</ActionButton>
						{#if type.kind === 'custom'}
							<ActionButton
								kind="danger-tertiary"
								size="field"
								onclick={() => void destroy(type)}
								testid="badge-type-delete"
							>
								{$_('badges.type.delete')}
							</ActionButton>
						{/if}
					</div>
				</section>
			</ReadOnly>
		{/if}
	</QueryView>
</BadgesPage>

{#if copying}
	<FormModal
		heading={$_('badges.type.duplicate')}
		submitLabel={$_('badges.type.duplicate')}
		disabled={copyName.trim() === ''}
		errorText={badgeErrors.text}
		submit={async () => {
			const copy = await api(duplicateBadgeType(typeId, { name: copyName.trim() }));
			notifySuccess($_('badges.type.created', { values: { name: copy.name } }));
			await navigate(`${base}/${copy.id}`);
		}}
		onclose={() => (copying = false)}
		focus="#{uid}-copy"
	>
		<TextInput
			id="{uid}-copy"
			labelText={$_('badges.type.name')}
			maxlength={LIMITS.name}
			bind:value={() => copyName, (value) => (copyName = String(value ?? ''))}
		/>
	</FormModal>
{/if}

<style>
	section {
		margin-block: 2.5rem;
	}
	h2 {
		margin-bottom: 0.25rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	p {
		max-width: 44rem;
		margin-bottom: 0.75rem;
		color: var(--cds-text-secondary, #525252);
	}
	div {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
	}
</style>
