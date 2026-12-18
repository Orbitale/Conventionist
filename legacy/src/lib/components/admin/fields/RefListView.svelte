<script lang="ts">
	import type { RefListField } from '#lib/admin/fields.ts';
	import { adminUrls } from '#lib/admin/paths.ts';
	import ItemList from '#lib/components/display/ItemList.svelte';
	import type { Ref } from '#lib/types.ts';

	interface Props {
		field: RefListField;
		value: unknown;
	}

	let { field, value }: Props = $props();

	// ADM-023: association lists as `<ul>`, at most 5 items, each a link to its page.
	let items = $derived(
		(Array.isArray(value) ? (value as Ref[]) : []).map((ref) => ({
			label: ref.name,
			href: field.options.crud ? $adminUrls.view(field.options.crud, ref.id) : undefined
		}))
	);
</script>

<ItemList {items} />
