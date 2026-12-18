<script lang="ts">
	/**
	 * Sélecteur date-heure DANS LE FUSEAU DE L'ÉVÈNEMENT (FS RT-01), quel que soit celui de
	 * l'appareil. La valeur échangée est un ISO 8601 avec le décalage du fuseau de l'évènement
	 * (`2027-03-28T01:30:00+01:00`), ou `''`.
	 *
	 * - heure inexistante (passage à l'heure d'été) : refusée, avec un message ;
	 * - heure ambiguë (heure répétée) : l'interface demande de choisir l'occurrence, y compris pour une
	 *   valeur préremplie ou déjà enregistrée ;
	 * - fuseau de l'appareil différent : un rappel est affiché.
	 *
	 * Champ natif `datetime-local` : clavier, lecteurs d'écran et sélecteurs des téléphones.
	 * Avec un formulaire : `<DateTimeField bind:value={form.values.startsAt} error={form.errorFor('startsAt')} …/>`.
	 */
	import { _ } from 'svelte-i18n';
	import {
		deviceTimeZone,
		occurrencesOf,
		parseLocalInput,
		resolveZoned,
		toLocalInput,
		type ZonedResolution
	} from './event-time.ts';
	import OccurrenceChoice from './OccurrenceChoice.svelte';

	let {
		value = $bindable(''),
		timeZone,
		label,
		help = '',
		error = undefined,
		required = false,
		disabled = false,
		id = undefined,
		name = undefined
	}: {
		value?: string;
		/** Fuseau IANA de l'évènement, par exemple `Europe/Paris`. */
		timeZone: string;
		label: string;
		help?: string;
		/** Erreur venue du formulaire (violation de l'API). */
		error?: string;
		required?: boolean;
		disabled?: boolean;
		id?: string;
		name?: string;
	} = $props();

	const uid = $props.id();
	const inputId = $derived(id ?? `${uid}-datetime`);

	// Ce que la personne a saisi ; resynchronisé quand la valeur change de l'extérieur.
	let local = $state('');
	let resolution = $state<ZonedResolution | { kind: 'empty' } | { kind: 'invalid' }>({
		kind: 'empty'
	});
	let lastEmitted: string | undefined;

	$effect(() => {
		if (value === lastEmitted) return;
		lastEmitted = value;
		local = toLocalInput(value, timeZone);
		const options = occurrencesOf(value, timeZone);
		resolution = options
			? { kind: 'ambiguous', options }
			: value === ''
				? { kind: 'empty' }
				: { kind: 'ok', iso: value };
	});

	function emit(next: string) {
		lastEmitted = next;
		value = next;
	}

	function oninput(event: Event) {
		local = (event.currentTarget as HTMLInputElement).value;
		if (local === '') {
			resolution = { kind: 'empty' };
			emit('');
			return;
		}
		const parts = parseLocalInput(local);
		if (!parts) {
			resolution = { kind: 'invalid' };
			emit('');
			return;
		}
		resolution = resolveZoned(parts, timeZone);
		// Heure ambiguë : rien n'est émis tant que l'occurrence n'est pas choisie.
		emit(resolution.kind === 'ok' ? resolution.iso : '');
	}

	const differsFromDevice = $derived(deviceTimeZone() !== timeZone);
	const ownError = $derived(
		resolution.kind === 'nonexistent'
			? $_('ui.datetime.nonexistent', { values: { timeZone } })
			: resolution.kind === 'invalid'
				? $_('ui.datetime.invalid')
				: undefined
	);
	const shownError = $derived(ownError ?? error);
	const describedBy = $derived(
		[`${inputId}-zone`, help ? `${inputId}-help` : '', shownError ? `${inputId}-error` : '']
			.filter(Boolean)
			.join(' ')
	);
</script>

<div class="bx--form-item datetime-field" data-testid="datetime-field">
	<label class="bx--label" for={inputId}>
		{required ? label : `${label} ${$_('ui.form.optional')}`}
	</label>
	<input
		id={inputId}
		{name}
		type="datetime-local"
		class={['bx--text-input', { 'bx--text-input--invalid': shownError !== undefined }]}
		value={local}
		{required}
		{disabled}
		aria-required={required}
		aria-invalid={shownError !== undefined}
		aria-describedby={describedBy}
		{oninput}
	/>
	<p class="bx--form__helper-text" id={`${inputId}-zone`} data-testid="datetime-zone">
		{$_('ui.datetime.zone', { values: { timeZone } })}
		{#if differsFromDevice}
			{$_('ui.datetime.deviceDiffers', { values: { deviceTimeZone: deviceTimeZone() } })}
		{/if}
	</p>
	{#if help}<p class="bx--form__helper-text" id={`${inputId}-help`}>{help}</p>{/if}
	{#if shownError}
		<p class="bx--form-requirement error" id={`${inputId}-error`} role="alert">{shownError}</p>
	{/if}

	{#if resolution.kind === 'ambiguous'}
		<OccurrenceChoice
			options={resolution.options}
			selected={value}
			onselect={(option) => emit(option)}
		/>
	{/if}
</div>

<style>
	.datetime-field {
		align-items: stretch;
	}
	input[type='datetime-local'] {
		max-width: 20rem;
		min-height: 2.5rem;
		color-scheme: inherit;
	}
	.error {
		display: block;
		max-height: none;
		color: var(--cds-text-error, #da1e28);
	}
</style>
