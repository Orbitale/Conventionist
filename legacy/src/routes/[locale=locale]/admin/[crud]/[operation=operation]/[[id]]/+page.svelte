<script lang="ts">
	import { getRequestParams, resolveOperationComponent } from '@orbitale/svelte-admin';
	import { browser } from '$app/env';
	import { beforeNavigate } from '$app/navigation';
	import { page } from '$app/state';
	import { captureFormValues, clearCarriedFormValues, formPageKey } from '#lib/admin/carry-over.ts';
	import {
		blockUnload,
		formGuard,
		guardNavigation,
		trackFormChanges
	} from '#lib/admin/form-guard.svelte.ts';
	import { isLocaleSwitch } from '#lib/admin/locale-switch.ts';
	import { dashboardContext } from '#lib/admin/dashboard.ts';
	import { loadedEntity } from '#lib/admin/loaded-entity.svelte.ts';
	import { adminBase, adminUrl, type AdminCrud } from '#lib/admin/paths.ts';
	import { accountsEnabled } from '#lib/instances.svelte.ts';
	import Breadcrumb from '#lib/components/crud/Breadcrumb.svelte';
	import NotFound from '#lib/components/display/NotFound.svelte';
	import PageTitle from '#lib/components/PageTitle.svelte';
	import { t } from '#lib/i18n/index.ts';
	import { session } from '#lib/stores/session.svelte.ts';

	// `/{locale}/admin/{crud}/{operation}[/{id}]`: one SvelteAdmin operation (docs/SVELTEADMIN.md §4).
	// The id of item operations is a route param (`page.params.id`), part of the request parameters.
	// The dashboard of the admin layout (SA-15: one instance, `setDashboardContext`).
	const currentDashboard = dashboardContext();
	let dashboard = $derived(currentDashboard());
	let crudName = $derived(page.params.crud ?? '');
	let operationName = $derived(page.params.operation ?? '');
	let crud = $derived(dashboard?.findCrud(crudName));
	let operation = $derived(crud ? dashboard?.findOperation(crud.name, operationName) : undefined);
	let Operation = $derived(
		dashboard && operation ? resolveOperationComponent(dashboard.theme, operation) : undefined
	);
	// The query string is only read in the browser (static targets prerender these pages).
	let requestParameters = $derived(browser ? getRequestParams(page, true) : { ...page.params });
	let id = $derived(typeof requestParameters.id === 'string' ? requestParameters.id : '');

	// Q-05: every page names itself (breadcrumb + `<title>`). The name of the viewed or edited
	// entity comes from SvelteAdmin's own loading (`loaded-entity.svelte.ts`, SA-13).
	let entityName = $derived(
		loadedEntity.key === `${crudName}/${operationName}/${id}` ? loadedEntity.name : null
	);

	let listLabel = $derived(crud ? $t(crud.options.label.plural) : '');
	let listHref = $derived(crud ? (dashboard?.operationUrl(crud.name, 'list') ?? '') : '');
	let isForm = $derived(operationName === 'new' || operationName === 'edit');

	// SA-01 / N-01: a language switch keeps what was typed (`carry-over.ts`); Q-19: leaving a form
	// with unsaved changes asks first (`form-guard.svelte.ts`).
	let formHolder: HTMLElement | undefined = $state();
	let pageKey = $derived(formPageKey(crudName, operationName, id));
	beforeNavigate((navigation) => {
		if (
			isForm &&
			formGuard.dirty &&
			formHolder &&
			operation &&
			isLocaleSwitch(navigation.from, navigation.to)
		) {
			captureFormValues(pageKey, formHolder, operation);
		}
		guardNavigation(navigation);
	});
	// Values carried to another page than theirs are dropped.
	$effect(() => clearCarriedFormValues(pageKey));

	let usersUnavailable = $derived(crudName === 'users' && !accountsEnabled());
	let usersForbidden = $derived(crudName === 'users' && !session.user?.is_admin);
</script>

<svelte:window onbeforeunload={blockUnload} />

{#if usersUnavailable}
	<!-- ADM-020, D-4: no user management in the local targets. -->
	<PageTitle parts={[$t('admin.user.list_title')]} admin />
	<div class="alert alert-info" role="alert">{$t('admin.user.local_target')}</div>
{:else if usersForbidden}
	<PageTitle parts={[$t('admin.user.list_title')]} admin />
	<div class="alert alert-danger" role="alert">{$t('errors.forbidden')}</div>
{:else if !dashboard || !crud || !operation || !Operation}
	<NotFound href={$adminBase} backLabel={$t('labels.dashboard')} admin />
{:else}
	{#if operationName === 'list'}
		<PageTitle parts={[listLabel]} admin />
	{:else if operationName === 'new'}
		<Breadcrumb items={[{ label: listLabel, href: listHref }, { label: $t('crud.new') }]} />
	{:else if operationName === 'view'}
		<Breadcrumb
			items={[{ label: listLabel, href: listHref }, { label: entityName ?? $t('common.view') }]}
		/>
	{:else if operationName === 'edit'}
		<Breadcrumb
			items={[
				{ label: listLabel, href: listHref },
				...(entityName
					? [
							{
								label: entityName,
								href: adminUrl(page.params.locale ?? 'fr', crudName as AdminCrud, 'view', { id })
							}
						]
					: []),
				{ label: $t('common.edit') }
			]}
		/>
	{/if}
	{#if operationName === 'list'}
		<Operation {dashboard} {crud} {operation} {requestParameters} />
	{:else}
		<!-- Another entity (edit A → edit B) is a new form: no state carried over (N-09). -->
		{#key `${crud.name}/${operation.name}/${id}`}
			{#if isForm}
				<div bind:this={formHolder} {@attach trackFormChanges}>
					<Operation {dashboard} {crud} {operation} {requestParameters} />
				</div>
			{:else}
				<Operation {dashboard} {crud} {operation} {requestParameters} />
			{/if}
		{/key}
	{/if}
{/if}
