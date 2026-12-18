<script lang="ts">
	import { paths } from '#lib/components/public/paths.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import { currentInstance, instances } from '#lib/instances.svelte.ts';

	// docs/INSTANCES.md §5: the page shows its usual network error; this offers another instance.
	let active = $derived(currentInstance());
</script>

{#if instances.unreachable && active?.kind === 'remote'}
	<div
		class="alert alert-warning alert-dismissible rounded-0 mb-0 py-2 small text-center"
		role="alert"
	>
		<i class="fas fa-plug-circle-xmark" aria-hidden="true"></i>
		{$t('app_instances.unreachable', { name: active.name })}
		<a
			class="alert-link ms-1"
			href={paths.instances($locale)}
			onclick={() => (instances.unreachable = false)}
		>
			{$t('app_instances.unreachable_link')}
		</a>
		<button
			type="button"
			class="btn-close py-2"
			aria-label={$t('common.close')}
			onclick={() => (instances.unreachable = false)}
		></button>
	</div>
{/if}
