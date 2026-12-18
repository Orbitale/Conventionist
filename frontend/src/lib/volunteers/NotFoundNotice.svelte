<script lang="ts">
	/** Objet supprimé, ou hors du périmètre du compte : même message (SEC-02). */
	import { _ } from 'svelte-i18n';
	import EmptyState from '#lib/ui/states/EmptyState.svelte';
</script>

<div data-testid="not-found"><EmptyState title={$_('errors.notFound')} /></div>
