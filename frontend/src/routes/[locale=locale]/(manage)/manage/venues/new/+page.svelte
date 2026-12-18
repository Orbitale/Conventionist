<script lang="ts">
	/**
	 * Créer un lieu (FS LIEU-02), en trois étapes : (1) nom et adresse — le lieu est créé et son
	 * auteur en devient le premier gestionnaire (ROL-02) ; (2) facultatif : inviter des
	 * co-gestionnaires (ROL-04) ; (3) ouverture de l'agencement.
	 */
	import { ProgressIndicator, ProgressStep } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { createVenue } from '#lib/api/generated/endpoints/venue/venue.ts';
	import type { VenueForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { localizePath } from '#lib/i18n/index.ts';
	import RequireRight from '#lib/session/RequireRight.svelte';
	import { loadSession } from '#lib/session/session.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import Page from '#lib/ui/Page.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import MembersPanel from '#lib/venues/MembersPanel.svelte';

	let created = $state<VenueForManagerJsonld>();

	const form = createForm({
		initial: { name: '', address: '', city: '' },
		validate: ({ name, address }) => ({
			name: name.trim() === '' ? $_('venues.form.nameRequired') : undefined,
			address: address.trim() === '' ? $_('venues.form.addressRequired') : undefined
		}),
		submit: ({ name, address, city }) =>
			api(createVenue({ name: name.trim(), address: address.trim(), city: city.trim() || null })),
		onSuccess: async (venue) => {
			created = venue;
			notifySuccess($_('venues.create.created', { values: { name: venue.name } }));
			// Le compte gère désormais un lieu : le menu suit.
			await loadSession(true).catch(() => undefined);
			document.getElementById('venue-step-2')?.focus();
		}
	});

	function openLayout() {
		if (!created) return;
		// eslint-disable-next-line svelte/no-navigation-without-resolve -- chemin préfixé par la langue
		void goto(localizePath(page.params.locale ?? 'fr', `/manage/venues/${created.id}/locations`));
	}
</script>

<RequireRight right="venues.create">
	<Page
		title={$_('venues.create.title')}
		breadcrumb={[
			{ label: $_('venues.list.title'), to: '/manage/venues' },
			{ label: $_('venues.create.title') }
		]}
	>
		<ProgressIndicator currentIndex={created ? 1 : 0} spaceEqually preventChangeOnClick>
			<ProgressStep complete={Boolean(created)} label={$_('venues.create.step1')} />
			<ProgressStep label={$_('venues.create.step2')} />
			<ProgressStep label={$_('venues.create.step3')} />
		</ProgressIndicator>

		{#if !created}
			<section aria-labelledby="venue-step-1">
				<h2 id="venue-step-1">{$_('venues.create.step1')}</h2>
				<Form {form} submitLabel={$_('venues.create.submit')}>
					<TextField
						{form}
						name="name"
						label={$_('venues.form.name')}
						maxlength={LIMITS.name}
						required
					/>
					<TextField
						{form}
						name="address"
						label={$_('venues.form.address')}
						multiline
						rows={2}
						maxlength={LIMITS.line}
						required
					/>
					<TextField {form} name="city" label={$_('venues.form.city')} maxlength={LIMITS.name} />
				</Form>
			</section>
		{:else}
			<section aria-labelledby="venue-step-2">
				<h2 id="venue-step-2" tabindex="-1">{$_('venues.create.step2')}</h2>
				<p class="hint">{$_('venues.create.step2Help', { values: { name: created.name } })}</p>
				<MembersPanel venueId={created.id} venueName={created.name} kind="manager" />
				<div class="next">
					<ActionButton write={false} onclick={openLayout} testid="venue-open-layout">
						{$_('venues.create.openLayout')}
					</ActionButton>
				</div>
			</section>
		{/if}
	</Page>
</RequireRight>

<style>
	section {
		margin-top: 2rem;
	}
	h2 {
		margin-bottom: 0.75rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	h2:focus {
		outline: none;
	}
	.hint {
		max-width: 44rem;
		color: var(--cds-text-secondary, #525252);
	}
	.next {
		margin-top: 2rem;
	}
</style>
