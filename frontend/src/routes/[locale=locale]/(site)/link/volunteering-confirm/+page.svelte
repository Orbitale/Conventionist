<script lang="ts">
	/** Confirmer une candidature bénévole depuis l'e-mail (FS BEN-05). */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		confirmVolunteeringByLink,
		viewVolunteeringByLink
	} from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { createLinkPage } from '#lib/site/link.svelte.ts';
	import LinkFrame from '#lib/site/LinkFrame.svelte';
	import Panel from '#lib/site/Panel.svelte';
	import VolunteeringSummary from '#lib/site/VolunteeringSummary.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';

	const link = createLinkPage((token) => api(viewVolunteeringByLink({ token })));
	let justConfirmed = $state(false);

	async function confirm() {
		justConfirmed = await link.run((token) => api(confirmVolunteeringByLink({ token })));
	}
</script>

<LinkFrame {link} title={$_('public.volunteering.confirmTitle')}>
	{#snippet children(volunteer)}
		{#if volunteer.status === 'pending_confirmation'}
			<p>{$_('public.volunteering.confirmText')}</p>
		{:else if volunteer.status === 'pending' || volunteer.status === 'accepted'}
			<Panel
				title={$_('public.volunteering.confirmed')}
				tone="success"
				focus={justConfirmed}
				testid="volunteering-confirmed"
			>
				<p>{$_('public.volunteering.confirmedText')}</p>
			</Panel>
		{:else}
			<!-- Retirée ou non retenue : jamais de message de succès. -->
			<Panel title={$_('public.volunteering.notActive')} testid="volunteering-not-active">
				<p>{$_(`public.volunteering.status.${volunteer.status}`)}</p>
			</Panel>
		{/if}
		<VolunteeringSummary {volunteer} />
		{#if volunteer.status === 'pending_confirmation'}
			<ActionButton loading={link.busy} onclick={() => void confirm()} testid="confirm">
				{$_('public.volunteering.confirmSubmit')}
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
