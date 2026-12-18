<script lang="ts" module>
	export type PartyValues = { name: string; partySize: number | null; companions: string[] };

	/** Noms des accompagnants réellement saisis, dans la limite de l'effectif. */
	export function companionNames(values: PartyValues): string[] {
		return values.companions
			.slice(0, Math.max(0, (values.partySize ?? 1) - 1))
			.map((name) => name.trim())
			.filter(Boolean);
	}
</script>

<script lang="ts" generics="T extends PartyValues & FormValues">
	/** Nom, nombre de places et noms facultatifs des accompagnants (INS-02, INS-03). */
	import { NumberInput, TextInput } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import type { FormController, FormValues } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	let {
		form,
		max,
		seatsHelp = ''
	}: {
		form: FormController<T>;
		/** Taille maximale d'un groupe pour cette séance. */
		max: number;
		seatsHelp?: string;
	} = $props();

	const uid = $props.id();
	const sizeId = `${uid}-party`;
	const companionsId = `${uid}-companion`;
	const sizeError = $derived(form.errorFor('partySize'));
	const companionsError = $derived(form.errorFor('companions'));
	const extra = $derived(Math.min(Math.max(0, (form.values.partySize ?? 1) - 1), max - 1));

	$effect(() => form.registerField('partySize', { label: $_('public.party.size'), id: sizeId }));
	$effect(() =>
		form.registerField('companions', {
			label: $_('public.party.companions'),
			id: `${companionsId}-0`
		})
	);

	function setCompanion(index: number, value: unknown) {
		const names = Array.from(
			{ length: Math.max(index + 1, form.values.companions.length) },
			(_unused, position) => form.values.companions[position] ?? ''
		);
		names[index] = String(value ?? '');
		form.values.companions = names;
	}
</script>

<TextField
	{form}
	name="name"
	label={$_('public.party.name')}
	help={$_('public.party.nameHelp')}
	autocomplete="name"
	maxlength={LIMITS.name}
	required
/>

<div class="size" data-testid="party-size">
	<NumberInput
		id={sizeId}
		labelText={$_('public.party.size')}
		helperText={[$_('public.party.sizeHelp', { values: { max } }), seatsHelp]
			.filter(Boolean)
			.join(' ')}
		min={1}
		{max}
		size="xl"
		translateWithId={(id) =>
			id === 'increment' ? $_('public.party.increment') : $_('public.party.decrement')}
		invalid={sizeError !== undefined}
		invalidText={sizeError ?? ''}
		aria-describedby={sizeError ? `error-${sizeId}` : undefined}
		bind:value={
			() => form.values.partySize, (value: number | null) => (form.values.partySize = value)
		}
	/>
</div>

{#if extra > 0}
	<fieldset data-testid="companions">
		<legend>{$_('public.party.companions')} {$_('ui.form.optional')}</legend>
		<p>{$_('public.party.companionsHelp')}</p>
		{#each { length: extra }, index (index)}
			<TextInput
				id={`${companionsId}-${index}`}
				labelText={$_('public.party.companion', { values: { number: index + 2 } })}
				maxlength={LIMITS.name}
				autocomplete="off"
				invalid={index === 0 && companionsError !== undefined}
				invalidText={companionsError ?? ''}
				bind:value={
					() => form.values.companions[index] ?? '',
					(value: string | number | null) => setCompanion(index, value)
				}
			/>
		{/each}
	</fieldset>
{/if}

<style>
	.size {
		max-width: 22rem;
	}
	fieldset {
		display: grid;
		gap: 1rem;
		margin: 0;
		padding: 1rem;
		border: 1px solid var(--cds-border-subtle, #e0e0e0);
	}
	legend {
		padding-inline: 0.25rem;
		font-weight: 600;
	}
	fieldset p {
		margin: 0;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
</style>
