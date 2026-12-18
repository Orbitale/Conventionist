<script lang="ts">
	import ErrorContent from '#lib/components/display/ErrorContent.svelte';
</script>

<!-- QUIRKS-2 N-10: errors of the public pages (unknown event, time slot...) are rendered inside the
	public layout, with its navbar (language, theme, account links). -->
<ErrorContent />
