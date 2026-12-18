<script lang="ts">
	/** Une plage horaire : jour, début, fin (« le lendemain » si la fin précède le début). */
	import { Select, SelectItem, TextArea } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import { dayLabel } from './format.ts';
	import OccurrenceChoice from '#lib/ui/time/OccurrenceChoice.svelte';
	import { ambiguousTimes, editRange, endsNextDay, type RangeDraft } from './ranges.ts';

	let {
		range,
		days,
		legend,
		timeZone,
		commentLabel = undefined,
		onchange,
		onremove = undefined
	}: {
		range: RangeDraft;
		days: readonly { day: string; phase: 'before' | 'event' | 'after' }[];
		/** Nomme la plage : « Disponibilité 1 ». */
		legend: string;
		/** Fuseau de l'évènement : sait quand une heure existe deux fois. */
		timeZone: string;
		/** Présent : la plage accepte une précision libre, sous ce libellé. */
		commentLabel?: string;
		onchange: (range: RangeDraft) => void;
		/** Absent : la plage ne se retire pas. */
		onremove?: () => void;
	} = $props();

	const uid = $props.id();
	const ambiguous = $derived(ambiguousTimes(range, timeZone));
	const options = $derived(
		days.some(({ day }) => day === range.day)
			? days
			: [{ day: range.day, phase: 'event' as const }, ...days]
	);
</script>

<fieldset data-testid="range">
	<legend>{legend}</legend>
	<div class="row">
		<div class="day">
			<Select
				id={`${uid}-day`}
				labelText={$_('public.range.day')}
				bind:selected={
					() => range.day,
					(value: string | number | undefined) =>
						onchange(editRange(range, { day: String(value ?? '') }))
				}
			>
				{#each options as { day, phase } (day)}
					<SelectItem
						value={day}
						text={phase === 'event'
							? dayLabel(day, $locale ?? 'fr')
							: `${dayLabel(day, $locale ?? 'fr')} (${$_(`public.range.${phase}`)})`}
					/>
				{/each}
			</Select>
		</div>
		<label class="time" for={`${uid}-from`}>
			<span class="bx--label">{$_('public.range.from')}</span>
			<input
				id={`${uid}-from`}
				class="bx--text-input"
				type="time"
				value={range.from}
				oninput={(event) => onchange(editRange(range, { from: event.currentTarget.value }))}
			/>
		</label>
		<label class="time" for={`${uid}-to`}>
			<span class="bx--label">{$_('public.range.to')}</span>
			<input
				id={`${uid}-to`}
				class="bx--text-input"
				type="time"
				value={range.to}
				oninput={(event) => onchange(editRange(range, { to: event.currentTarget.value }))}
			/>
		</label>
		{#if onremove}
			<div class="remove">
				<ActionButton kind="ghost" size="field" write={false} onclick={onremove}>
					{$_('public.range.remove')}<span class="bx--visually-hidden"> : {legend}</span>
				</ActionButton>
			</div>
		{/if}
	</div>
	<p role="status">{endsNextDay(range) ? $_('public.range.nextDay') : ''}</p>
	{#if ambiguous.from}
		<OccurrenceChoice
			options={ambiguous.from}
			selected={range.fromOccurrence === undefined
				? undefined
				: ambiguous.from[range.fromOccurrence]}
			legend={$_('public.range.ambiguous', { values: { time: range.from } })}
			onselect={(_option, fromOccurrence) => onchange({ ...range, fromOccurrence })}
		/>
	{/if}
	{#if ambiguous.to}
		<OccurrenceChoice
			options={ambiguous.to}
			selected={range.toOccurrence === undefined ? undefined : ambiguous.to[range.toOccurrence]}
			legend={$_('public.range.ambiguous', { values: { time: range.to } })}
			onselect={(_option, toOccurrence) => onchange({ ...range, toOccurrence })}
		/>
	{/if}
	{#if commentLabel !== undefined}
		<div class="comment">
			<TextArea
				id={`${uid}-comment`}
				labelText={`${commentLabel} ${$_('ui.form.optional')}`}
				rows={2}
				maxCount={LIMITS.text}
				bind:value={
					() => range.comment ?? '',
					(value: string | null | undefined) => onchange({ ...range, comment: value ?? '' })
				}
			/>
		</div>
	{/if}
</fieldset>

<style>
	fieldset {
		min-width: 0;
		margin: 0;
		padding: 0.75rem;
		border: 1px solid var(--cds-border-subtle, #e0e0e0);
	}
	legend {
		padding-inline: 0.25rem;
		font-size: 0.875rem;
		font-weight: 600;
	}
	.row {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem;
		align-items: flex-end;
	}
	.day {
		flex: 1 1 15rem;
		min-width: 0;
	}
	.time {
		flex: 1 1 6.5rem;
	}
	.time input {
		color-scheme: inherit;
	}
	p {
		margin: 0;
		font-size: 0.875rem;
	}
	.comment {
		margin-top: 0.75rem;
	}
	p:not(:empty) {
		margin-top: 0.5rem;
	}
</style>
