<script lang="ts">
	/** Répondre à une demande d'animateur en créant un créneau (FS BENO-11). */
	import { Select, SelectItem, TextInput } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { fulfilVolunteerRequest } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import DateTimeField from '#lib/ui/time/DateTimeField.svelte';
	import FormModal from './FormModal.svelte';
	import { postOptions } from './options.ts';
	import type { HostRequest, Post, Team } from './types.ts';

	let {
		request,
		posts,
		teams,
		onclose,
		ondone
	}: {
		request: HostRequest;
		posts: readonly Post[];
		teams: readonly Team[];
		onclose: () => void;
		ondone: () => void | Promise<void>;
	} = $props();

	const uid = $props.id();
	const workspace = useEvent();
	const zone = workspace.summary.timezone;
	// svelte-ignore state_referenced_locally (valeurs de départ)
	let postId = $state(posts[0]?.id ?? '');
	// svelte-ignore state_referenced_locally (valeurs de départ)
	let startsAt = $state(request.startsAt);
	// svelte-ignore state_referenced_locally (valeurs de départ)
	let endsAt = $state(request.endsAt);
	// svelte-ignore state_referenced_locally (valeurs de départ)
	let count = $state<string | number>(request.count);
	const need = $derived(Number(count));
</script>

<FormModal
	heading={$_('volunteers.requests.fulfilTitle', { values: { title: request.sessionTitle } })}
	submitLabel={$_('volunteers.shift.create')}
	disabled={!postId || !startsAt || !endsAt || !Number.isInteger(need) || need < 1}
	submit={async () => {
		await api(
			fulfilVolunteerRequest(request.id, { postId, startsAt, endsAt, minVolunteers: need })
		);
		notifySuccess($_('volunteers.requests.fulfilled'));
		await ondone();
	}}
	{onclose}
	testid="fulfil-modal"
>
	{#if request.instructions}<p>« {request.instructions} »</p>{/if}
	<Select
		id="{uid}-post"
		labelText={$_('volunteers.shift.post')}
		bind:selected={() => postId, (value) => (postId = String(value))}
	>
		{#each postOptions(posts, teams) as option (option.value)}
			<SelectItem value={option.value} text={option.label} />
		{/each}
	</Select>
	<DateTimeField
		label={$_('volunteers.wishes.start')}
		timeZone={zone}
		bind:value={startsAt}
		required
	/>
	<DateTimeField label={$_('volunteers.wishes.end')} timeZone={zone} bind:value={endsAt} required />
	<TextInput
		id="{uid}-count"
		type="number"
		labelText={$_('volunteers.shift.min')}
		bind:value={() => String(count), (value) => (count = value ?? '')}
	/>
</FormModal>
