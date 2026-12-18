<script lang="ts">
	/** Prochaine remise à zéro de la démonstration, à l'heure de l'appareil (FS DEMO-02). */
	import { _, locale } from 'svelte-i18n';
	import { instance } from '#lib/api/instance.svelte.ts';
	import { formatDateTime } from '#lib/i18n/format.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';

	const resetAt = $derived(instance.info?.demoResetAt);
</script>

{#if resetAt}
	<time datetime={resetAt} data-testid="demo-reset">
		{$_('instance.demo.reset', {
			values: { date: formatDateTime(resetAt, $locale ?? DEFAULT_LOCALE) }
		})}
	</time>
{/if}
