<script lang="ts">
	import { t } from '#lib/i18n/index.ts';

	interface Props {
		/**
		 * Milliseconds before the spinner appears (Q-35): quick loads finish before it shows, so the
		 * page does not flash a loading state. `0` shows it at once.
		 */
		delay?: number;
		/** Small spinner inside a line (toolbar) instead of a centred block. */
		inline?: boolean;
	}

	let { delay = 200, inline = false }: Props = $props();

	let visible = $state(false);

	$effect(() => {
		if (delay <= 0) {
			visible = true;
			return;
		}
		const timer = setTimeout(() => (visible = true), delay);
		return () => clearTimeout(timer);
	});
</script>

{#if inline}
	{#if visible}
		<span class="spinner-border spinner-border-sm text-secondary" role="status">
			<span class="visually-hidden">{$t('common.loading')}</span>
		</span>
	{/if}
{:else}
	<div class="text-center py-5" aria-busy="true">
		{#if visible}
			<span class="spinner-border text-secondary" role="status">
				<span class="visually-hidden">{$t('common.loading')}</span>
			</span>
		{/if}
	</div>
{/if}
