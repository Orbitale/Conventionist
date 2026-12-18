<script lang="ts">
	/**
	 * Placer une proposition au programme (FS PROP-07, PROP-08) : les créneaux suggérés par l'animateur sont
	 * montrés comme de simples indications, avec leurs conflits ; l'organisation choisit librement un
	 * créneau vide ou en crée un. La frise double la liste sur un écran large.
	 */
	import {
		Checkbox,
		RadioButton,
		RadioButtonGroup,
		Select,
		SelectItem
	} from 'carbon-components-svelte';
	import { tick, untrack } from 'svelte';
	import { MediaQuery } from 'svelte/reactivity';
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { placeProposal } from '#lib/api/generated/endpoints/proposal/proposal.ts';
	import type {
		LocationNodeJsonld,
		ProposalForManagerJsonld,
		ProposalSuggestionViewJsonld
	} from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { eventErrorText } from '#lib/events/errors.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import { network } from '#lib/offline/network.svelte.ts';
	import { columnFor, columnsOf, locationOptions } from '#lib/schedule/columns.ts';
	import ConflictList from '#lib/schedule/ConflictList.svelte';
	import DayPicker from '#lib/schedule/DayPicker.svelte';
	import {
		dayLabel,
		dayOf,
		defaultDay,
		durationMinutes,
		fromWall,
		gridBounds,
		timeRange
	} from '#lib/schedule/days.ts';
	import { conflictingSlots, findConflicts, type SlotConflict } from '#lib/schedule/overlap.ts';
	import ScheduleGrid from '#lib/schedule/ScheduleGrid.svelte';
	import { locationName, slotItem } from '#lib/schedule/slot-text.ts';
	import { fetchSlot, fetchSlots } from '#lib/schedule/slots.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import DateTimeField from '#lib/ui/time/DateTimeField.svelte';
	import { suggestionItems } from './rules.ts';

	let {
		proposal,
		days,
		timeZone,
		locations,
		allowed,
		onplaced
	}: {
		proposal: ProposalForManagerJsonld;
		days: string[];
		timeZone: string;
		locations: LocationNodeJsonld[];
		/** Faux tant que la proposition n'est pas retenue : on peut préparer, pas encore placer. */
		allowed: boolean;
		onplaced: (sessionId: string) => void;
	} = $props();

	const uid = $props.id();
	const base = $derived(`/manage/events/${proposal.eventId}/schedule`);
	const wide = new MediaQuery('(min-width: 66rem)', false);

	let day = $state(
		untrack(() => {
			const first = proposal.suggestions[0];
			const suggested = first ? dayOf(first.startsAt, timeZone) : '';
			return days.includes(suggested) ? suggested : defaultDay(days, new Date(), timeZone);
		})
	);
	let mode = $state<'slot' | 'new'>('slot');
	let slotId = $state<string>();
	let locationId = $state('');
	let startsAt = $state('');
	let endsAt = $state('');
	let exclusive = $state(true);
	let busy = $state(false);
	let failure = $state<string>();
	let refused = $state.raw<SlotConflict[]>();

	const slots = createQuery(() => fetchSlots(proposal.eventId, day));
	const all = $derived(slots.data ?? []);
	const empty = $derived(all.filter((slot) => !slot.session));

	// Arrivée depuis un créneau vide du programme (`?slot=`) : son jour et lui-même sont choisis.
	$effect(() => {
		const asked = untrack(() => page.url.searchParams.get('slot'));
		if (!asked) return;
		void fetchSlot(proposal.eventId, asked).then(
			(slot) => {
				if (slot.session) return;
				day = dayOf(slot.startsAt, timeZone);
				slotId = slot.id;
			},
			() => undefined
		);
	});

	const conflicts = $derived(
		refused ??
			(mode === 'new' && locationId && startsAt && endsAt
				? findConflicts({ locationId, startsAt, endsAt, exclusive }, all, locations)
				: [])
	);
	const daySuggestions = $derived(
		proposal.suggestions.filter((suggestion) => dayOf(suggestion.startsAt, timeZone) === day)
	);
	const ready = $derived(
		mode === 'slot'
			? empty.some((slot) => slot.id === slotId)
			: locationId !== '' && startsAt !== '' && Date.parse(endsAt) > Date.parse(startsAt)
	);

	$effect(() => {
		void [mode, slotId, locationId, startsAt, endsAt, exclusive];
		refused = undefined;
		failure = undefined;
	});

	const describe = (suggestion: ProposalSuggestionViewJsonld) =>
		`${dayLabel(dayOf(suggestion.startsAt, timeZone), $locale ?? DEFAULT_LOCALE, 'short')} ` +
		timeRange(suggestion, timeZone, $_('schedule.nextDay'));

	/** Reprend une suggestion comme point de départ ; rien n'est placé. */
	async function take(suggestion: ProposalSuggestionViewJsonld) {
		day = dayOf(suggestion.startsAt, timeZone);
		if (suggestion.timeSlotId && !suggestion.conflict) {
			mode = 'slot';
			slotId = suggestion.timeSlotId;
		} else {
			mode = 'new';
			locationId = suggestion.locationId ?? '';
			startsAt = suggestion.startsAt;
			endsAt = suggestion.endsAt;
		}
		await tick();
		document.getElementById(`${uid}-choice`)?.focus();
	}

	function useRange(range: { locationId: string; start: string; end: string }) {
		mode = 'new';
		locationId = range.locationId;
		startsAt = fromWall(range.start, timeZone) ?? '';
		endsAt = fromWall(range.end, timeZone) ?? '';
	}

	function changeMode(value: 'slot' | 'new') {
		mode = value;
		if (value === 'new' && startsAt === '') {
			startsAt = fromWall(`${day}T10:00`, timeZone) ?? '';
			const minutes = proposal.usualDurationMinutes ?? 120;
			endsAt = new Date(Date.parse(startsAt) + minutes * 60_000).toISOString();
		}
	}

	async function place() {
		busy = true;
		failure = undefined;
		refused = undefined;
		try {
			const session = await api(
				placeProposal(proposal.id, {
					version: proposal.version,
					...(mode === 'slot'
						? { timeSlotId: slotId ?? null }
						: { newSlot: { locationId, startsAt, endsAt, exclusive } })
				})
			);
			onplaced(session.id);
		} catch (error) {
			failure = eventErrorText(error);
			refused = conflictingSlots(error);
			const kept = refused;
			await slots.reload();
			refused = kept;
		} finally {
			busy = false;
		}
	}

	const columns = $derived(columnsOf(locations, all));
	const items = $derived([
		...all.map((slot) => ({
			...slotItem(slot, false),
			...(slot.id === slotId && mode === 'slot' ? { title: $_('proposals.place.chosen') } : {})
		})),
		...suggestionItems(daySuggestions, {
			free: $_('proposals.place.suggested'),
			conflict: $_('proposals.place.suggestedConflict')
		})
	]);
