<script lang="ts">
	/**
	 * Accepter un souhait autrement que tel quel (FS BENO-05) : créer un créneau aux heures ajustées,
	 * étendre un créneau existant, ou affecter à un créneau voisin.
	 */
	import { RadioButton, RadioButtonGroup, Select, SelectItem } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { acceptShiftWish } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import DateTimeField from '#lib/ui/time/DateTimeField.svelte';
	import { conflictCode } from './errors.ts';
	import FormModal from './FormModal.svelte';
	import { whenText } from './format.ts';
	import { shiftOptions } from './options.ts';
	import { neighbours } from './staffing.ts';
	import type { Shift, Wish } from './types.ts';

	type Mode = 'create_shift' | 'adjust_shift' | 'assign_other';

	let {
		wish,
		shifts,
		onclose,
		ondone
	}: {
		wish: Wish;
		shifts: readonly Shift[];
		onclose: () => void;
		ondone: () => void | Promise<void>;
	} = $props();

	const uid = $props.id();
	const workspace = useEvent();
	const zone = workspace.summary.timezone;
	const lang = $derived($locale ?? DEFAULT_LOCALE);
	const near = $derived(neighbours(wish, shifts, zone));
	const samePost = $derived(shifts.filter(({ postId }) => postId === wish.postId));

	// Un souhait sur un créneau existant s’ajuste d’abord vers un créneau voisin.
	// svelte-ignore state_referenced_locally (valeur de départ)
	let mode = $state<Mode>(wish.shiftId ? 'assign_other' : 'create_shift');
	// svelte-ignore state_referenced_locally (valeurs de départ)
	let startsAt = $state(wish.startsAt);
	// svelte-ignore state_referenced_locally (valeurs de départ)
	let endsAt = $state(wish.endsAt);
	// svelte-ignore state_referenced_locally (valeurs de départ)
	let shiftId = $state(neighbours(wish, shifts, zone)[0]?.id ?? samePost[0]?.id ?? '');

	const chosen = $derived(samePost.find(({ id }) => id === shiftId));

	/** Étendre : le créneau couvre à la fois ses heures actuelles et celles du souhait. */
	function extend() {
		if (mode !== 'adjust_shift' || !chosen) return;
		const [first, last] = [
			Math.min(Date.parse(chosen.startsAt), Date.parse(wish.startsAt)),
			Math.max(Date.parse(chosen.endsAt), Date.parse(wish.endsAt))
		];
		startsAt = new Date(first).toISOString();
		endsAt = new Date(last).toISOString();
	}
	function choose(next: Mode) {
		mode = next;
		if (next === 'create_shift') ({ startsAt, endsAt } = wish);
		extend();
	}

	const options = $derived<Mode[]>(
		samePost.length > 0 ? ['create_shift', 'adjust_shift', 'assign_other'] : ['create_shift']
	);
</script>

<FormModal
	heading={$_('volunteers.wishes.adjustTitle', { values: { name: wish.volunteerName } })}
	submitLabel={$_('volunteers.wishes.accept')}
	disabled={(mode !== 'create_shift' && !shiftId) ||
		(mode !== 'assign_other' && (!startsAt || !endsAt))}
	submit={async (force) => {
		await api(
			acceptShiftWish(wish.id, {
				mode,
				shiftId: mode === 'create_shift' ? null : shiftId,
				...(mode === 'assign_other' ? {} : { startsAt, endsAt }),
				forceAvailability: force
			})
		);
		await ondone();
	}}
	retry={(error) =>
		conflictCode(error) === 'outside_availability' ? $_('volunteers.assign.force') : undefined}
	{onclose}
	testid="wish-modal"
>
	<p>
		{$_('volunteers.wishes.asked', {
			values: { post: wish.postName, when: whenText(wish, zone, lang) }
		})}
	</p>
	{#if options.length > 1}
		<RadioButtonGroup
			legendText={$_('volunteers.wishes.how')}
			name="{uid}-mode"
			orientation="vertical"
			bind:selected={() => mode, (next) => choose(next as Mode)}
		>
			{#each options as value (value)}
				<RadioButton {value} labelText={$_(`volunteers.wishes.mode.${value}`)} />
			{/each}
		</RadioButtonGroup>
	{/if}
	{#if mode !== 'create_shift'}
		<Select
			id="{uid}-shift"
			labelText={$_('volunteers.shift.title')}
			bind:selected={
				() => shiftId,
				(next) => {
					shiftId = String(next);
					extend();
				}
			}
		>
			{#each shiftOptions(near.length > 0 ? near : samePost, zone, lang) as option (option.value)}
				<SelectItem value={option.value} text={option.label} />
			{/each}
		</Select>
	{/if}
	{#if mode !== 'assign_other'}
		<DateTimeField
			label={$_('volunteers.wishes.start')}
			timeZone={zone}
			bind:value={startsAt}
			required
		/>
		<DateTimeField
			label={$_('volunteers.wishes.end')}
			timeZone={zone}
			bind:value={endsAt}
			required
		/>
	{/if}
</FormModal>
