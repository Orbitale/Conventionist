<script lang="ts">
	/**
	 * Suggestions de créneaux (FS PROP-04, PROP-08) : cocher des créneaux proposés par
	 * l'organisation, ou indiquer d'autres horaires. Le caractère NON GARANTI est dit avant la saisie.
	 */
	import { Checkbox, Select, SelectItem } from 'carbon-components-svelte';
	import Add from 'carbon-icons-svelte/lib/Add.svelte';
	import { tick } from 'svelte';
	import { _, locale } from 'svelte-i18n';
	import Notice from '#lib/account/Notice.svelte';
	import type { ProposableSlot } from '#lib/account/types.ts';
	import { hours } from '#lib/account/when.ts';
	import { dayLabel } from '#lib/site/format.ts';
	import RangeFields from '#lib/site/RangeFields.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import type { LocationOption } from './offer.ts';
	import {
		MAX_SUGGESTIONS,
		slotsByDay,
		suggestionCount,
		type FreeSuggestion,
		type Suggestions
	} from './suggestions.ts';

	let {
		id,
		value,
		slots,
		locations,
		days,
		timeZone,
		onchange,
		error = undefined,
		slotsHint = undefined
	}: {
		id: string;
		value: Suggestions;
		slots: readonly ProposableSlot[];
		locations: readonly LocationOption[];
		/** Jours de l'évènement : une suggestion tient dans ses dates. */
		days: readonly string[];
		timeZone: string;
		onchange: (value: Suggestions) => void;
		error?: string;
		/** Explication quand les créneaux proposés ne peuvent pas être montrés. */
		slotsHint?: string;
	} = $props();

	let root = $state<HTMLElement>();
	const full = $derived(suggestionCount(value) >= MAX_SUGGESTIONS);
	const grouped = $derived(slotsByDay(slots));
	const dayOptions = $derived(days.map((day) => ({ day, phase: 'event' as const })));

	function toggle(slotId: string, checked: boolean) {
		const slotIds = value.slotIds.filter((candidate) => candidate !== slotId);
		onchange({ ...value, slotIds: checked ? [...slotIds, slotId] : slotIds });
	}

	const change = (next: FreeSuggestion) =>
		onchange({
			...value,
			ranges: value.ranges.map((range) => (range.key === next.key ? next : range))
		});

	async function add() {
		const previous = value.ranges[value.ranges.length - 1];
		onchange({
			...value,
			ranges: [
				...value.ranges,
				{
					key: crypto.randomUUID(),
					day: previous?.day ?? days[0] ?? '',
					from: '',
					to: '',
					locationId: ''
				}
			]
		});
		await tick();
		root?.querySelector<HTMLElement>('.range:last-of-type select')?.focus();
	}

	async function remove(key: string) {
		onchange({ ...value, ranges: value.ranges.filter((range) => range.key !== key) });
		await tick();
		root?.querySelector<HTMLElement>('.add button')?.focus();
	}
</script>

<div
	{id}
	class="suggestions"
	bind:this={root}
	tabindex="-1"
	role="group"
	aria-label={$_('activities.suggestions.title')}
	aria-describedby={error ? `${id}-error` : `${id}-notice`}
	data-testid="suggestions"
>
	<h2>{$_('activities.suggestions.title')} {$_('ui.form.optional')}</h2>
	<div id={`${id}-notice`}>
		<Notice
			title={$_('activities.suggestions.notGuaranteed')}
			tone="warning"
			testid="suggestions-notice"
		>
			<p>{$_('activities.suggestions.notGuaranteedText')}</p>
		</Notice>
	</div>
	{#if error}<p class="error" id={`${id}-error`}>{error}</p>{/if}

	{#if slotsHint}
		<p class="hint">{slotsHint}</p>
	{:else if grouped.length > 0}
		<p class="hint">{$_('activities.suggestions.slotsHelp')}</p>
	{/if}
	{#each grouped as { day, slots: daySlots } (day)}
		<fieldset data-testid="slot-day">
			<legend>{dayLabel(day, $locale ?? 'fr')}</legend>
			{#each daySlots as slot (slot.id)}
				<Checkbox
					labelText={[hours(slot), slot.locationFullName, slot.equipment]
						.filter(Boolean)
						.join(' · ')}
					disabled={full && !value.slotIds.includes(slot.id)}
					bind:checked={
						() => value.slotIds.includes(slot.id), (checked: boolean) => toggle(slot.id, checked)
					}
				/>
			{/each}
		</fieldset>
	{/each}

	{#each value.ranges as range, index (range.key)}
		<div class="range" data-testid="free-suggestion">
			<RangeFields
				{range}
				days={dayOptions}
				{timeZone}
				legend={$_('activities.suggestions.item', { values: { number: index + 1 } })}
				onchange={(next) => change({ ...next, locationId: range.locationId })}
				onremove={() => void remove(range.key)}
			/>
			{#if locations.length > 0}
				<div class="location">
					<Select
						labelText={`${$_('activities.suggestions.location')} ${$_('ui.form.optional')}`}
						bind:selected={
							() => range.locationId,
							(next: string | number | undefined) =>
								change({ ...range, locationId: String(next ?? '') })
						}
					>
						<SelectItem value="" text={$_('activities.suggestions.anyLocation')} />
						{#each locations as location (location.id)}
							<SelectItem value={location.id} text={location.name} />
						{/each}
					</Select>
				</div>
			{/if}
		</div>
	{/each}

	<div class="add">
		<ActionButton
			kind="tertiary"
			size="field"
			icon={Add}
			write={false}
			disabled={full}
			onclick={() => void add()}
			testid="add-suggestion"
		>
			{$_('activities.suggestions.add')}
		</ActionButton>
		<p class="hint" role="status">
			{$_('activities.suggestions.count', {
				values: { count: suggestionCount(value), max: MAX_SUGGESTIONS }
			})}
		</p>
	</div>
</div>

<style>
	.suggestions {
		display: grid;
		gap: 1rem;
		min-width: 0;
	}
	.suggestions:focus {
		outline: none;
	}
	h2 {
		margin: 0;
		font-size: 1.125rem;
		font-weight: 600;
	}
	.suggestions :global(.notice) {
		margin: 0;
	}
	.hint {
		margin: 0;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	fieldset {
		min-width: 0;
		margin: 0;
		padding: 0.5rem 1rem 0.75rem;
		border: 1px solid var(--cds-border-subtle, #e0e0e0);
	}
	legend {
		padding-inline: 0.25rem;
		font-size: 0.875rem;
		font-weight: 600;
	}
	fieldset :global(.bx--checkbox-wrapper) {
		margin: 0;
	}
	fieldset :global(.bx--checkbox-label) {
		min-height: 2.75rem;
		padding-block: 0.75rem;
	}
	/* Zone tactile de 44 px : la case descend avec la première ligne du texte. */
	fieldset :global(.bx--checkbox-label::before),
	fieldset :global(.bx--checkbox-label::after) {
		translate: 0 0.625rem;
	}
	.range {
		display: grid;
		gap: 0.75rem;
		padding-block: 0.5rem 1rem;
		border: 1px solid var(--cds-border-subtle, #e0e0e0);
	}
	/* Un seul cadre par horaire, emplacement compris. */
	.range :global(fieldset) {
		border: 0;
		padding-bottom: 0;
	}
	.location {
		padding-inline: 0.75rem;
	}
	.add {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1rem;
		align-items: center;
	}
	.error {
		margin: 0;
		color: var(--cds-text-error, #da1e28);
	}
</style>
