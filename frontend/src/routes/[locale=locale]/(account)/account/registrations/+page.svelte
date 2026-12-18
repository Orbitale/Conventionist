<script lang="ts">
	/** Mes inscriptions (FS INS-06) : à venir puis passées, par évènement et par date. */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { listMyRegistrations } from '#lib/api/generated/endpoints/registration/registration.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import CardList from '#lib/account/CardList.svelte';
	import { allPages } from '#lib/account/pages.ts';
	import RegistrationCard from '#lib/account/RegistrationCard.svelte';
	import Section from '#lib/account/Section.svelte';
	import type { MyRegistration } from '#lib/account/types.ts';
	import LinkButton from '#lib/site/LinkButton.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const read = (period: 'upcoming' | 'past') =>
		allPages<MyRegistration>((params) => api(listMyRegistrations({ ...params, period })));
	const query = createQuery(async () => {
		const [upcoming, past] = await Promise.all([read('upcoming'), read('past')]);
		return { upcoming, past };
	});

	/** Regroupées par évènement, dans l'ordre reçu (chronologique). */
	function byEvent(registrations: readonly MyRegistration[]) {
		const groups: { id: string; name: string; items: MyRegistration[] }[] = [];
		for (const item of registrations) {
			const group = groups.find(({ id }) => id === item.eventId);
			if (group) group.items.push(item);
			else groups.push({ id: item.eventId, name: item.eventName, items: [item] });
		}
		return groups;
	}
</script>

<Page title={$_('account.registrations.title')} subtitle={$_('account.registrations.subtitle')}>
	<QueryView {query}>
		{#snippet children({ upcoming, past })}
			{#if upcoming.length === 0}
				<Section title={$_('account.registrations.upcoming')}>
					<p data-testid="no-registration">{$_('account.registrations.empty')}</p>
					<p class="action">
						<LinkButton to="/">{$_('account.home.browse')}</LinkButton>
					</p>
				</Section>
			{/if}
			{#each byEvent(upcoming) as group (group.id)}
				<Section title={group.name} testid="registrations-event">
					<CardList items={group.items} key={({ id }) => id}>
						{#snippet children(registration)}<RegistrationCard {registration} />{/snippet}
					</CardList>
				</Section>
			{/each}
			{#if past.length > 0}
				<Section title={$_('account.registrations.past')}>
					<CardList items={past} key={({ id }) => id} testid="past-registrations">
						{#snippet children(registration)}
							<RegistrationCard {registration} showEvent />
						{/snippet}
					</CardList>
				</Section>
			{/if}
		{/snippet}
	</QueryView>

	<Section title={$_('account.registrations.attachTitle')} testid="attach-registration">
		<p class="text">
			{$_('account.registrations.attachText', { values: { email: session.account?.email ?? '' } })}
		</p>
		<p class="text">{$_('account.registrations.attachOther')}</p>
		<p class="action">
			<LinkButton to="/registrations" kind="tertiary">
				{$_('account.registrations.recover')}
			</LinkButton>
		</p>
	</Section>
</Page>

<style>
	.text {
		max-width: 44rem;
		margin-bottom: 0.5rem;
	}
	.action {
		margin-top: 0.75rem;
	}
</style>
