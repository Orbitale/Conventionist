<script lang="ts">
	/** Créneau à partir d'une séance (FS BENO-03) : mêmes horaires, plus une marge avant et après. */
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { createVolunteerShiftFromSession } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import type { VolunteerSessionOptionJsonld } from '#lib/api/generated/model/index.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import SelectField from '#lib/ui/form/SelectField.svelte';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { volunteerErrors } from './errors.ts';
	import { whenText } from './format.ts';
	import { needErrors } from './need.ts';
	import NeedFields from './NeedFields.svelte';
	import { postOptions, sessionOptions } from './options.ts';
	import type { Post, Shift, Team } from './types.ts';

	let {
		posts,
		teams,
		sessions,
		postId = '',
		sessionId = '',
		onsaved
	}: {
		posts: readonly Post[];
		teams: readonly Team[];
		sessions: readonly VolunteerSessionOptionJsonld[];
		postId?: string;
		sessionId?: string;
		onsaved: (shift: Shift) => void | Promise<void>;
	} = $props();

	const workspace = useEvent();
	const zone = workspace.summary.timezone;
	const lang = $derived($locale ?? DEFAULT_LOCALE);

	// svelte-ignore state_referenced_locally (valeurs de départ du formulaire)
	const form = createForm({
		initial: {
			sessionId,
			postId: postId || (posts.length === 1 ? (posts[0]?.id ?? '') : ''),
			minutesBefore: 15 as number | null,
			minutesAfter: 15 as number | null,
			minVolunteers: 1 as number | null,
			maxVolunteers: null as number | null,
			selfService: false
		},
		validate: (values) => ({
			sessionId: values.sessionId ? undefined : $_('volunteers.violation.session_required'),
			postId: values.postId ? undefined : $_('volunteers.violation.post_required'),
			...needErrors(values)
		}),
		submit: ({ postId: target, ...values }) =>
			volunteerErrors.submitting(
				async () =>
					await api(
						createVolunteerShiftFromSession(target, {
							...values,
							minutesBefore: values.minutesBefore ?? 0,
							minutesAfter: values.minutesAfter ?? 0,
							minVolunteers: values.minVolunteers ?? 0
						})
					)
			),
		onSuccess: (saved) => onsaved(saved)
	});

	const planned = $derived.by(() => {
		const session = sessions.find(({ id }) => id === form.values.sessionId);
		if (!session) return undefined;
		const shift = (iso: string, minutes: number) =>
			new Date(Date.parse(iso) + minutes * 60_000).toISOString();
		return whenText(
			{
				startsAt: shift(session.startsAt, -(form.values.minutesBefore ?? 0)),
				endsAt: shift(session.endsAt, form.values.minutesAfter ?? 0)
			},
			zone,
			lang
		);
	});
</script>

<Form {form} label={$_('volunteers.fromSession.title')} submitLabel={$_('volunteers.shift.create')}>
	<SelectField
		{form}
		name="sessionId"
		label={$_('volunteers.fromSession.session')}
		options={[
			{ value: '', label: $_('volunteers.fromSession.choose') },
			...sessionOptions(sessions, zone, lang)
		]}
		required
	/>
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
	<div class="margins">
		<TextField
			{form}
			name="minutesBefore"
			type="number"
			label={$_('volunteers.fromSession.before')}
		/>
		<TextField
			{form}
			name="minutesAfter"
			type="number"
			label={$_('volunteers.fromSession.after')}
		/>
	</div>
	<p role="status" class="planned">
		{#if planned}{$_('volunteers.fromSession.planned', { values: { when: planned } })}{/if}
	</p>
	<NeedFields {form} />
</Form>

<style>
	.margins {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(min(100%, 12rem), 1fr));
		gap: 1.5rem;
	}
	.planned:empty {
		display: none;
	}
	.planned {
		margin: 0;
		font-weight: 600;
	}
</style>
