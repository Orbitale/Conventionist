<script lang="ts">
	/**
	 * Programme d'un évènement (FS PROG-01, PROG-14) : un jour à la fois, en frise (emplacements en
	 * colonnes) ou en liste équivalente. L'état de la page (jour, vue, filtre) est dans l'URL ; sans
	 * choix explicite, la liste s'affiche sur un écran étroit.
	 */
	import { Select, SelectItem, Toggle } from 'carbon-components-svelte';
	import Add from 'carbon-icons-svelte/lib/Add.svelte';
	import { MediaQuery } from 'svelte/reactivity';
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { exportEventSchedule } from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import type { TimeSlotForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { saveFile } from '#lib/api/files.ts';
	import { fetchLocations } from '#lib/events/api.ts';
	import { notifyEventError } from '#lib/events/errors.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import { navigate, setParams } from '#lib/events/navigate.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import { network } from '#lib/offline/network.svelte.ts';
	import { columnFor, columnsOf, locationOptions } from '#lib/schedule/columns.ts';
	import DayPicker from '#lib/schedule/DayPicker.svelte';
	import { dayLabel, defaultDay, eventDays, gridBounds, movedPeriod } from '#lib/schedule/days.ts';
	import MoveSlotModal from '#lib/schedule/MoveSlotModal.svelte';
	import ScheduleGrid, { type GridMove } from '#lib/schedule/ScheduleGrid.svelte';
	import ScheduleList from '#lib/schedule/ScheduleList.svelte';
	import { slotItem } from '#lib/schedule/slot-text.ts';
	import { fetchSlots } from '#lib/schedule/slots.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { notifyError, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { descendantsOf } from '#lib/venues/tree.ts';

	const workspace = useEvent();
	const uid = $props.id();
	const base = $derived(`/manage/events/${workspace.id}/schedule`);
	const zone = $derived(workspace.event.timezone);
	const editable = $derived(!workspace.readonly && network.online);

	const days = $derived(eventDays(workspace.event, zone));
	const params = $derived(page.url.searchParams);
	const day = $derived.by(() => {
		const asked = params.get('day');
		return asked && days.includes(asked) ? asked : defaultDay(days, new Date(), zone);
	});
	const wide = new MediaQuery('(min-width: 42rem)', true);
	const view = $derived.by((): 'grid' | 'list' => {
		const asked = params.get('view');
		return asked === 'grid' || asked === 'list' ? asked : wide.current ? 'grid' : 'list';
	});
	const stateFilter = $derived.by((): 'empty' | 'filled' | undefined => {
		const asked = params.get('state');
		return asked === 'empty' || asked === 'filled' ? asked : undefined;
	});
	const groupMode = $derived(params.get('group') === 'location' ? 'location' : 'time');

	const locations = createQuery(() => fetchLocations(workspace.event.venueId));
	const slots = createQuery(() => fetchSlots(workspace.id, day));

	const nodes = $derived(locations.data ?? []);
	const root = $derived(
		nodes.some(({ id }) => id === params.get('location')) ? params.get('location')! : undefined
	);
	let usedOnly = $state(false);
	let collapsed = $state.raw<ReadonlySet<string>>(new Set());

	const visible = $derived.by(() => {
		const scope = root
			? new Set([root, ...descendantsOf(nodes, root).map(({ id }) => id)])
			: undefined;
		return (slots.data ?? []).filter(
			(slot) =>
				(!scope || scope.has(slot.locationId)) &&
				(!stateFilter || (stateFilter === 'filled') === Boolean(slot.session))
		);
	});
	const columns = $derived(columnsOf(nodes, visible, { collapsed, root, usedOnly }));
	const listColumns = $derived(columnsOf(nodes, visible, { root }));
	const items = $derived(visible.map((slot) => slotItem(slot, editable)));
	/** Un parent « occupe tout l'emplacement » : ses sous-emplacements sont hachurés. */
	const backgrounds = $derived(
		(slots.data ?? [])
			.filter((slot) => slot.exclusive)
			.flatMap((slot) => {
				const inside = new Set(descendantsOf(nodes, slot.locationId).map(({ id }) => id));
				return columns
					.filter((column) => inside.has(column.id))
					.map((column) => ({ ...slot, columnId: column.id }));
			})
	);
	const bounds = $derived(gridBounds(visible, zone, day));

	let move = $state.raw<{
		slot: TimeSlotForManagerJsonld;
		target: { locationId: string; startsAt: string; endsAt: string };
	}>();

	function onmove({ item, locationId, start, end }: GridMove) {
		const slot = slots.data?.find(({ id }) => id === item.id);
		if (!slot) return;
		const period = movedPeriod(slot, start, end, zone);
		if (!period) {
			notifyError($_('ui.datetime.nonexistent', { values: { timeZone: zone } }));
			return;
		}
		move = { slot, target: { locationId, ...period } };
	}

	function newSlot(range?: { locationId: string; start: string; end: string }) {
		// eslint-disable-next-line svelte/prefer-svelte-reactivity -- construction d'une URL
		const query = new URLSearchParams({ day });
		if (range) {
			query.set('location', range.locationId);
			query.set('start', range.start);
			query.set('end', range.end);
		} else if (root) query.set('location', root);
		void navigate(`${base}/slots/new?${query}`);
	}

	function open(id: string) {
		const slot = slots.data?.find((candidate) => candidate.id === id);
		if (!slot) return;
		void navigate(
			slot.session ? `${base}/sessions/${slot.session.id}` : `${base}/slots/${slot.id}?day=${day}`
		);
	}

	function toggleColumn(id: string) {
		// eslint-disable-next-line svelte/prefer-svelte-reactivity -- remplacé en entier (`$state.raw`)
		const next = new Set(collapsed);
		if (!next.delete(id)) next.add(id);
		collapsed = next;
	}

	let exporting = $state(false);
	async function download() {
		exporting = true;
		try {
			const file = await api(exportEventSchedule(workspace.id, root ? { locationId: root } : {}));
			await saveFile(file as unknown as Blob, `${workspace.event.slug}-programme.csv`);
		} catch (error) {
			notifyEventError(error);
		} finally {
			exporting = false;
		}
	}

	const VIEWS = ['grid', 'list'] as const;
</script>

<EventPage title={$_('schedule.title')} section="schedule" fullWidth>
	{#snippet actions()}
		{#if !workspace.readonly}
			<ActionButton icon={Add} onclick={() => newSlot()} testid="slot-new">
				{$_('schedule.actions.newSlot')}
			</ActionButton>
			<ActionButton
				kind="tertiary"
				onclick={() => void navigate(`${base}/series?day=${day}`)}
				testid="slot-series"
			>
				{$_('schedule.actions.series')}
			</ActionButton>
		{/if}
		<ActionButton
			kind="ghost"
			loading={exporting}
			disabled={!network.online}
			write={false}
			onclick={() => void download()}
			testid="schedule-export"
		>
			{$_('schedule.actions.export')}
		</ActionButton>
		<ActionButton
			kind="ghost"
			write={false}
			onclick={() => void navigate(`${base}/print?day=${day}${root ? `&location=${root}` : ''}`)}
			testid="schedule-print"
		>
			{$_('schedule.actions.print')}
		</ActionButton>
	{/snippet}

	<div class="toolbar">
		<DayPicker {days} value={day} onchange={(next) => void setParams({ day: next })} />
		<div class="views" role="group" aria-label={$_('schedule.view.label')}>
			{#each VIEWS as mode (mode)}
				<button
					type="button"
					aria-pressed={view === mode}
					onclick={() => void setParams({ view: mode })}
					data-testid="view-{mode}"
				>
					{$_(`schedule.view.${mode}`)}
				</button>
			{/each}
		</div>
	</div>

	<div class="filters">
		<div class="location">
			<Select
				id="{uid}-location"
				size="sm"
				labelText={$_('schedule.filter.location')}
				bind:selected={
					() => root ?? '', (value) => void setParams({ location: String(value) || undefined })
				}
			>
				<SelectItem value="" text={$_('schedule.filter.allLocations')} />
				{#each locationOptions(nodes) as option (option.value)}
					<SelectItem value={option.value} text={option.label} />
				{/each}
			</Select>
		</div>
		<div class="state">
			<Select
				id="{uid}-state"
				size="sm"
				labelText={$_('schedule.filter.state')}
				bind:selected={
					() => stateFilter ?? '', (value) => void setParams({ state: String(value) || undefined })
				}
			>
				<SelectItem value="" text={$_('schedule.filter.allSlots')} />
				<SelectItem value="empty" text={$_('schedule.filter.empty')} />
				<SelectItem value="filled" text={$_('schedule.filter.filled')} />
			</Select>
		</div>
		{#if view === 'grid'}
			<Toggle
				size="sm"
				labelText={$_('schedule.filter.usedOnly')}
				labelA={$_('schedule.filter.off')}
				labelB={$_('schedule.filter.on')}
				bind:toggled={usedOnly}
			/>
		{:else}
			<Toggle
				size="sm"
				labelText={$_('schedule.filter.byLocation')}
				labelA={$_('schedule.filter.off')}
				labelB={$_('schedule.filter.on')}
				bind:toggled={
					() => groupMode === 'location',
					(value) => {
						if (value !== (groupMode === 'location')) {
							void setParams({ group: value ? 'location' : undefined });
						}
					}
				}
			/>
		{/if}
	</div>

	<h2 aria-live="polite" data-testid="schedule-day">
		{dayLabel(day, $locale ?? DEFAULT_LOCALE)}
		{#if slots.data}
			<span class="count">
				{$_('schedule.count', { values: { count: visible.length } })}
			</span>
		{/if}
	</h2>

	<QueryView
		query={locations}
		isEmpty={(list) => list.length === 0}
		emptyTitle={$_('schedule.noLocationTitle')}
		emptyText={$_('schedule.noLocationText')}
	>
		<QueryView
			query={slots}
			isEmpty={() => visible.length === 0 && (view === 'list' || !editable)}
			emptyTitle={$_(stateFilter ? 'schedule.empty.noneEmpty' : 'schedule.empty.title')}
			emptyText={editable ? $_('schedule.empty.text') : undefined}
		>
			{#if view === 'grid'}
				<p class="hint">
					{$_(editable ? 'schedule.grid.help' : 'schedule.grid.helpReadonly')}
				</p>
				<ScheduleGrid
					{day}
					timeZone={zone}
					{columns}
					{items}
					{backgrounds}
					{bounds}
					{editable}
					label={$_('schedule.grid.label', {
						values: { day: dayLabel(day, $locale ?? DEFAULT_LOCALE) }
					})}
					columnOf={(item) => columnFor(nodes, columns, item.locationId)}
					ontoggle={toggleColumn}
					onselect={newSlot}
					onopen={(item) => open(item.id)}
					{onmove}
				/>
			{:else}
				<ScheduleList
					slots={visible}
					columns={listColumns}
					locations={nodes}
					timeZone={zone}
					{day}
					{base}
					{groupMode}
					readonly={workspace.readonly}
				/>
			{/if}
		</QueryView>
	</QueryView>
</EventPage>

{#if move}
	<MoveSlotModal
		slot={move.slot}
		target={move.target}
		locations={nodes}
		known={slots.data ?? []}
		timeZone={zone}
		scheduleBase={base}
		onclose={() => (move = undefined)}
		onmoved={() => {
			notifySuccess($_('schedule.move.done'));
			void slots.reload();
		}}
	/>
{/if}

<style>
	.toolbar,
	.filters {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem 2rem;
		align-items: flex-start;
		margin-bottom: 1rem;
	}
	.toolbar {
		justify-content: space-between;
	}
	.location {
		flex: 0 1 18rem;
		min-width: min(100%, 14rem);
	}
	.filters :global(.bx--form-item) {
		flex: none;
	}
	.state {
		flex: 0 1 11rem;
	}
	.location :global(.bx--form-item),
	.state :global(.bx--form-item) {
		width: 100%;
	}
	.views {
		display: flex;
	}
	.views button {
		min-height: 2.5rem;
		margin-right: -1px;
		padding: 0 1rem;
		border: 1px solid var(--cds-border-strong, #8d8d8d);
		background: none;
		color: var(--cds-text-primary, #161616);
		font: inherit;
		font-size: 0.875rem;
		cursor: pointer;
	}
	.views button[aria-pressed='true'] {
		background: var(--cds-background-inverse, #393939);
		color: var(--cds-text-inverse, #fff);
	}
	.views button:focus-visible {
		position: relative;
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: 1px;
	}
	h2 {
		margin-block: 0.5rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.count,
	.hint {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
		font-weight: 400;
	}
	.count {
		margin-left: 0.5rem;
	}
	.hint {
		margin-bottom: 0.5rem;
	}
</style>
