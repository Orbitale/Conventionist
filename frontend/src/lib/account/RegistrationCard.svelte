<script lang="ts">
	/** Une de mes inscriptions (FS INS-06). */
	import { _, locale } from 'svelte-i18n';
	import { toneOf } from '#lib/activities/status.ts';
	import ItemCard from './ItemCard.svelte';
	import StatusTag from './StatusTag.svelte';
	import type { MyRegistration } from './types.ts';
	import { when } from './when.ts';

	let { registration, showEvent = false }: { registration: MyRegistration; showEvent?: boolean } =
		$props();
</script>

<ItemCard
	title={registration.sessionTitle}
	to={`/account/registrations/${registration.id}`}
	accent={registration.status === 'cancelled_by_organizer'}
	testid="registration"
	id={registration.id}
>
	{#snippet tags()}
		<StatusTag
			tone={toneOf(registration.status === 'cancelled' ? 'withdrawn' : registration.status)}
			label={$_(`account.registrations.status.${registration.status}`)}
		/>
		{#if !registration.eventAvailable}
			<StatusTag tone="neutral" label={$_('account.eventUnavailable')} />
		{/if}
	{/snippet}
	<p>{when(registration, $locale ?? 'fr')} · {registration.locationFullName}</p>
	<p class="meta">
		{#if showEvent}{registration.eventName} ·{/if}
		{$_('account.registrations.party', {
			values: { name: registration.name, count: registration.partySize }
		})}
	</p>
	{#if registration.cancellationReason}<p>{registration.cancellationReason}</p>{/if}
</ItemCard>
