<script lang="ts">
	/**
	 * Coordonnées d'une personne, lues à la demande et seulement si le compte y a droit (SEC-30) :
	 * elles ne figurent jamais dans les listes.
	 */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { getVolunteerContact } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import type { VolunteerContactJsonld } from '#lib/api/generated/model/index.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { notifyError } from '#lib/ui/feedback.svelte.ts';

	let { personId, name }: { personId: string; name: string } = $props();

	let contact = $state.raw<VolunteerContactJsonld>();
	let busy = $state(false);

	async function show() {
		busy = true;
		try {
			contact = await api(getVolunteerContact(personId));
		} catch (error) {
			notifyError(error);
		} finally {
			busy = false;
		}
	}
</script>

<span role="status" class="contact">
	{#if contact}
		{#if contact.phone}<a href="tel:{contact.phone}">{contact.phone}</a>{/if}
		{#if contact.email}<a href="mailto:{contact.email}">{contact.email}</a>{/if}
		{#if !contact.phone && !contact.email}<span>{$_('volunteers.contact.none')}</span>{/if}
	{/if}
</span>
{#if !contact}
	<ActionButton
		kind="ghost"
		size="small"
		write={false}
		loading={busy}
		onclick={() => void show()}
		testid="contact-show"
	>
		{$_('volunteers.contact.show')}<span class="bx--visually-hidden">: {name}</span>
	</ActionButton>
{/if}

<style>
	.contact {
		display: inline-flex;
		flex-wrap: wrap;
		gap: 0 1rem;
		font-size: 0.875rem;
		overflow-wrap: anywhere;
	}
	.contact:empty {
		display: none;
	}
	a {
		color: var(--cds-link-primary, #0f62fe);
	}
</style>
