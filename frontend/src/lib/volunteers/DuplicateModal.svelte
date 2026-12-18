<script lang="ts">
	/** Dupliquer un créneau sans ses affectations (FS BENO-02), par défaut le lendemain. */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { duplicateVolunteerShift } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { addDays, fromWall, wallTime } from '#lib/schedule/days.ts';
	import DateTimeField from '#lib/ui/time/DateTimeField.svelte';
	import FormModal from './FormModal.svelte';
	import type { Shift } from './types.ts';

	let {
		shift,
		onclose,
		ondone
	}: { shift: Shift; onclose: () => void; ondone: (copy: Shift) => void } = $props();

	const workspace = useEvent();
	const zone = workspace.summary.timezone;
	const nextDay = (iso: string) => {
		const wall = wallTime(iso, zone);
		return fromWall(`${addDays(wall.slice(0, 10), 1)}T${wall.slice(11, 16)}`, zone) ?? iso;
	};
	// svelte-ignore state_referenced_locally (valeurs de départ)
	let startsAt = $state(nextDay(shift.startsAt));
	// svelte-ignore state_referenced_locally (valeurs de départ)
	let endsAt = $state(nextDay(shift.endsAt));
</script>

<FormModal
	heading={$_('volunteers.shift.duplicateTitle', { values: { post: shift.postName } })}
	submitLabel={$_('volunteers.shift.duplicate')}
	disabled={!startsAt || !endsAt || Date.parse(endsAt) <= Date.parse(startsAt)}
	submit={async () =>
		ondone(await api(duplicateVolunteerShift(shift.id, { startsAt, endsAt, postId: null })))}
	{onclose}
	testid="duplicate-modal"
>
	<p>{$_('volunteers.shift.duplicateHelp')}</p>
	<DateTimeField
		label={$_('volunteers.wishes.start')}
		timeZone={zone}
		bind:value={startsAt}
		required
	/>
	<DateTimeField label={$_('volunteers.wishes.end')} timeZone={zone} bind:value={endsAt} required />
</FormModal>
