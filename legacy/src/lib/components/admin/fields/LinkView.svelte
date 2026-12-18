<script lang="ts">
	import type { LinkField } from '#lib/admin/fields.ts';
	import { adminUrls } from '#lib/admin/paths.ts';

	interface Props {
		field: LinkField;
		value: unknown;
		data?: Record<string, unknown>;
	}

	let { field, value, data = {} }: Props = $props();

	let id = $derived(data[field.options.idKey]);
</script>

{#if typeof id === 'string' && id}
	<a href={$adminUrls.view(field.options.crud, id)}>{value ?? ''}</a>
{:else}
	{value ?? ''}
{/if}
