<script lang="ts">
	/** Texte légal de l'instance, saisi par son administration (FS PUB-09). */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { getInstanceLegal } from '#lib/api/generated/endpoints/instance-legal/instance-legal.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import RichText from '#lib/session/RichText.svelte';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const query = createQuery(() => api(getInstanceLegal()));
</script>

<Page title={$_('site.privacy.title')}>
	<QueryView
		{query}
		isEmpty={(legal) => !legal.privacyPolicy}
		emptyTitle={$_('site.privacy.empty')}
		emptyText={$_('site.legal.emptyText')}
	>
		{#snippet children(legal)}
			<div class="text"><RichText html={legal.privacyPolicy} /></div>
		{/snippet}
	</QueryView>
</Page>

<style>
	.text {
		max-width: 44rem;
	}
</style>
