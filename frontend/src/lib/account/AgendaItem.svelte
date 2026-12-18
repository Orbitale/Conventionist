<script lang="ts">
	/** Une ligne du programme personnel : l'heure d'abord, puis quoi, où, et à quel titre. */
	import { _ } from 'svelte-i18n';
	import { zoneCity } from '#lib/site/format.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { deviceTimeZone, offsetMinutes } from '#lib/ui/time/event-time.ts';
	import { isActive } from './agenda.ts';
	import StatusTag, { type Tone } from './StatusTag.svelte';
	import type { ScheduleItem } from './types.ts';
	import { hasStarted, hours, wallTime } from './when.ts';

	let {
		item,
		to,
		conflicts,
		now
	}: { item: ScheduleItem; to: string; conflicts: readonly ScheduleItem[]; now: Date } = $props();

	const KINDS: Record<string, Tone> = {
		registration: 'info',
		hosting: 'attention',
		volunteering: 'success'
	};
	/** Un programme réunit des évènements de plusieurs fuseaux : on nomme celui qui n'est pas d'ici. */
	const elsewhere = $derived(
		offsetMinutes(new Date(item.startsAt), item.timezone) !==
			offsetMinutes(new Date(item.startsAt), deviceTimeZone())
	);
	const cancelled = $derived(!isActive(item));
</script>

<article
	class={{ conflict: conflicts.length > 0, cancelled }}
	data-testid="agenda-item"
	data-kind={item.kind}
>
	<p class="time">
		<strong>{wallTime(item.startsAt)}</strong>
		<span>{wallTime(item.endsAt)}</span>
	</p>
	<div class="what">
		<h4><AppLink {to} class="bx--link">{item.title}</AppLink></h4>
		<p>{[item.locationFullName, item.eventName].filter(Boolean).join(' · ')}</p>
		{#if elsewhere}
			<p data-testid="agenda-zone">
				{$_('account.home.zone', { values: { city: zoneCity(item.timezone) } })}
			</p>
		{/if}
		<div class="tags">
			<StatusTag
				tone={KINDS[item.kind] ?? 'neutral'}
				label={$_(`account.home.kind.${item.kind}`)}
			/>
			{#if cancelled}
				<StatusTag tone="error" label={$_('account.home.cancelled')} />
			{:else if hasStarted(item, now)}
				<StatusTag tone="success" label={$_('account.home.now')} />
			{/if}
		</div>
		{#each conflicts as other (`${other.kind}-${other.id}`)}
			<p class="overlap" data-testid="agenda-conflict">
				{$_('account.home.overlap', { values: { title: other.title, hours: hours(other) } })}
			</p>
		{/each}
	</div>
</article>

<style>
	article {
		display: grid;
		grid-template-columns: 3.75rem minmax(0, 1fr);
		gap: 0.75rem;
		padding: 0.875rem 1rem;
		border-inline-start: 4px solid transparent;
		background: var(--cds-layer, #f4f4f4);
	}
	.conflict {
		border-color: var(--cds-support-warning, #f1c21b);
	}
	.time {
		display: flex;
		flex-direction: column;
		margin: 0;
		font-variant-numeric: tabular-nums;
	}
	.time strong {
		font-size: 1.125rem;
	}
	.time span,
	.what p {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.what {
		min-width: 0;
		overflow-wrap: anywhere;
	}
	h4 {
		margin: 0;
		font-size: 1rem;
		font-weight: 600;
		line-height: 1.5;
	}
	h4 :global(a) {
		display: inline-block;
		min-height: 1.5rem;
		font-size: inherit;
		text-decoration: underline;
	}
	.cancelled h4 :global(a) {
		text-decoration: line-through;
	}
	.what p {
		margin: 0;
	}
	.tags {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		margin-top: 0.375rem;
	}
	.what .overlap {
		margin-top: 0.5rem;
		color: var(--cds-text-primary, #161616);
		font-weight: 600;
	}
</style>
