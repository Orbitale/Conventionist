<script lang="ts">
	import { page } from '$app/state';
	import { adminBase } from '#lib/admin/paths.ts';
	import NotFound from '#lib/components/display/NotFound.svelte';
	import PageTitle from '#lib/components/PageTitle.svelte';
	import { t } from '#lib/i18n/index.ts';

	// Errors of the back-office routes (unknown section or operation, REVIEW-SVELTEADMIN SA-06):
	// shown inside the admin shell, with a link back to the dashboard.
</script>

{#if page.status === 404}
	<NotFound href={$adminBase} backLabel={$t('labels.dashboard')} admin />
{:else}
	<PageTitle
		parts={[$t(page.status === 403 ? 'errors.forbidden' : 'errors.internal'), String(page.status)]}
		admin
	/>
	<div class="text-center py-5">
		<p class="display-4" aria-hidden="true">{page.status}</p>
		<h1 class="h3">{$t(page.status === 403 ? 'errors.forbidden' : 'errors.internal')}</h1>
		<a class="btn btn-primary" href={$adminBase}>
			<i class="fas fa-arrow-left" aria-hidden="true"></i>
			{$t('labels.dashboard')}
		</a>
	</div>
{/if}
