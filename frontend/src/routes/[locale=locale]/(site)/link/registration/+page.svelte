<script lang="ts">
	/** Gérer une inscription depuis le lien de l'e-mail : effectif, annulation (FS INS-05, INS-07). */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		cancelRegistrationByLink,
		updateRegistrationByLink,
		viewRegistrationByLink
	} from '#lib/api/generated/endpoints/registration/registration.ts';
	import { submitting } from '#lib/site/errors.ts';
	import { createLinkPage } from '#lib/site/link.svelte.ts';
	import LinkFrame from '#lib/site/LinkFrame.svelte';
	import RegistrationEdit from '#lib/site/RegistrationEdit.svelte';
	import RegistrationSummary from '#lib/site/RegistrationSummary.svelte';
	import type { RegistrationByLink } from '#lib/site/types.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { confirm, notifySuccess } from '#lib/ui/feedback.svelte.ts';

	const link = createLinkPage((token) => api(viewRegistrationByLink({ token })));

	async function cancel(registration: RegistrationByLink) {
		const accepted = await confirm({
			title: $_('public.manage.cancelTitle'),
			message: $_('public.manage.cancelMessage', {
				values: { title: registration.sessionTitle, count: registration.partySize }
			}),
			confirmLabel: $_('public.manage.cancel'),
			cancelLabel: $_('public.manage.keep'),
			danger: true
		});
		if (!accepted) return;
		if (await link.run((token) => api(cancelRegistrationByLink({ token }))))
			notifySuccess($_('public.manage.cancelled'));
	}
</script>

<LinkFrame
	{link}
	title={$_('public.manage.title')}
	recover={{ to: '/registrations', label: $_('public.recover.title') }}
>
	{#snippet children(registration)}
		<RegistrationSummary {registration} />
		{#if registration.editable && registration.status === 'confirmed'}
			<h2>{$_('public.manage.edit')}</h2>
			<RegistrationEdit
				{registration}
				seatsLeft={registration.seatsLeft}
				save={async (input) => {
					const token = link.token ?? '';
					link.set(await submitting(api(updateRegistrationByLink({ token, ...input }))));
					notifySuccess($_('public.manage.saved'));
				}}
			/>
			<h2>{$_('public.manage.cancelHeading')}</h2>
			<p>{$_('public.manage.cancelHelp')}</p>
			<ActionButton
				kind="danger-tertiary"
				loading={link.busy}
				onclick={() => void cancel(registration)}
				testid="cancel-registration"
			>
				{$_('public.manage.cancel')}
			</ActionButton>
		{:else if registration.status === 'confirmed'}
			<p>{$_('public.manage.locked')}</p>
		{/if}
	{/snippet}
</LinkFrame>

<style>
	h2 {
		margin: 2rem 0 1rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	p {
		max-width: 44rem;
		margin-bottom: 1rem;
	}
</style>
