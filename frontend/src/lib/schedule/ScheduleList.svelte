<script lang="ts">
	/**
	 * Vue liste d'un jour (FS PROG-01) : l'équivalent COMPLET de la frise, par de vrais liens et
	 * titres. Chronologique, ou regroupée par emplacement comme les colonnes de la
	 * frise.
	 */
	import { Tag } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import type { TimeSlotForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import type { LocationLike } from '#lib/venues/tree.ts';
	import type { Column } from './columns.ts';
	import { groupBy, timeOf, timeRange } from './days.ts';
	import { accessText, locationName } from './slot-text.ts';

	let {
		slots,
		columns,
		locations,
		timeZone,
		day,
		base,
		groupMode = 'time',
		readonly = false
	}: {
		slots: TimeSlotForManagerJsonld[];
		columns: Column[];
		locations: readonly LocationLike[];
		timeZone: string;
		day: string;
		/** `/manage/events/{id}/schedule` */
		base: string;
		groupMode?: 'location' | 'time';
		readonly?: boolean;
	} = $props();

	const groups = $derived.by(() => {
		if (groupMode === 'time') {
			return groupBy(slots, (slot) => timeOf(slot.startsAt, timeZone)).map(([time, list]) => ({
				key: `t-${time}`,
				title: time,
				locationId: undefined as string | undefined,
				slots: list
			}));
		}
		return columns.flatMap((column) => {
			const list = slots.filter((slot) => slot.locationId === column.id);
			return list.length === 0
				? []
				: [{ key: column.id, title: column.fullName, locationId: column.id, slots: list }];
		});
	});

	const href = (slot: TimeSlotForManagerJsonld) => `${base}/slots/${slot.id}?day=${day}`;
</script>

<div class="schedule-list" data-testid="schedule-list">
	{#each groups as group (group.key)}
		<section aria-labelledby="group-{group.key}">
			<div class="group-head">
				<h3 id="group-{group.key}">{group.title}</h3>
				{#if group.locationId && !readonly}
					<AppLink to={`${base}/slots/new?day=${day}&location=${group.locationId}`}>
						{$_('schedule.list.add')}<span class="bx--visually-hidden">&nbsp;: {group.title}</span>
					</AppLink>
				{/if}
			</div>
			<ul>
				{#each group.slots as slot (slot.id)}
					<li data-testid="slot-row" data-slot={slot.id} class={{ empty: !slot.session }}>
						<span class="time">{timeRange(slot, timeZone, $_('schedule.nextDay'))}</span>
						<div class="what">
							<AppLink to={slot.session ? `${base}/sessions/${slot.session.id}` : href(slot)}>
								{slot.session?.title ?? $_('schedule.slot.emptyPlace')}<span
									class="bx--visually-hidden"
								>
									, {timeRange(slot, timeZone, $_('schedule.nextDay'))},
									{locationName(locations, slot.locationId)}
								</span>
							</AppLink>
							{#if groupMode === 'time'}
								<span class="meta">{locationName(locations, slot.locationId)}</span>
							{/if}
							{#if slot.session}
								{#if slot.session.hosts.length > 0}
									<span class="meta">{slot.session.hosts.join(', ')}</span>
								{/if}
								<span class="meta">{accessText(slot.session)}</span>
							{/if}
							{#if slot.otherEventOverlaps.length > 0}
								<span class="meta warn">{$_('schedule.slot.otherEvent')}</span>
							{/if}
							<span class="tags">
								{#if slot.session && !slot.session.visible}
									<Tag size="sm" type="purple">{$_('schedule.slot.hidden')}</Tag>
								{/if}
								{#if slot.proposable && !slot.session}
									<Tag size="sm" type="teal">{$_('schedule.slot.proposable')}</Tag>
								{/if}
								{#if !slot.exclusive}
									<Tag size="sm" type="gray">{$_('schedule.slot.shared')}</Tag>
								{/if}
							</span>
						</div>
						{#if slot.session}
							<AppLink to={href(slot)} class="edit">
								{$_('schedule.list.editSlot')}<span class="bx--visually-hidden">
									&nbsp;: {slot.session.title}, {timeRange(slot, timeZone, $_('schedule.nextDay'))}
								</span>
							</AppLink>
						{/if}
					</li>
				{/each}
			</ul>
		</section>
	{/each}
</div>

<style>
	section {
		margin-bottom: 1.5rem;
	}
	.group-head {
		display: flex;
		flex-wrap: wrap;
		gap: 0 1rem;
		align-items: center;
		justify-content: space-between;
		padding-block: 0.25rem;
		border-bottom: 1px solid var(--cds-border-strong, #8d8d8d);
	}
	h3 {
		font-size: 1rem;
		font-weight: 600;
		overflow-wrap: anywhere;
	}
	.group-head :global(a),
	li :global(a) {
		display: inline-flex;
		align-items: center;
		min-height: 1.75rem;
	}
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: grid;
		grid-template-columns: 7.5rem minmax(0, 1fr) auto;
		gap: 0 1rem;
		align-items: start;
		padding: 0.5rem 0;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.time {
		padding-top: 0.25rem;
		font-variant-numeric: tabular-nums;
	}
	.what {
		display: flex;
		flex-direction: column;
		align-items: flex-start;
		min-width: 0;
		overflow-wrap: anywhere;
	}
	li:not(.empty) .what > :global(a) {
		font-weight: 600;
	}
	.meta {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.warn {
		color: var(--cds-text-primary, #161616);
	}
	.tags :global(.bx--tag:first-child) {
		margin-left: 0;
	}
	@media (max-width: 41.98rem) {
		li {
			grid-template-columns: minmax(0, 1fr);
		}
		.time {
			grid-column: 1 / -1;
			padding-top: 0;
			font-weight: 600;
		}
	}
</style>
