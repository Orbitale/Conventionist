<script lang="ts">
	/** Créneaux en série (FS BENO-02) : jours × plage × durée, avec aperçu avant création. */
	import { Checkbox } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { createVolunteerShiftBatch } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import type { VolunteerShiftBatchJsonld } from '#lib/api/generated/model/index.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import { dayLabel, dayOf, groupBy, timeRange } from '#lib/schedule/days.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import SelectField from '#lib/ui/form/SelectField.svelte';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { volunteerErrors } from './errors.ts';
	import { needErrors } from './need.ts';
	import NeedFields from './NeedFields.svelte';
	import { postOptions } from './options.ts';
	import { planningDays } from './staffing.ts';
	import TimeField from './TimeField.svelte';
	import type { Post, Team } from './types.ts';

	let {
		posts,
		teams,
		postId = '',
		day = undefined,
		oncreated
	}: {
		posts: readonly Post[];
		teams: readonly Team[];
		postId?: string;
		day?: string | undefined;
		oncreated: (result: VolunteerShiftBatchJsonld, days: string[]) => void | Promise<void>;
	} = $props();

	const uid = $props.id();
	const workspace = useEvent();
	const zone = workspace.summary.timezone;
	const lang = $derived($locale ?? DEFAULT_LOCALE);
	const days = planningDays(workspace.summary, zone);

	type Values = {
		postId: string;
		days: string[];
		dayStart: string;
		dayEnd: string;
		durationMinutes: number | null;
		breakMinutes: number | null;
		minVolunteers: number | null;
		maxVolunteers: number | null;
		selfService: boolean;
	};

	let preview = $state.raw<{ of: string; result: VolunteerShiftBatchJsonld }>();

	const send = (values: Values, dryRun: boolean) =>
		volunteerErrors.submitting(async () => {
			const { postId: target, ...rest } = values;
			return await api(
				createVolunteerShiftBatch(
					target,
					{
						...rest,
						days: [...values.days].sort(),
						durationMinutes: values.durationMinutes ?? 0,
						breakMinutes: values.breakMinutes ?? 0,
						minVolunteers: values.minVolunteers ?? 0
					},
					{ dryRun }
				)
			);
		});

	// svelte-ignore state_referenced_locally (valeurs de départ du formulaire)
	const form = createForm<Values, VolunteerShiftBatchJsonld>({
		initial: {
			postId: postId || (posts.length === 1 ? (posts[0]?.id ?? '') : ''),
			days: day && days.includes(day) ? [day] : [],
			dayStart: '10:00',
			dayEnd: '18:00',
			durationMinutes: 120,
			breakMinutes: 0,
			minVolunteers: 1,
			maxVolunteers: null,
			selfService: false
		},
		validate: (values) => ({
			postId: values.postId ? undefined : $_('volunteers.violation.post_required'),
			days: values.days.length > 0 ? undefined : $_('volunteers.violation.days_required'),
			dayStart: values.dayStart ? undefined : $_('volunteers.violation.time_invalid'),
			dayEnd: !values.dayEnd
				? $_('volunteers.violation.time_invalid')
				: values.dayEnd <= values.dayStart
					? $_('volunteers.violation.range_invalid')
					: undefined,
			durationMinutes:
				(values.durationMinutes ?? 0) >= 5
					? undefined
					: $_('volunteers.violation.duration_invalid'),
			...needErrors(values)
		}),
		// Premier envoi : aperçu. Second envoi, sans changement : création.
		submit: async (values) => {
			const of = JSON.stringify(values);
			const apply = preview?.of === of;
			const result = await send(values, !apply);
			preview = apply ? undefined : { of, result };
			return result;
		},
		onSuccess: (result, values) => (result.applied ? oncreated(result, values.days) : undefined)
	});

	const current = $derived(
		preview?.of === JSON.stringify($state.snapshot(form.values)) ? preview.result : undefined
	);
	const daysError = $derived(form.errorFor('days'));
	$effect(() =>
		form.registerField('days', { label: $_('volunteers.series.days'), id: `${uid}-day-0` })
	);

	const toggle = (value: string, checked: boolean) =>
		(form.values.days = checked
			? [...form.values.days, value]
			: form.values.days.filter((other) => other !== value));
</script>

<Form
	{form}
	label={$_('volunteers.series.title')}
	submitLabel={current
		? $_('volunteers.series.create', { values: { count: current.created.length } })
		: $_('volunteers.series.preview')}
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
	<fieldset aria-describedby={daysError ? `${uid}-days-error` : undefined}>
		<legend class="bx--label">{$_('volunteers.series.days')}</legend>
		<div class="days">
			{#each days as entry, index (entry)}
				<Checkbox
					id="{uid}-day-{index}"
					labelText={dayLabel(entry, lang, 'short')}
					bind:checked={
						() => form.values.days.includes(entry), (checked) => toggle(entry, checked === true)
					}
				/>
			{/each}
		</div>
		{#if daysError}<p class="error" id="{uid}-days-error">{daysError}</p>{/if}
	</fieldset>
	<div class="grid">
		<TimeField {form} name="dayStart" label={$_('volunteers.series.from')} />
		<TimeField {form} name="dayEnd" label={$_('volunteers.series.to')} />
		<TextField
			{form}
			name="durationMinutes"
			type="number"
			label={$_('volunteers.series.duration')}
			required
		/>
		<TextField {form} name="breakMinutes" type="number" label={$_('volunteers.series.break')} />
	</div>
	<NeedFields {form} />

	<div role="status">
		{#if current}
			<div class="preview" data-testid="series-preview">
				<h2>
					{$_('volunteers.series.previewTitle', { values: { count: current.created.length } })}
				</h2>
				<dl>
					{#each groupBy( current.created, ({ startsAt }) => dayOf(startsAt, zone) ) as [date, periods] (date)}
						<div>
							<dt>{dayLabel(date, lang, 'short')}</dt>
							<dd>{periods.map((period) => timeRange(period, zone)).join(' · ')}</dd>
						</div>
					{/each}
				</dl>
			</div>
		{/if}
	</div>
	{#snippet actions()}
		{#if current}
			<ActionButton kind="ghost" write={false} onclick={() => (preview = undefined)}>
				{$_('volunteers.series.change')}
			</ActionButton>
		{/if}
	{/snippet}
</Form>

<style>
	fieldset {
		margin: 0;
		padding: 0;
		border: 0;
	}
	.days {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem 1.5rem;
	}
	.days :global(.bx--checkbox-wrapper) {
		margin: 0;
	}
	.grid {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(min(100%, 9rem), 1fr));
		gap: 1.5rem;
		align-items: start;
	}
	.error {
		margin-top: 0.25rem;
		color: var(--cds-text-error, #da1e28);
		font-size: 0.75rem;
	}
	.preview {
		padding: 1rem;
		border-left: 3px solid var(--cds-support-info, #0043ce);
		background: var(--cds-layer-01, #f4f4f4);
	}
	h2 {
		margin-bottom: 0.5rem;
		font-size: 1rem;
		font-weight: 600;
	}
	dl {
		margin: 0;
	}
	dl div {
		display: grid;
		grid-template-columns: 7rem 1fr;
		gap: 0.5rem;
		padding-block: 0.25rem;
	}
	dt {
		font-weight: 600;
	}
	dd {
		margin: 0;
		font-variant-numeric: tabular-nums;
	}
</style>
