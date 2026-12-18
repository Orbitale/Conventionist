<script lang="ts">
	/** Ajouter un souhait à une candidature : créneau existant ou horaire libre (FS BEN-08). */
	import { Select, SelectItem } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import type { ShiftWishInput } from '#lib/api/generated/model/shiftWishInput.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import { longRange } from './format.ts';
	import RangeFields from './RangeFields.svelte';
	import { resolveRange, volunteerDays, type RangeDraft } from './ranges.ts';
	import type { PublicEvent, PublicVolunteerPost } from './types.ts';
	import { rangeWish } from './volunteer-form.ts';

	let {
		event,
		posts,
		onadd
	}: {
		event: PublicEvent;
		posts: readonly PublicVolunteerPost[];
		onadd: (wish: ShiftWishInput) => Promise<boolean>;
	} = $props();

	const uid = $props.id();
	const days = $derived(volunteerDays(event.days, new Date(), event.timezone));
	const emptyRange = (): RangeDraft => ({
		key: 'new',
		day: days.find(({ phase }) => phase === 'event')?.day ?? days[0]?.day ?? '',
		from: '',
		to: ''
	});

	let chosenPost = $state('');
	let shiftId = $state('');
	let range = $state<RangeDraft>();
	let problem = $state('');
	let busy = $state(false);

	const post = $derived(posts.find((candidate) => candidate.id === chosenPost) ?? posts[0]);
	const draft = $derived(range ?? emptyRange());

	async function add() {
		if (!post) return;
		problem = '';
		let wish: ShiftWishInput = { postId: post.id, shiftId };
		if (!shiftId) {
			const resolved = resolveRange(draft, event.timezone, new Date());
			if (typeof resolved === 'string') {
				problem = $_(`public.range.problem.${resolved}`);
				return;
			}
			wish = rangeWish(post.id, draft, resolved);
		}
		busy = true;
		const added = await onadd(wish);
		busy = false;
		if (added) {
			shiftId = '';
			range = undefined;
			notifySuccess($_('public.volunteering.wishAdded'));
		}
	}
</script>

<div class="wish-add" data-testid="wish-add">
	<Select
		id={`${uid}-post`}
		labelText={$_('public.volunteering.post')}
		bind:selected={
			() => post?.id ?? '',
			(value: string | number | undefined) => {
				chosenPost = String(value ?? '');
				shiftId = '';
			}
		}
	>
		{#each posts as candidate (candidate.id)}
			<SelectItem value={candidate.id} text={candidate.name} />
		{/each}
	</Select>
	<Select
		id={`${uid}-shift`}
		labelText={$_('public.volunteering.shift')}
		bind:selected={
			() => shiftId, (value: string | number | undefined) => (shiftId = String(value ?? ''))
		}
	>
		<SelectItem value="" text={$_('public.volunteering.otherTime')} />
		{#each post?.shifts ?? [] as shift (shift.id)}
			<SelectItem value={shift.id ?? ''} text={longRange(shift, event.timezone, $locale ?? 'fr')} />
		{/each}
	</Select>
	{#if !shiftId}
		<RangeFields
			range={draft}
			{days}
			timeZone={event.timezone}
			commentLabel={$_('public.volunteer.wishComment')}
			legend={$_('public.volunteering.otherTime')}
			onchange={(next) => (range = next)}
		/>
	{/if}
	{#if problem}<p class="error" role="alert">{problem}</p>{/if}
	<ActionButton kind="tertiary" loading={busy} onclick={() => void add()} testid="add-wish">
		{$_('public.volunteering.addWish')}
	</ActionButton>
</div>

<style>
	.wish-add {
		display: grid;
		gap: 1rem;
		justify-items: start;
		max-width: 40rem;
	}
	.wish-add :global(.bx--form-item),
	.wish-add > :global(fieldset) {
		width: 100%;
	}
	.wish-add :global(.bx--select-input),
	.wish-add :global(.bx--text-input) {
		height: 2.75rem;
	}
	.error {
		margin: 0;
		color: var(--cds-text-error, #da1e28);
	}
</style>
