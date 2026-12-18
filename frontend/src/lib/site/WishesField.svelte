<script lang="ts">
	/**
	 * Postes souhaités (FS BEN-01, BEN-03) : cocher des créneaux existants, ou proposer un autre
	 * horaire pour un poste.
	 */
	import { Checkbox } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import { shortDayLabel, timeRange } from './format.ts';
	import RangesField from './RangesField.svelte';
	import { dayOf } from './schedule.ts';
	import type { PublicVolunteerPost } from './types.ts';
	import { NO_WISH, type PostWish, type WishDrafts } from './volunteer-form.ts';

	let {
		posts,
		wishes,
		days,
		timeZone,
		onchange,
		id,
		error = undefined
	}: {
		posts: readonly PublicVolunteerPost[];
		wishes: WishDrafts;
		days: readonly { day: string; phase: 'before' | 'event' | 'after' }[];
		timeZone: string;
		onchange: (wishes: WishDrafts) => void;
		id: string;
		error?: string;
	} = $props();

	const wishOf = (postId: string) => wishes[postId] ?? NO_WISH;
	const change = (postId: string, next: Partial<PostWish>) =>
		onchange({ ...wishes, [postId]: { ...wishOf(postId), ...next } });

	function toggle(postId: string, shiftId: string, checked: boolean) {
		const shiftIds = wishOf(postId).shiftIds.filter((candidate) => candidate !== shiftId);
		change(postId, { shiftIds: checked ? [...shiftIds, shiftId] : shiftIds });
	}

	const shiftLabel = (shift: PublicVolunteerPost['shifts'][number]) =>
		[
			`${shortDayLabel(dayOf(shift.startsAt, timeZone), $locale ?? 'fr')}, ${timeRange(shift, timeZone)}`,
			shift.sessionTitle
				? $_('public.volunteer.support', { values: { title: shift.sessionTitle } })
				: ''
		]
			.filter(Boolean)
			.join(' — ');
</script>

<div
	{id}
	class="posts"
	tabindex="-1"
	role="group"
	aria-label={$_('public.volunteer.wishes')}
	aria-describedby={error ? `${id}-error` : undefined}
	data-testid="wishes"
>
	{#if error}<p class="error" id={`${id}-error`}>{error}</p>{/if}
	{#each posts as post (post.id)}
		<section class="post" aria-labelledby={`${id}-${post.id}`} data-testid="volunteer-post">
			<h3 id={`${id}-${post.id}`}>{post.name}</h3>
			{#if post.publicDescription}<p class="description">{post.publicDescription}</p>{/if}
			{#each post.shifts as shift (shift.id)}
				<Checkbox
					labelText={shiftLabel(shift)}
					bind:checked={
						() => wishOf(post.id).shiftIds.includes(shift.id ?? ''),
						(checked: boolean) => toggle(post.id, shift.id ?? '', checked)
					}
				/>
			{:else}
				<p class="description">{$_('public.volunteer.noShift')}</p>
			{/each}
			<div class="free">
				<RangesField
					ranges={wishOf(post.id).ranges}
					{days}
					{timeZone}
					label={$_('public.volunteer.freeRanges', { values: { post: post.name } })}
					commentLabel={$_('public.volunteer.wishComment')}
					itemLabel={(number) =>
						$_('public.volunteer.freeRange', { values: { number, post: post.name } })}
					addLabel={$_('public.volunteer.addFreeRange', { values: { post: post.name } })}
					onchange={(ranges) => change(post.id, { ranges })}
				/>
			</div>
		</section>
	{/each}
</div>

<style>
	.posts {
		display: grid;
		gap: 1rem;
	}
	.post {
		min-width: 0;
		padding: 1rem;
		background: var(--cds-layer, #f4f4f4);
	}
	h3 {
		margin: 0;
		font-size: 1.125rem;
		font-weight: 600;
	}
	.description {
		margin: 0.25rem 0 0.5rem;
		color: var(--cds-text-secondary, #525252);
	}
	.free {
		margin-top: 0.5rem;
	}
	.error {
		margin: 0;
		color: var(--cds-text-error, #da1e28);
	}
</style>
