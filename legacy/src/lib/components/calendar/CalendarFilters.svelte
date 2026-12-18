<script lang="ts">
	import { untrack } from 'svelte';
	import { STATE_STYLES } from '#lib/components/display/states.ts';
	import { t } from '#lib/i18n/index.ts';
	import { SCHEDULED_ACTIVITY_STATES, type ScheduledActivityState } from '#lib/types.ts';

	interface Props {
		states: ScheduledActivityState[];
		onApply: (states: ScheduledActivityState[]) => void;
	}

	let { states, onApply }: Props = $props();

	// Port of templates/admin/calendar/event/filters.html.twig (ADM-016a).
	let selected: ScheduledActivityState[] = $state(untrack(() => [...states]));

	function toggle(state: ScheduledActivityState, checked: boolean) {
		selected = checked ? [...selected, state] : selected.filter((s) => s !== state);
	}

	function submit(event: SubmitEvent) {
		event.preventDefault();
		onApply(SCHEDULED_ACTIVITY_STATES.filter((s) => selected.includes(s)));
	}
</script>

<div class="card mt-3 mb-3">
	<div class="card-body">
		<form onsubmit={submit}>
			<fieldset>
				<legend class="h5">{$t('labels.filters_colon')}</legend>
				<div class="d-flex flex-wrap gap-2" role="group">
					{#each SCHEDULED_ACTIVITY_STATES as state (state)}
						<input
							type="checkbox"
							id="filter-state-{state}"
							class="btn-check"
							autocomplete="off"
							checked={selected.includes(state)}
							onchange={(event) => toggle(state, event.currentTarget.checked)}
						/>
						<label class="btn btn-outline-primary" for="filter-state-{state}">
							<span class="badge {STATE_STYLES[state].badge}">
								<i class={STATE_STYLES[state].icon} aria-hidden="true"></i>
							</span>
							{$t(`scheduled_activity.state.${state}`)}
						</label>
					{/each}
				</div>
			</fieldset>
			<button type="submit" class="btn btn-secondary mt-2">
				<i class="fas fa-filter" aria-hidden="true"></i>
				{$t('apply_filters')}
			</button>
		</form>
	</div>
</div>