</script>

<div class="place">
	<section aria-labelledby="{uid}-suggestions" data-testid="proposal-suggestions">
		<h3 id="{uid}-suggestions">{$_('proposals.place.suggestions')}</h3>
		{#if proposal.suggestions.length === 0}
			<p class="hint">{$_('proposals.place.noSuggestion')}</p>
		{:else}
			<p class="hint">{$_('proposals.place.suggestionsHelp')}</p>
			<ul>
				{#each proposal.suggestions as suggestion, index (index)}
					<li data-testid="suggestion" data-conflict={suggestion.conflict === true}>
						<div>
							<span class="slot">{describe(suggestion)}</span>
							<span class="hint">
								{suggestion.locationFullName ?? $_('proposals.place.noLocation')}
							</span>
							<span class={{ conflict: suggestion.conflict === true }}>
								{$_(
									suggestion.conflict
										? 'proposals.place.conflict'
										: suggestion.locationId
											? 'proposals.place.free'
											: 'proposals.place.toLocate'
								)}
							</span>
						</div>
						<ActionButton
							kind="tertiary"
							size="small"
							write={false}
							onclick={() => void take(suggestion)}
							testid="suggestion-use"
						>
							{$_('proposals.place.use')}<span class="bx--visually-hidden">
								&nbsp;: {describe(suggestion)}
							</span>
						</ActionButton>
					</li>
				{/each}
			</ul>
		{/if}
	</section>

	<section aria-labelledby="{uid}-choice" data-testid="proposal-choice">
		<h3 id="{uid}-choice" tabindex="-1">{$_('proposals.place.choice')}</h3>
		<DayPicker
			{days}
			value={day}
			onchange={(next) => {
				day = next;
				slotId = undefined;
			}}
		/>
		<RadioButtonGroup
			legendText={$_('proposals.place.where')}
			bind:selected={() => mode, (value) => changeMode(value as 'slot' | 'new')}
		>
			<RadioButton value="slot" labelText={$_('proposals.place.modeSlot')} />
			<RadioButton value="new" labelText={$_('proposals.place.modeNew')} />
		</RadioButtonGroup>

		{#if mode === 'slot'}
			<QueryView
				query={slots}
				isEmpty={() => empty.length === 0}
				emptyTitle={$_('proposals.place.noEmptySlot')}
				emptyText={$_('proposals.place.noEmptySlotText')}
			>
				<RadioButtonGroup
					legendText={$_('schedule.moveSession.choose')}
					orientation="vertical"
					bind:selected={() => slotId, (value) => (slotId = value as string)}
				>
					{#each empty as slot (slot.id)}
						<RadioButton
							value={slot.id}
							labelText={`${timeRange(slot, timeZone, $_('schedule.nextDay'))} — ${locationName(locations, slot.locationId)}`}
						/>
					{/each}
				</RadioButtonGroup>
			</QueryView>
		{:else}
			<div class="new">
				<Select
					id="{uid}-location"
					labelText={$_('schedule.form.location')}
					bind:selected={() => locationId, (value) => (locationId = String(value))}
				>
					<SelectItem value="" text={$_('schedule.form.chooseLocation')} />
					{#each locationOptions(locations) as option (option.value)}
						<SelectItem value={option.value} text={option.label} />
					{/each}
				</Select>
				<div class="period">
					<DateTimeField
						label={$_('events.form.startsAt')}
						{timeZone}
						required
						bind:value={startsAt}
					/>
					<DateTimeField label={$_('events.form.endsAt')} {timeZone} required bind:value={endsAt} />
				</div>
				<Checkbox labelText={$_('schedule.form.exclusive')} bind:checked={exclusive} />
			</div>
		{/if}

		{#if failure}<p class="failure" role="alert" data-testid="place-error">{failure}</p>{/if}
		{#if conflicts.length > 0}
			<ConflictList
				slots={conflicts}
				{locations}
				{timeZone}
				known={all}
				title={$_(refused ? 'schedule.conflict.refused' : 'schedule.conflict.expected')}
				scheduleBase={base}
			/>
		{/if}
		<ActionButton
			onclick={() => void place()}
			disabled={!ready || !allowed}
			loading={busy}
			testid="proposal-place"
		>
			{$_('proposals.place.submit')}
		</ActionButton>
		{#if !allowed}<p data-testid="place-locked">{$_('proposals.place.shortlistFirst')}</p>{/if}
		{#if mode === 'new' && startsAt && Date.parse(endsAt) > Date.parse(startsAt)}
			<p class="hint">
				{$_('proposals.place.duration', {
					values: { minutes: durationMinutes({ startsAt, endsAt }) }
				})}
			</p>
		{/if}
	</section>
</div>

{#if wide.current && slots.data}
	<div class="overview">
		<h3>{dayLabel(day, $locale ?? DEFAULT_LOCALE)}</h3>
		<p class="hint">{$_('proposals.place.gridHelp')}</p>
		<ScheduleGrid
			{day}
			{timeZone}
			{columns}
			{items}
			bounds={gridBounds([...all, ...daySuggestions], timeZone, day)}
			label={$_('schedule.grid.label', {
				values: { day: dayLabel(day, $locale ?? DEFAULT_LOCALE) }
			})}
			editable={network.online}
			columnOf={(item) => columnFor(locations, columns, item.locationId)}
			onselect={useRange}
			onopen={(item) => {
				const suggestion = /^suggestion-(\d+)$/.exec(item.id)?.[1];
				if (suggestion) {
					const picked = daySuggestions[Number(suggestion)];
					if (picked) void take(picked);
				} else if (item.tone === 'empty') {
					mode = 'slot';
					slotId = item.id;
				}
			}}
		/>
	</div>
{/if}

<style>
	.place {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(min(100%, 24rem), 1fr));
		gap: 2rem;
		align-items: start;
	}
	section {
		display: flex;
		flex-direction: column;
		gap: 1rem;
		align-items: flex-start;
		min-width: 0;
	}
	h3 {
		font-size: 1rem;
		font-weight: 600;
	}
	h3:focus {
		outline: none;
	}
	.hint {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	ul {
		width: 100%;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1rem;
		align-items: center;
		justify-content: space-between;
		margin-bottom: 0.5rem;
		padding: 0.75rem 1rem;
		border: 1px dashed var(--cds-tag-color-teal, #005d5d);
	}
	li[data-conflict='true'] {
		border-color: var(--cds-tag-color-red, #a2191f);
	}
	li > div {
		display: flex;
		flex-direction: column;
		min-width: 0;
		overflow-wrap: anywhere;
	}
	.slot {
		font-weight: 600;
	}
	.conflict,
	.failure {
		color: var(--cds-text-error, #da1e28);
	}
	.new {
		display: flex;
		flex-direction: column;
		gap: 1rem;
		width: 100%;
	}
	.period {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr));
		gap: 1rem;
	}
	.overview {
		margin-top: 2rem;
	}
</style>
