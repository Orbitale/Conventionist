<script lang="ts">
	import { t } from '#lib/i18n/index.ts';
	import type { PublicEventSummary, PublicEventView } from '#lib/types.ts';
	import SlotCard from './SlotCard.svelte';

	interface Props {
		day: PublicEventView['days'][number];
		event: PublicEventSummary;
	}

	let { day, event }: Props = $props();
</script>

<!-- Content of one day of templates/event/event.html.twig (PUB-004): floors → rooms → slots. The
     same component fills a day tab (small screens) and a day column (from `lg`). -->
{#if day.floors.length === 0}
	<p class="text-center text-body-secondary">{$t('event.no_schedule')}</p>
{/if}
<div class="row g-4">
	{#each day.floors as floor (floor.id)}
		<div class="col-12 col-xl">
			<h4 class="text-center">{floor.name}</h4>
			<div class="row g-3">
				{#each floor.rooms as room (room.id)}
					<div class="col-12 col-md col-lg-12 col-xxl">
						<h5 class="text-center">{room.name}</h5>
						{#each room.time_slots as slot (slot.id)}
							<SlotCard {slot} {event} />
						{/each}
					</div>
				{/each}
			</div>
		</div>
	{/each}
</div>
