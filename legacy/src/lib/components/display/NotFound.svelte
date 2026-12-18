<script lang="ts">
	import { t } from '#lib/i18n/index.ts';
	import PageTitle from '../PageTitle.svelte';

	interface Props {
		/** Already translated explanation; defaults to the generic "page not found". */
		message?: string;
		/** "Back" link. */
		href: string;
		backLabel: string;
		admin?: boolean;
	}

	let { message, href, backLabel, admin = false }: Props = $props();
</script>

<!-- Q-04: an unknown item looks like the 404 page, not like an error inside a working page. -->
<PageTitle parts={[$t('public.not_found.page'), '404']} {admin} />

<div class="text-center py-5">
	<p class="display-4" aria-hidden="true">404</p>
	<h1 class="h3">{$t('public.not_found.title')}</h1>
	<p class="lead text-body-secondary">{message ?? $t('public.not_found.page')}</p>
	<a class="btn btn-primary" {href}>
		<i class="fas fa-arrow-left" aria-hidden="true"></i>
		{backLabel}
	</a>
</div>
