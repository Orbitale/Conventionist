<script lang="ts">
	/** Programme imprimable (FS PROG-11) : un jour ou tous, tous les emplacements ou un seul. */
	import { Select, SelectItem } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { fetchLocations } from '#lib/events/api.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import { setParams } from '#lib/events/navigate.ts';
	import PrintArea from '#lib/events/PrintArea.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import { locationOptions } from '#lib/schedule/columns.ts';
	import { dayLabel, eventDays, timeRange } from '#lib/schedule/days.ts';
	import { accessText, locationName } from '#lib/schedule/slot-text.ts';
	import { fetchSlots } from '#lib/schedule/slots.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { descendantsOf } from '#lib/venues/tree.ts';

	const workspace = useEvent();
	const uid = $props.id();
	const zone = $derived(workspace.event.timezone);
	const lang = $derived($locale ?? DEFAULT_LOCALE);
	const days = $derived(eventDays(workspace.event, zone));
	const day = $derived(page.url.searchParams.get('day') ?? '');
	const root = $derived(page.url.searchParams.get('location') ?? '');

	const query = createQuery(async () => {
		const id = workspace.id;
		const chosen = days.includes(day) ? [day] : days;
		const nodes = fetchLocations(workspace.event.venueId);
		const lists = await Promise.all(
			chosen.map(async (one) => ({
				day: one,
				slots: await fetchSlots(id, one, { state: 'filled' })
			}))
		);
		return { nodes: await nodes, lists };
	});

	const inside = (nodes: Parameters<typeof descendantsOf>[0]) =>
		root ? new Set([root, ...descendantsOf(nodes, root).map(({ id }) => id)]) : undefined;
</script>

<EventPage
	title={$_('schedule.print.title')}
	crumbs={[{ label: $_('schedule.title'), to: '/schedule' }]}
>
	<QueryView {query}>
		{#snippet children({ nodes, lists })}
			{const scope = $derived(inside(nodes))}
			<div class="choices">
				<Select
					id="{uid}-day"
					labelText={$_('schedule.day')}
					bind:selected={
						() => (days.includes(day) ? day : ''),
						(value) => void setParams({ day: String(value) || undefined })
					}
				>
					<SelectItem value="" text={$_('schedule.print.allDays')} />
					{#each days as one (one)}<SelectItem value={one} text={dayLabel(one, lang)} />{/each}
				</Select>
				<Select
					id="{uid}-location"
					labelText={$_('schedule.filter.location')}
					bind:selected={
						() => root, (value) => void setParams({ location: String(value) || undefined })
					}
				>
					<SelectItem value="" text={$_('schedule.filter.allLocations')} />
					{#each locationOptions(nodes) as option (option.value)}
						<SelectItem value={option.value} text={option.label} />
					{/each}
				</Select>
			</div>
			<PrintArea>
				<h2>{workspace.event.name}</h2>
				{#each lists as list (list.day)}
					{const rows = $derived(list.slots.filter((slot) => !scope || scope.has(slot.locationId)))}
					<section class="sheet">
						<h3>{dayLabel(list.day, lang)}</h3>
						{#if rows.length === 0}
							<p>{$_('schedule.print.none')}</p>
						{:else}
							<table>
								<thead>
									<tr>
										<th scope="col">{$_('schedule.print.time')}</th>
										<th scope="col">{$_('schedule.print.activity')}</th>
										<th scope="col">{$_('schedule.form.location')}</th>
										<th scope="col">{$_('schedule.settings.access')}</th>
									</tr>
								</thead>
								<tbody>
									{#each rows as slot (slot.id)}
										{#if slot.session}
											<tr>
												<td>{timeRange(slot, zone, $_('schedule.nextDay'))}</td>
												<td>
													<strong>{slot.session.title}</strong>
													{#if !slot.session.visible}({$_('schedule.slot.hidden')}){/if}
													<br />{slot.session.hosts.join(', ')}
												</td>
												<td>{locationName(nodes, slot.locationId)}</td>
												<td>{accessText(slot.session)}</td>
											</tr>
										{/if}
									{/each}
								</tbody>
							</table>
						{/if}
					</section>
				{/each}
			</PrintArea>
		{/snippet}
	</QueryView>
</EventPage>

<style>
	.choices {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr));
		gap: 1rem;
		max-width: 44rem;
		margin-bottom: 1rem;
	}
	h2 {
		margin-bottom: 0.5rem;
		font-size: 1.5rem;
	}
	h3 {
		margin-block: 1rem 0.5rem;
		font-size: 1.125rem;
		font-weight: 600;
	}
</style>
