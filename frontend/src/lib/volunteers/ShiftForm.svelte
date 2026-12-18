<script lang="ts">
	/** Un créneau bénévole : création, ou modification (horaires, poste, besoin, lien indicatif). */
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		createVolunteerShift,
		updateVolunteerShift
	} from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import type { VolunteerSessionOptionJsonld } from '#lib/api/generated/model/index.ts';
	import { periodErrors } from '#lib/events/dates.ts';
	import PeriodFields from '#lib/events/PeriodFields.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import { fromWall } from '#lib/schedule/days.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import SelectField from '#lib/ui/form/SelectField.svelte';
	import { volunteerErrors } from './errors.ts';
	import { needErrors } from './need.ts';
	import NeedFields from './NeedFields.svelte';
	import { postOptions, sessionOptions } from './options.ts';
	import type { Post, Shift, Team } from './types.ts';

	let {
		shift = undefined,
		posts,
		teams,
		sessions,
		postId = '',
		day = undefined,
		onsaved,
		onreload = undefined
	}: {
		/** Créneau à modifier ; absent pour une création. */
		shift?: Shift;
		posts: readonly Post[];
		teams: readonly Team[];
		/** Séances planifiées à lier ; un responsable ne voit pas celles qui sont masquées. */
		sessions: readonly VolunteerSessionOptionJsonld[];
		postId?: string;
		day?: string | undefined;
		onsaved: (shift: Shift) => void | Promise<void>;
		onreload?: () => void | Promise<void>;
	} = $props();

	const workspace = useEvent();
	const zone = workspace.summary.timezone;
	const at = (time: string) => (day ? (fromWall(`${day}T${time}`, zone) ?? '') : '');

	// svelte-ignore state_referenced_locally (valeurs de départ du formulaire)
	const form = createForm({
		initial: {
			postId: shift?.postId ?? (postId || (posts.length === 1 ? (posts[0]?.id ?? '') : '')),
			startsAt: shift?.startsAt ?? at('09:00'),
			endsAt: shift?.endsAt ?? at('12:00'),
			minVolunteers: (shift?.minVolunteers ?? 1) as number | null,
			maxVolunteers: shift?.maxVolunteers ?? null,
			selfService: shift?.selfService ?? false,
			sessionId: shift?.sessionId ?? ''
		},
		validate: (values) => ({
			postId: values.postId ? undefined : $_('volunteers.violation.post_required'),
			...periodErrors(values.startsAt, values.endsAt),
			...needErrors(values)
		}),
		submit: ({ postId: target, sessionId, minVolunteers, ...values }) =>
			volunteerErrors.submitting(async () => {
				const input = {
					...values,
					minVolunteers: minVolunteers ?? 0,
					sessionId: sessionId || null
				};
				return shift
					? await api(
							updateVolunteerShift(shift.id, { ...input, postId: target, version: shift.version })
						)
					: await api(createVolunteerShift(target, input));
			}),
		onSuccess: (saved) => onsaved(saved)
	});

	/** La séance déjà liée reste proposée, même annulée ou illisible depuis (BENO-R2). */
	const linkable = $derived([
		{ value: '', label: $_('volunteers.shift.noSession') },
		...sessionOptions(sessions, zone, $locale ?? DEFAULT_LOCALE),
		...(shift?.sessionId && !sessions.some(({ id }) => id === shift.sessionId)
			? [{ value: shift.sessionId, label: shift.sessionTitle ?? $_('volunteers.shift.session') }]
			: [])
	]);
</script>

<Form
	{form}
	label={shift ? $_('volunteers.shift.edit') : $_('volunteers.shift.new')}
	submitLabel={shift ? $_('ui.form.save') : $_('volunteers.shift.create')}
	{...onreload ? { onreload } : {}}
>
	<SelectField
		{form}
		name="postId"
		label={$_('volunteers.shift.post')}
		options={[
			{ value: '', label: $_('volunteers.shift.choosePost') },
			...postOptions(posts, teams)
		]}
		required
	/>
	<PeriodFields {form} timeZone={zone} />
	<NeedFields {form} />
	{#if linkable.length > 1}
		<SelectField
			{form}
			name="sessionId"
			label={$_('volunteers.shift.session')}
			help={$_('volunteers.shift.sessionHelp')}
			options={linkable}
		/>
	{/if}
</Form>
