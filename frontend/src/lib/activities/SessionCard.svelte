<script lang="ts">
	/** Une séance que j'anime : quand, où, où en sont les inscriptions (FS PROP-09). */
	import { _, locale } from 'svelte-i18n';
	import ItemCard from '#lib/account/ItemCard.svelte';
	import StatusTag from '#lib/account/StatusTag.svelte';
	import type { HostedSession } from '#lib/account/types.ts';
	import { when } from '#lib/account/when.ts';
	import { registrationSummary } from './session-text.ts';

	let { session }: { session: HostedSession } = $props();
</script>

<ItemCard
	title={session.title}
	to={`/account/sessions/${session.id}`}
	testid="hosted-session"
	id={session.id}
>
	{#snippet tags()}
		{#if session.status === 'cancelled'}
			<StatusTag tone="error" label={$_('activities.session.status.cancelled')} />
		{/if}
		{#if !session.eventAvailable}
			<StatusTag tone="neutral" label={$_('account.eventUnavailable')} />
		{/if}
	{/snippet}
	<p>{when(session, $locale ?? 'fr')} · {session.locationFullName}</p>
	<p class="meta">
		{session.eventName}
		{#if session.status === 'planned'}· {registrationSummary(session, $_)}{/if}
	</p>
</ItemCard>
