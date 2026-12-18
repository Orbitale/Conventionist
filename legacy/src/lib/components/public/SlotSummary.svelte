<script lang="ts">
	import { locale, t } from '#lib/i18n/index.ts';
	import type { PublicTimeSlot } from '#lib/types.ts';
	import { formatDateTime } from '#lib/utils/format.ts';

	interface Props {
		eventName: string;
		activityName?: string;
		slot: PublicTimeSlot;
	}

	let { eventName, activityName, slot }: Props = $props();
</script>

<!-- Summary table of the PUB-006 / PUB-007 pages. -->
<table class="table table-bordered">
	<caption class="visually-hidden">{$t('public.summary')}</caption>
	<tbody>
		<tr>
			<th scope="row" class="w-50 text-end">
				{$t('event.activity.register_as_attendee.event_name')}
			</th>
			<td>{eventName}</td>
		</tr>
		{#if activityName}
			<tr>
				<th scope="row" class="text-end">
					{$t('event.activity.register_as_attendee.activity_name')}
				</th>
				<td>{activityName}</td>
			</tr>
		{/if}
		<tr>
			<th scope="row" class="text-end">{$t('labels.floor')}</th>
			<td>{slot.floor_name}</td>
		</tr>
		<tr>
			<th scope="row" class="text-end">{$t('labels.room')}</th>
			<td>{slot.room_name}</td>
		</tr>
		<tr>
			<th scope="row" class="text-end">{$t('labels.booth')}</th>
			<td>{slot.booth_name}</td>
		</tr>
		<tr>
			<th scope="row" class="text-end">{$t('labels.starts_at')}</th>
			<td>{formatDateTime(slot.starts_at, $locale)}</td>
		</tr>
		<tr>
			<th scope="row" class="text-end">{$t('labels.ends_at')}</th>
			<td>{formatDateTime(slot.ends_at, $locale)}</td>
		</tr>
	</tbody>
</table>
