<script lang="ts">
	import type { LayoutField } from '#lib/admin/fields.ts';
	import type { BoothNode, FloorNode, RoomNode } from '#lib/admin/layout.ts';
	import { adminUrls } from '#lib/admin/paths.ts';
	import EquipmentList from '#lib/components/display/EquipmentList.svelte';
	import { t } from '#lib/i18n/index.ts';

	let { field, value }: { field: LayoutField; value: unknown } = $props();

	// Venue / floor / room detail: the nested layout, each item a link to its page (ADM-004).
	let nodes = $derived(Array.isArray(value) ? value : []);
</script>

{#snippet boothList(booths: BoothNode[])}
	<ul class="list-unstyled ms-4 mb-0">
		{#each booths as booth (booth.key)}
			<li class="d-flex flex-wrap gap-2 align-items-baseline">
				{#if booth.id}
					<a href={$adminUrls.view('booths', booth.id)}>
						<i class="fas fa-person-booth" aria-hidden="true"></i>
						{booth.name}
					</a>
				{/if}
				{#if booth.max_number_of_participants !== null}
					<span class="small text-body-secondary">({booth.max_number_of_participants})</span>
				{/if}
				{#if Object.keys(booth.available_equipment).length}
					<span class="small"><EquipmentList equipment={booth.available_equipment} /></span>
				{/if}
			</li>
		{/each}
	</ul>
{/snippet}

{#snippet roomList(rooms: RoomNode[])}
	<ul class="list-unstyled ms-4 mb-0">
		{#each rooms as room (room.key)}
			<li class="mt-1">
				{#if room.id}
					<a href={$adminUrls.view('rooms', room.id)}>
						<i class="fas fa-person-shelter" aria-hidden="true"></i>
						{room.name}
					</a>
				{/if}
				{@render boothList(room.booths)}
			</li>
		{/each}
	</ul>
{/snippet}

{#if nodes.length === 0}
	<span class="text-body-secondary">{$t('common.none')}</span>
{:else if field.options.level === 'floors'}
	<ul class="list-unstyled mb-0">
		{#each nodes as FloorNode[] as floor (floor.key)}
			<li class="mb-3">
				{#if floor.id}
					<a class="fw-semibold" href={$adminUrls.view('floors', floor.id)}>
						<i class="fas fa-layer-group" aria-hidden="true"></i>
						{floor.name}
					</a>
				{/if}
				{@render roomList(floor.rooms)}
			</li>
		{/each}
	</ul>
{:else if field.options.level === 'rooms'}
	{@render roomList(nodes as RoomNode[])}
{:else}
	{@render boothList(nodes as BoothNode[])}
{/if}
