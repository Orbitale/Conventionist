<script lang="ts">
	import { page } from '$app/state';
	import SlotEditor from '#lib/schedule/SlotEditor.svelte';

	const slotId = $derived(page.params.slotId ?? '');
</script>

{#key slotId}<SlotEditor {slotId} />{/key}
