<script lang="ts">
	/**
	 * Utilisateurs de l'instance (FS INST-03) : recherche par nom ou adresse, filtres par rôle
	 * global, vérification et activation, pagination — le tout dans l'URL (RT-06).
	 */
	import { Select, SelectItem } from 'carbon-components-svelte';
	import UserFollow from 'carbon-icons-svelte/lib/UserFollow.svelte';
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { listUsers } from '#lib/api/generated/endpoints/admin-user/admin-user.ts';
	import type { AdminUserJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { formatDateTime } from '#lib/i18n/format.ts';
	import { USER_FILTERS, accountStatus, globalRoles, userListParams } from '#lib/instance/users.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { navigate } from '#lib/events/navigate.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import DataList from '#lib/ui/list/DataList.svelte';
	import { collection } from '#lib/ui/list/hydra.ts';
	import { useListState } from '#lib/ui/list/use-list-state.svelte.ts';
	import Page from '#lib/ui/Page.svelte';

	const list = useListState({ filters: USER_FILTERS });
	const users = createQuery(() =>
		api(listUsers(userListParams(list.apiParams()))).then((data) =>
			collection<AdminUserJsonld>(data)
		)
	);

	const filterControls = $derived([
		{
			name: 'role',
			label: $_('instance.users.filters.role'),
			options: [
				{ value: 'none', label: $_('instance.users.filters.roleNone') },
				{ value: 'ROLE_ADMIN', label: $_('instance.users.roles.ROLE_ADMIN') },
				{ value: 'ROLE_SUPER_ADMIN', label: $_('instance.users.roles.ROLE_SUPER_ADMIN') }
			]
		},
		{
			name: 'verified',
			label: $_('instance.users.filters.verified'),
			options: [
				{ value: 'true', label: $_('instance.users.filters.verifiedYes') },
				{ value: 'false', label: $_('instance.users.filters.verifiedNo') }
			]
		},
		{
			name: 'disabled',
			label: $_('instance.users.filters.disabled'),
			options: [
				{ value: 'false', label: $_('instance.users.filters.disabledNo') },
				{ value: 'true', label: $_('instance.users.filters.disabledYes') }
			]
		}
	]);
</script>

<Page
	title={$_('instance.users.title')}
	breadcrumb={[
		{ label: $_('instance.title'), to: '/manage/instance' },
		{ label: $_('instance.users.title') }
	]}
>
	{#snippet actions()}
		<ActionButton
			testid="users-invite"
			icon={UserFollow}
			onclick={() => void navigate('/manage/instance/users/invite')}
		>
			{$_('instance.users.invite')}
		</ActionButton>
	{/snippet}

	<DataList
		{list}
		query={users}
		caption={$_('instance.users.title')}
		searchLabel={$_('instance.users.search')}
		emptyTitle={$_('instance.users.empty')}
		rowKey={(user) => user.id}
		columns={[
			{ key: 'name', label: $_('instance.users.columns.name') },
			{ key: 'email', label: $_('instance.users.columns.email') },
			{ key: 'roles', label: $_('instance.users.columns.roles') },
			{ key: 'status', label: $_('instance.users.columns.status') },
			{ key: 'totp', label: $_('instance.users.columns.totp') },
			{ key: 'lastLogin', label: $_('instance.users.columns.lastLogin') }
		]}
	>
		{#snippet filters()}
			{#each filterControls as control (control.name)}
				<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
				<Select
					size="xl"
					labelText={control.label}
					selected={list.filters[control.name] ?? ''}
					data-testid={`users-filter-${control.name}`}
					on:update={(event) => list.setFilter(control.name, String(event.detail ?? ''))}
				>
					<SelectItem value="" text={$_('ui.list.allValues')} />
					{#each control.options as option (option.value)}
						<SelectItem value={option.value} text={option.label} />
					{/each}
				</Select>
			{/each}
		{/snippet}
		{#snippet cell(user, column)}
			{#if column.key === 'name'}
				<AppLink
					to={`/manage/instance/users/${user.id}`}
					class="bx--link user-link"
					data-testid={`user-link-${user.id}`}
				>
					{user.displayName}
				</AppLink>
			{:else if column.key === 'email'}
				{user.email}
			{:else if column.key === 'roles'}
				{globalRoles(user)
					.map((role) => $_(`instance.users.roles.${role}`))
					.join(', ') || $_('instance.users.roles.none')}
			{:else if column.key === 'status'}
				{$_(`instance.users.status.${accountStatus(user)}`)}
			{:else if column.key === 'totp'}
				{user.totpEnabled ? $_('instance.users.totp.on') : $_('instance.users.totp.off')}
			{:else}
				{user.lastLoginAt
					? formatDateTime(user.lastLoginAt, $locale ?? 'fr')
					: $_('instance.users.never')}
			{/if}
		{/snippet}
	</DataList>
</Page>

<style>
	:global(.user-link) {
		/* Cible d'au moins 24 px de haut (WCAG 2.5.8). */
		display: inline-block;
		min-height: 1.5rem;
	}
</style>
