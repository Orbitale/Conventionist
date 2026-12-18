<script lang="ts">
	import { page } from '$app/state';
	import SessionEditor from '#lib/schedule/SessionEditor.svelte';

	const sessionId = $derived(page.params.sessionId ?? '');
</script>

{#key sessionId}<SessionEditor {sessionId} />{/key}
