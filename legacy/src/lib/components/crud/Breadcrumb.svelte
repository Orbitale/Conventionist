<script lang="ts">
	import { withListQuery } from '#lib/admin/list-memory.ts';
	import { t } from '#lib/i18n/index.ts';
	import PageTitle from '../PageTitle.svelte';

	interface Props {
		items: { label: string; href?: string }[];
	}

	let { items }: Props = $props();
</script>

<!-- Q-05: back-office detail/edit/new pages are titled after their breadcrumb, most specific first. -->
<PageTitle parts={items.map((item) => item.label).reverse()} admin />

<nav aria-label={$t('common.breadcrumb')}>
	<ol class="breadcrumb">
		{#each items as item, index (index)}
			{#if item.href && index < items.length - 1}
				<!-- Q-15: a list link goes back to the list as it was left (page, sort, search). -->
				<li class="breadcrumb-item"><a href={withListQuery(item.href)}>{item.label}</a></li>
			{:else}
				<li class="breadcrumb-item active" aria-current="page">{item.label}</li>
			{/if}
		{/each}
	</ol>
</nav>
