<script lang="ts">
	/**
	 * Confirmer une inscription depuis l'e-mail (FS INS-03). L'ouverture ne confirme rien : les
	 * messageries ouvrent parfois les liens toutes seules. Il faut appuyer sur le bouton.
	 */
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		confirmRegistrationByLink,
		viewRegistrationByLink
	} from '#lib/api/generated/endpoints/registration/registration.ts';
	import { formatDateTime } from '#lib/i18n/format.ts';
	import { createLinkPage } from '#lib/site/link.svelte.ts';
	import LinkFrame from '#lib/site/LinkFrame.svelte';
	import Panel from '#lib/site/Panel.svelte';
	import RegistrationSummary from '#lib/site/RegistrationSummary.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';

	const link = createLinkPage((token) => api(viewRegistrationByLink({ token })));
	let justConfirmed = $state(false);

	async function confirm() {
		justConfirmed = await link.run((token) => api(confirmRegistrationByLink({ token })));
	}
</script>

<LinkFrame
	{link}
	title={$_('public.confirm.title')}
	recover={{ to: '/registrations', label: $_('public.recover.title') }}
>
	{#snippet children(registration)}
		{#if registration.status === 'confirmed'}
			<Panel
				title={$_('public.confirm.done')}
				tone="success"
				focus={justConfirmed}
				testid="registration-confirmed"
			>
				<p>{$_('public.confirm.doneText')}</p>
			</Panel>
		{:else if registration.status === 'pending'}
			<p>{$_('public.confirm.text')}</p>
		{/if}
		<RegistrationSummary {registration} />
		{#if registration.status === 'pending'}
			{#if registration.confirmBefore}
				<p class="delay">
					{$_('public.confirm.before', {
						values: {
							time: formatDateTime(
								registration.confirmBefore,
								$locale ?? 'fr',
								registration.timezone,
								{ dateStyle: 'medium', timeStyle: 'short' }
							)
						}
					})}
				</p>
			{/if}
			<ActionButton loading={link.busy} onclick={() => void confirm()} testid="confirm">
				{$_('public.confirm.submit')}
			</ActionButton>
		{/if}
	{/snippet}
</LinkFrame>

<style>
	p {
		max-width: 44rem;
		margin-bottom: 1rem;
	}
</style>
