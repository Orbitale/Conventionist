<script lang="ts">
	/**
	 * Série de créneaux (FS PROG-03) : emplacements × jours × plage horaire. L'aperçu vient du serveur
	 * (`dryRun`) : ce qui sera créé, et ce qui sera sauté parce que déjà occupé.
	 */
	import { Checkbox } from 'carbon-components-svelte';
	import { untrack } from 'svelte';
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { createTimeSlotBatch } from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import type { LocationNodeJsonld, TimeSlotBatchJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { fetchLocations } from '#lib/events/api.ts';
	import { notifyEventError, submitting } from '#lib/events/errors.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import { navigate } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import { locationOptions } from '#lib/schedule/columns.ts';
	import {
		dayLabel,
		dayOf,
		defaultDay,
		eventDays,
		groupBy,
		timeRange
	} from '#lib/schedule/days.ts';
	import { locationName } from '#lib/schedule/slot-text.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import CheckboxField from '#lib/ui/form/CheckboxField.svelte';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const workspace = useEvent();
	const uid = $props.id();
	const base = $derived(`/manage/events/${workspace.id}/schedule`);
	const zone = $derived(workspace.event.timezone);
	const days = $derived(eventDays(workspace.event, zone));
	const locations = createQuery(() => fetchLocations(workspace.event.venueId));

	const first = untrack(
		() => page.url.searchParams.get('day') ?? defaultDay(days, new Date(), zone)
	);
	let preview = $state.raw<TimeSlotBatchJsonld>();

	type SeriesValues = {
		locationIds: string[];
		days: string[];
		dayStart: string;
		dayEnd: string;
		durationMinutes: number | null;
		breakMinutes: number | null;
		exclusive: boolean;
		proposable: boolean;
	};
	const form = createForm<SeriesValues, TimeSlotBatchJsonld>({
		initial: {
			locationIds: [],
			days: [first],
			dayStart: '10:00',
			dayEnd: '18:00',
			durationMinutes: 120,
			breakMinutes: 0,
			exclusive: true,
			proposable: false
		},
		validate: ({ locationIds, days: chosen, dayStart, dayEnd, durationMinutes }) => ({
			locationIds: locationIds.length === 0 ? $_('schedule.series.locationRequired') : undefined,
			days: chosen.length === 0 ? $_('schedule.series.dayRequired') : undefined,
			dayStart: dayStart ? undefined : $_('schedule.series.timeRequired'),
			dayEnd: dayEnd ? undefined : $_('schedule.series.timeRequired'),
			durationMinutes: durationMinutes ? undefined : $_('schedule.series.durationRequired')
		}),
		submit: (values: SeriesValues) => submitting(() => send(values, true)),
		onSuccess: async (result) => {
			preview = result;
			document.getElementById(`${uid}-preview`)?.focus();
		}
	});

	function send(values: SeriesValues, dryRun: boolean) {
		return api(
			createTimeSlotBatch(
				workspace.id,
				{
					...values,
					durationMinutes: values.durationMinutes ?? 0,
					breakMinutes: values.breakMinutes ?? 0
				},
				{ dryRun }
			)
		);
	}

	// Un aperçu ne vaut que pour les réglages qui l'ont produit.
	$effect(() => {
		void JSON.stringify(form.values);
		preview = undefined;
	});

	const FIELDS = ['locationIds', 'days', 'dayStart', 'dayEnd'] as const;
	$effect(() => {
		const undo = FIELDS.map((name) =>
			form.registerField(name, { label: $_(`schedule.series.${name}`), id: `${uid}-${name}` })
		);
		return () => undo.forEach((run) => run());
	});

	function toggle(field: 'locationIds' | 'days', value: string, checked: boolean) {
		const list = form.values[field];
		if (checked === list.includes(value)) return;
		form.values[field] = checked ? [...list, value] : list.filter((other) => other !== value);
	}

	let creating = $state(false);
	async function create() {
		creating = true;
		try {
			const result = await send($state.snapshot(form.values), false);
			notifySuccess($_('schedule.series.created', { values: { count: result.created.length } }));
			await navigate(`${base}?day=${form.values.days.toSorted()[0] ?? first}`);
		} catch (error) {
			notifyEventError(error);
			creating = false;
		}
	}

	const summary = (slots: TimeSlotBatchJsonld['created'], nodes: LocationNodeJsonld[]) =>
		groupBy(slots, (slot) => `${dayOf(slot.startsAt, zone)}|${slot.locationId}`).map(
			([key, list]) => ({
				key,
				title:
					`${dayLabel(dayOf(list[0]!.startsAt, zone), $locale ?? DEFAULT_LOCALE, 'short')} — ` +
					locationName(nodes, list[0]!.locationId),
				times: list.map((slot) => timeRange(slot, zone, $_('schedule.nextDay'))).join(', ')
			})
		);
</script>

{#snippet error(name: (typeof FIELDS)[number])}
	{#if form.errorFor(name)}
		<p class="error" id="{uid}-{name}-error">{form.errorFor(name)}</p>
	{/if}
{/snippet}

{#snippet time(name: 'dayStart' | 'dayEnd')}
	<div class="bx--form-item">
		<label class="bx--label" for="{uid}-{name}">{$_(`schedule.series.${name}`)}</label>
		<input
			id="{uid}-{name}"
			class="bx--text-input"
			type="time"
			required
			bind:value={form.values[name]}
			aria-invalid={form.errorFor(name) !== undefined}
			aria-describedby={form.errorFor(name) ? `${uid}-${name}-error` : undefined}
		/>
		{@render error(name)}
	</div>
{/snippet}

<EventPage
	title={$_('schedule.series.title')}
	crumbs={[{ label: $_('schedule.title'), to: '/schedule' }]}
>
	<p class="hint">{$_('schedule.series.intro')}</p>
	<ReadOnly>
		<QueryView
			query={locations}
			isEmpty={(list) => list.length === 0}
			emptyTitle={$_('schedule.noLocationTitle')}
			emptyText={$_('schedule.noLocationText')}
		>
			{#snippet children(nodes)}
				<Form {form} submitLabel={$_('schedule.series.preview')} guard={false}>
					<fieldset id="{uid}-locationIds" tabindex="-1">
						<legend>{$_('schedule.series.locationIds')}</legend>
						<div class="boxes scroll">
							{#each locationOptions(nodes) as option (option.value)}
								<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
								<Checkbox
									labelText={option.label}
									checked={form.values.locationIds.includes(option.value)}
									on:check={({ detail }) => toggle('locationIds', option.value, detail)}
								/>
							{/each}
						</div>
						{@render error('locationIds')}
					</fieldset>
					<fieldset id="{uid}-days" tabindex="-1">
						<legend>{$_('schedule.series.days')}</legend>
						<div class="boxes">
							{#each days as day (day)}
								<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
								<Checkbox
									labelText={dayLabel(day, $locale ?? DEFAULT_LOCALE)}
									checked={form.values.days.includes(day)}
									on:check={({ detail }) => toggle('days', day, detail)}
								/>
							{/each}
						</div>
						{@render error('days')}
					</fieldset>
					<div class="row">
						{@render time('dayStart')}
						{@render time('dayEnd')}
						<TextField
							{form}
							name="durationMinutes"
							type="number"
							label={$_('schedule.series.durationMinutes')}
							required
						/>
						<TextField
							{form}
							name="breakMinutes"
							type="number"
							label={$_('schedule.series.breakMinutes')}
						/>
					</div>
					<CheckboxField
						{form}
						name="exclusive"
						label={$_('schedule.form.exclusive')}
						help={$_('schedule.form.exclusiveHelp')}
					/>
					<CheckboxField
						{form}
						name="proposable"
						label={$_('schedule.form.proposable')}
						help={$_('schedule.form.proposableHelp')}
					/>
				</Form>

				{#if preview}
					<section aria-labelledby="{uid}-preview" data-testid="series-preview">
						<h2 id="{uid}-preview" tabindex="-1">
							{$_('schedule.series.willCreate', { values: { count: preview.created.length } })}
						</h2>
						<dl>
							{#each summary(preview.created, nodes) as group (group.key)}
								<dt>{group.title}</dt>
								<dd>{group.times}</dd>
							{/each}
						</dl>
						{#if preview.skipped.length > 0}
							<h3>
								{$_('schedule.series.willSkip', { values: { count: preview.skipped.length } })}
							</h3>
							<dl data-testid="series-skipped">
								{#each summary(preview.skipped, nodes) as group (group.key)}
									<dt>{group.title}</dt>
									<dd>{group.times}</dd>
								{/each}
							</dl>
						{/if}
						<ActionButton
							onclick={() => void create()}
							loading={creating}
							disabled={preview.created.length === 0}
							testid="series-create"
						>
							{$_('schedule.series.create', { values: { count: preview.created.length } })}
						</ActionButton>
					</section>
				{/if}
			{/snippet}
		</QueryView>
	</ReadOnly>
</EventPage>

<style>
	.hint {
		max-width: 44rem;
		color: var(--cds-text-secondary, #525252);
	}
	fieldset {
		min-width: 0;
		margin: 0;
		padding: 0;
		border: 0;
	}
	legend {
		margin-bottom: 0.5rem;
		font-size: 0.875rem;
		font-weight: 600;
	}
	.scroll {
		max-height: 18rem;
		padding: 0.25rem 0.75rem;
		overflow-y: auto;
		border: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.row {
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
	section {
		max-width: 44rem;
		margin-top: 2rem;
		padding: 1rem;
		background: var(--cds-layer-01, #f4f4f4);
	}
	h2 {
		font-size: 1.25rem;
		font-weight: 600;
	}
	h2:focus {
		outline: none;
	}
	h3 {
		font-size: 1rem;
		font-weight: 600;
	}
	dl {
		margin-block: 0.5rem 1rem;
	}
	dt {
		font-weight: 600;
	}
	dd {
		margin-bottom: 0.5rem;
		font-variant-numeric: tabular-nums;
	}
</style>
