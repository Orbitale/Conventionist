<script lang="ts">
	import { adminBase } from '#lib/admin/paths.ts';
	import NotFound from '#lib/components/display/NotFound.svelte';
	import { t } from '#lib/i18n/index.ts';
</script>

<!-- Unknown section (known ones redirect to their list in `+page.ts`). -->
<NotFound href={$adminBase} backLabel={$t('labels.dashboard')} admin />
