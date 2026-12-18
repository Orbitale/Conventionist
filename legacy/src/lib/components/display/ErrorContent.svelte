<script lang="ts">
	import { page } from '$app/state';
	import { paths } from '#lib/components/public/paths.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import PageTitle from '../PageTitle.svelte';
	import NotFound from './NotFound.svelte';

	// Body of the error pages (QUIRKS-2 N-10): a 404 looks like the "not found" state of the pages
	// (same wording in every target), other errors say that something went wrong.
</script>

{#if page.status === 404}
	<NotFound href={paths.home($locale)} backLabel={$t('link.back_home')} />
{:else}
	<PageTitle parts={[$t('errors.internal'), String(page.status)]} />
	<div class="text-center py-5">
		<p class="display-4" aria-hidden="true">{page.status}</p>
		<h1 class="h3">{$t('errors.internal')}</h1>
		<a class="btn btn-primary" href={paths.home($locale)}>
			<i class="fas fa-house" aria-hidden="true"></i>
			{$t('link.back_home')}
		</a>
	</div>
{/if}
