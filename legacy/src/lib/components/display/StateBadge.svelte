<script lang="ts">
	import { t } from '#lib/i18n/index.ts';
	import type { ScheduledActivityState } from '#lib/types.ts';
	import { STATE_STYLES } from './states.ts';

	interface Props {
		state: ScheduledActivityState;
		/** Long label (`scheduled_activity.state.*`) instead of the short one. */
		long?: boolean;
	}

	let { state, long = false }: Props = $props();

	let style = $derived(STATE_STYLES[state]);
</script>

<span class="badge {style.badge}" title={$t(`scheduled_activity.state.${state}`)}>
	<i class={style.icon} aria-hidden="true"></i>
	{long ? $t(`scheduled_activity.state.${state}`) : $t(style.short)}
</span>
