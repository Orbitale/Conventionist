<script lang="ts" generics="T extends Shift">
	/**
	 * Créneaux en liste : horaire, poste, lieu, effectif, et une action. Équivalent de la frise au
	 * clavier et sur téléphone (FS A11Y-05).
	 */
	import type { Snippet } from 'svelte';
	import { _, locale } from 'svelte-i18n';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import { timeRange } from '#lib/schedule/days.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { whenText } from './format.ts';
	import { placeOf } from './staffing.ts';
	import Staffing from './Staffing.svelte';
	import type { Post, Shift } from './types.ts';

	let {
		shifts,
		posts,
		withDay = false,
		action = undefined,
		people = undefined,
		testid = 'shift-rows'
	}: {
		shifts: T[];
		posts: readonly Post[];
		/** Le jour fait partie de l'horaire (liste sur plusieurs jours). */
		withDay?: boolean;
		action?: Snippet<[T]>;
		/** Personnes affectées, par créneau. */
		people?: ReadonlyMap<string, string[]>;
		testid?: string;
	} = $props();

	const workspace = useEvent();
	const zone = $derived(workspace.summary.timezone);
	const postOf = $derived(new Map(posts.map((post) => [post.id, post])));
	const time = (shift: Shift) =>
		withDay ? whenText(shift, zone, $locale ?? DEFAULT_LOCALE) : timeRange(shift, zone);
</script>

<ul class="shifts" data-testid={testid}>
	{#each shifts as shift (shift.id)}
		{const place = $derived(placeOf(postOf.get(shift.postId)))}
		{const names = $derived(people?.get(shift.id) ?? [])}
		<li data-testid="shift-row" data-shift={shift.id}>
			<div class="what">
				<AppLink to={`/manage/events/${workspace.id}/volunteers/shifts/${shift.id}`}>
					<span class="time">{time(shift)}</span>
					<span>{shift.postName}</span>
				</AppLink>
				{#if place || shift.sessionTitle}
					<p class="meta">
						{[
							place,
							shift.sessionTitle
								? $_('volunteers.shift.support', { values: { title: shift.sessionTitle } })
								: ''
						]
							.filter(Boolean)
							.join(' · ')}
					</p>
				{/if}
				{#if people}
					<p class="people">
						{names.length > 0 ? names.join(', ') : $_('volunteers.planning.nobody')}
					</p>
				{/if}
			</div>
			<Staffing {shift} />
			{#if action}<div class="action">{@render action(shift)}</div>{/if}
		</li>
	{/each}
</ul>

<style>
	.shifts {
		margin: 0;
		padding: 0;
		border-top: 1px solid var(--cds-border-subtle, #c6c6c6);
		list-style: none;
	}
	li {
		display: grid;
		grid-template-columns: minmax(0, 1fr) 12rem auto;
		gap: 0.5rem 1rem;
		align-items: center;
		padding: 0.75rem 0;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.what :global(a) {
		display: inline-flex;
		flex-wrap: wrap;
		gap: 0 0.75rem;
		align-items: baseline;
		min-height: 1.5rem;
		color: var(--cds-link-primary, #0f62fe);
		font-weight: 600;
		overflow-wrap: anywhere;
	}
	.time {
		font-variant-numeric: tabular-nums;
	}
	.meta,
	.people {
		margin: 0.125rem 0 0;
		font-size: 0.875rem;
		overflow-wrap: anywhere;
	}
	.meta {
		color: var(--cds-text-secondary, #525252);
	}
	.action {
		justify-self: end;
	}
	@media (max-width: 41.98rem) {
		li {
			grid-template-columns: minmax(0, 1fr) auto;
		}
		.what {
			grid-column: 1 / -1;
		}
	}
</style>
