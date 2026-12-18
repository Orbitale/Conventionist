<script lang="ts">
	import { t } from '#lib/i18n/index.ts';
	import { plural } from './plural.ts';

	interface Props {
		items: { label: string; href?: string }[];
		/** Legacy `maxItems` option of the association/array fields (ADM-022, ADM-023). */
		max?: number;
	}

	let { items, max = 5 }: Props = $props();

	let shown = $derived(items.slice(0, max));
	let more = $derived(Math.max(0, items.length - max));
</script>

{#if items.length}
	<ul class="list-unstyled mb-0">
		{#each shown as item, index (index)}
			<li>
				{#if item.href}<a href={item.href}>{item.label}</a>{:else}{item.label}{/if}
			</li>
		{/each}
		{#if more}
			<li class="text-body-secondary small">
				{plural($t('admin.field.association.too_many'), more).replaceAll('{count}', String(more))}
			</li>
		{/if}
	</ul>
{:else}
	<span class="text-body-secondary">{$t('common.none')}</span>
{/if}
