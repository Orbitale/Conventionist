<script lang="ts">
	/**
	 * Informations d'un lieu (FS LIEU-03) : nom, adresse, coordonnées publiques, informations
	 * d'accès et d'accessibilité (texte brut). Verrou optimiste : `stale_object` propose de recharger.
	 */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { getVenue, updateVenue } from '#lib/api/generated/endpoints/venue/venue.ts';
	import type { VenueForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { notifyError, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	let {
		venue,
		onsaved = undefined
	}: {
		venue: VenueForManagerJsonld;
		onsaved?: (venue: VenueForManagerJsonld) => void | Promise<void>;
	} = $props();

	const toValues = (source: VenueForManagerJsonld) => ({
		name: source.name,
		address: source.address,
		city: source.city ?? '',
		contactDetails: source.contactDetails ?? '',
		accessInfo: source.accessInfo ?? '',
		accessibilityInfo: source.accessibilityInfo ?? '',
		version: source.version
	});

	// svelte-ignore state_referenced_locally
	const venueId = venue.id;
	const form = createForm({
		// svelte-ignore state_referenced_locally
		initial: toValues(venue),
		validate: ({ name, address }) => ({
			name: name.trim() === '' ? $_('venues.form.nameRequired') : undefined,
			address: address.trim() === '' ? $_('venues.form.addressRequired') : undefined
		}),
		submit: (values) =>
			api(
				updateVenue(venueId, {
					name: values.name.trim(),
					address: values.address.trim(),
					city: values.city.trim() || null,
					contactDetails: values.contactDetails.trim() || null,
					accessInfo: values.accessInfo.trim() || null,
					accessibilityInfo: values.accessibilityInfo.trim() || null,
					version: values.version
				})
			),
		onSuccess: async (saved) => {
			notifySuccess($_('venues.form.saved', { values: { name: saved.name } }));
			form.reset(toValues(saved));
			await onsaved?.(saved);
		}
	});

	/** Après `stale_object` : repart de la version courante. */
	async function reload() {
		try {
			form.reset(toValues(await api(getVenue(venueId))));
		} catch (error) {
			notifyError(error);
		}
	}
</script>

<Form {form} label={$_('venues.info.title')} onreload={reload}>
	<TextField {form} name="name" label={$_('venues.form.name')} maxlength={LIMITS.name} required />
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
	<TextField
		{form}
		name="contactDetails"
		label={$_('venues.form.contactDetails')}
		help={$_('venues.form.contactDetailsHelp')}
		multiline
		rows={3}
		maxlength={LIMITS.text}
	/>
	<TextField
		{form}
		name="accessInfo"
		label={$_('venues.form.accessInfo')}
		help={$_('venues.form.accessInfoHelp')}
		multiline
		rows={3}
		maxlength={LIMITS.text}
	/>
	<TextField
		{form}
		name="accessibilityInfo"
		label={$_('venues.form.accessibilityInfo')}
		help={$_('venues.form.accessibilityInfoHelp')}
		multiline
		rows={3}
		maxlength={LIMITS.text}
	/>
</Form>
