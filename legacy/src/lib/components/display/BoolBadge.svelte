<script lang="ts">
	import { t } from '#lib/i18n/index.ts';

	let { value }: { value: boolean } = $props();
</script>

<span class="badge {value ? 'text-bg-success' : 'text-bg-secondary'}">
	{value ? $t('common.yes') : $t('common.no')}
</span>
