<script lang="ts">
	/**
	 * Heure répétée au passage à l'heure d'hiver (FS RT-01) : demande laquelle des deux occurrences
	 * est voulue. Partagé par `DateTimeField` et les plages horaires du site.
	 */
	import { _ } from 'svelte-i18n';
	import { isoOffsetLabel } from './event-time.ts';

	let {
		options,
		selected,
		onselect,
		legend = undefined
	}: {
		/** Les deux instants possibles (ISO avec décalage), dans l'ordre. */
		options: readonly [string, string];
		selected: string | undefined;
		onselect: (option: string, index: 0 | 1) => void;
		/** Par défaut : « Cette heure existe deux fois… ». */
		legend?: string;
	} = $props();

	const uid = $props.id();
</script>

<fieldset data-testid="datetime-ambiguous">
	<legend class="bx--label">{legend ?? $_('ui.datetime.ambiguous')}</legend>
	{#each options as option, index (option)}
		<label>
			<input
				type="radio"
				name={`${uid}-occurrence`}
				value={option}
				checked={selected === option}
				onchange={() => onselect(option, index === 0 ? 0 : 1)}
			/>
			{$_(index === 0 ? 'ui.datetime.firstOccurrence' : 'ui.datetime.secondOccurrence', {
				values: { offset: isoOffsetLabel(option) }
			})}
		</label>
	{/each}
</fieldset>

<style>
	fieldset {
		margin-top: 0.75rem;
		padding: 0;
		border: 0;
	}
	label {
		display: flex;
		gap: 0.5rem;
		align-items: center;
		min-height: 2.75rem;
	}
	input {
		width: 1.25rem;
		height: 1.25rem;
	}
</style>
