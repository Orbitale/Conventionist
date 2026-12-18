<script lang="ts">
	import { untrack } from 'svelte';
	import { boothOptions } from '#lib/admin/calendar.ts';
	import DateTimeField from '#lib/components/fields/DateTimeField.svelte';
	import SelectField from '#lib/components/fields/SelectField.svelte';
	import { errorMessage } from '#lib/errors.ts';
	import { FormState } from '#lib/forms.svelte.ts';
	import { t } from '#lib/i18n/index.ts';
	import type { CalendarResource } from '#lib/types.ts';

	interface Props {
		resources: CalendarResource[];
		/** Event start (`YYYY-MM-DDTHH:mm:ss`): the default period starts on that day. */
		startsAt: string;
		/** `create_time_slot_from_calendar` call; throws an `ApiError` with violations. */
		onCreate: (slot: { boothId: string; startsAt: string; endsAt: string }) => Promise<unknown>;
	}

	let { resources, startsAt, onCreate }: Props = $props();

	// Q-30: a form alternative to drawing a slot on the timeline (touch screens, keyboard users).
	const day = untrack(() => startsAt.slice(0, 10));
	let boothId = $state('');
	let start = $state(`${day}T09:00:00`);
	let end = $state(`${day}T10:00:00`);
	const form = new FormState();

	let booths = $derived(boothOptions(resources));

	async function submit(event: SubmitEvent) {
		event.preventDefault();
		const created = await form.submit(() => onCreate({ boothId, startsAt: start, endsAt: end }));
		if (created !== undefined) {
			boothId = '';
		}
	}
</script>

<details class="card mb-3">
	<summary class="card-header">
		<i class="fas fa-plus" aria-hidden="true"></i>
		{$t('calendar.new_slot.title')}
	</summary>
	<form class="card-body" novalidate onsubmit={submit}>
		<p class="small text-body-secondary">{$t('calendar.new_slot.help')}</p>
		<div class="row">
			<div class="col-md-6">
				<SelectField
					id="new-slot-booth"
					label={$t('labels.booth')}
					bind:value={boothId}
					options={booths}
					placeholder=""
					required
					errors={form.errors('booth_id')}
				/>
			</div>
			<div class="col-sm-6 col-md-3">
				<DateTimeField
					id="new-slot-start"
					label={$t('labels.starts_at')}
					bind:value={start}
					required
					errors={form.errors('starts_at')}
				/>
			</div>
			<div class="col-sm-6 col-md-3">
				<DateTimeField
					id="new-slot-end"
					label={$t('labels.ends_at')}
					bind:value={end}
					required
					errors={form.errors('ends_at')}
				/>
			</div>
		</div>
		{#if form.error && Object.keys(form.violations).length === 0}
			<div class="alert alert-danger" role="alert">{errorMessage(form.error, $t)}</div>
		{/if}
		{#if form.otherErrors(['booth_id', 'starts_at', 'ends_at']).length}
			<div class="alert alert-danger" role="alert">
				{#each form.otherErrors(['booth_id', 'starts_at', 'ends_at']) as violation, index (index)}
					<div>{$t(violation.message, violation.params)}</div>
				{/each}
			</div>
		{/if}
		<button type="submit" class="btn btn-primary" disabled={form.submitting}>
			<i class="fas fa-floppy-disk" aria-hidden="true"></i>
			{$t('calendar.new_slot.submit')}
		</button>
	</form>
</details>
