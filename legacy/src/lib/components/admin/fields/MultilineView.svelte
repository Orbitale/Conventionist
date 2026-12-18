<script lang="ts">
	let { value }: { value: unknown } = $props();
</script>

<span class="text-pre-line">{typeof value === 'string' ? value : ''}</span>
