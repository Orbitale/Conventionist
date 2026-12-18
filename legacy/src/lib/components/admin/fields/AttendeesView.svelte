<script lang="ts">
	import { t } from '#lib/i18n/index.ts';
	import type { Attendee } from '#lib/types.ts';

	let { value }: { value: unknown } = $props();

	// Read-only attendee list (OQ-009, D-3: admins and owners of the event); `null` = not allowed.
	let attendees = $derived(Array.isArray(value) ? (value as Attendee[]) : null);
	let total = $derived((attendees ?? []).reduce((sum, a) => sum + a.number_of_attendees, 0));
</script>

{#if attendees === null}
	<span class="text-body-secondary">—</span>
{:else if attendees.length === 0}
	<span class="text-body-secondary">{$t('common.none')}</span>
{:else}
	<div class="table-responsive">
		<table class="table table-sm mb-0">
			<caption class="visually-hidden">{$t('labels.attendees')}</caption>
			<thead>
				<tr>
					<th scope="col">{$t('labels.name')}</th>
					<th scope="col" class="text-end">{$t('labels.number_of_attendees')}</th>
					<th scope="col">{$t('labels.registered_by')}</th>
				</tr>
			</thead>
			<tbody>
				{#each attendees as attendee (attendee.id)}
					<tr>
						<td>{attendee.name}</td>
						<td class="text-end">{attendee.number_of_attendees}</td>
						<td>{attendee.registered_by_username}</td>
					</tr>
				{/each}
			</tbody>
			<tfoot>
				<tr>
					<th scope="row">{$t('labels.total')}</th>
					<td class="text-end fw-semibold">{total}</td>
					<td></td>
				</tr>
			</tfoot>
		</table>
	</div>
{/if}
