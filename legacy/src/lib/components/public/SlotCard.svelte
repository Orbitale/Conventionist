<script lang="ts">
	import StateBadge from '#lib/components/display/StateBadge.svelte';
	import { locale, t } from '#lib/i18n/index.ts';
	import type { PublicEventSummary, PublicTimeSlot } from '#lib/types.ts';
	import { formatTimeRange } from '#lib/utils/format.ts';
	import { paths } from './paths.ts';

	interface Props {
		slot: PublicTimeSlot;
		event: PublicEventSummary;
	}

	let { slot, event }: Props = $props();

	let accepted = $derived(slot.accepted_activity);
	// Q-36: the same range format as the back office.
	let times = $derived(formatTimeRange(slot.starts_at, slot.ends_at, $locale));
</script>

<!-- Port of the slot cards of templates/event/event.html.twig (PUB-004). -->
{#if accepted}
	<section class="activity card border-success mb-3" aria-label="{accepted.activity_name} {times}">
		<div class="card-body">
			<h6 class="activity-title d-flex gap-2 justify-content-between align-items-start">
				<span class="fw-bold">{accepted.activity_name}</span>
				<small class="text-body-secondary text-nowrap">{times}</small>
			</h6>
			<p class="mb-2">
				<StateBadge state={accepted.state} />
				<span class="small text-body-secondary ms-1">
					<i class="fas fa-location-dot" aria-hidden="true"></i>
					{slot.booth_name}
				</span>
			</p>
			{#if accepted.activity_description}
				<p class="card-text mb-2 text-pre-line">{accepted.activity_description}</p>
			{/if}
			{#if accepted.user_registered}
				<small class="text-success">
					<i class="fas fa-check" aria-hidden="true"></i>
					{$t('event.activity.you_are_registered')}
				</small>
			{:else if event.allow_attendee_registration && accepted.can_be_registered_to}
				<div class="text-end">
					<a href={paths.registerToActivity($locale, accepted.id)} class="btn btn-sm btn-link">
						<i class="fas fa-arrow-right" aria-hidden="true"></i>
						{$t('event.activity.register_as_attendee.title')}
					</a>
				</div>
			{/if}
		</div>
	</section>
{:else}
	<section class="activity card mb-3" aria-label="{$t('event.activity.open_slot')} {times}">
		<div class="card-body">
			<h6 class="activity-title d-flex justify-content-end">
				<small class="text-body-secondary text-nowrap">{times}</small>
			</h6>
			<em class="text-body-secondary">{$t('event.activity.open_slot')}</em>
			<span class="small text-body-secondary ms-1">
				<i class="fas fa-location-dot" aria-hidden="true"></i>
				{slot.booth_name}
			</span>
			{#if slot.can_submit_activity}
				<div class="text-end">
					<a href={paths.submitActivityToSlot($locale, slot.id)} class="btn btn-sm btn-link">
						<i class="fas fa-arrow-right" aria-hidden="true"></i>
						{$t('event.activity.register_as_animator')}
					</a>
				</div>
			{/if}
		</div>
	</section>
{/if}
