<script lang="ts">
	/**
	 * Réglages d'un emplacement (FS LIEU-05), dans le panneau latéral de l'agencement : nom,
	 * capacité indicative, notes d'accessibilité, matériel disponible (nom, quantité).
	 */
	import { TextInput } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { updateLocation } from '#lib/api/generated/endpoints/venue/venue.ts';
	import type { LocationNodeJsonld } from '#lib/api/generated/model/index.ts';
	import { network } from '#lib/offline/network.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	let {
		node,
		onsaved,
		onreload
	}: {
		node: LocationNodeJsonld;
		onsaved: () => void | Promise<void>;
		/** Relit l'arbre après `stale_object`. */
		onreload: () => void | Promise<void>;
	} = $props();

	const uid = $props.id();
	type Values = {
		name: string;
		capacity: number | null;
		accessibilityNotes: string;
		equipment: Array<{ name: string; quantity: number | null }>;
	};
	const toValues = (source: LocationNodeJsonld): Values => ({
		name: source.name,
		capacity: source.capacity ?? null,
		accessibilityNotes: source.accessibilityNotes ?? '',
		equipment: source.equipment.map((item) => ({ name: item.name, quantity: item.quantity }))
	});

	const form = createForm({
		// svelte-ignore state_referenced_locally
		initial: toValues(node),
		validate: ({ name, capacity, equipment }) => ({
			name: name.trim() === '' ? $_('venues.locations.nameRequired') : undefined,
			capacity:
				capacity !== null && (!Number.isInteger(capacity) || capacity < 0 || capacity > 1_000_000)
					? $_('venues.locations.capacityInvalid')
					: undefined,
			equipment: equipment.some(
				(item) =>
					item.name.trim() === '' ||
					item.quantity === null ||
					!Number.isInteger(item.quantity) ||
					item.quantity < 1 ||
					item.quantity > 9999
			)
				? $_('venues.locations.equipmentInvalid')
				: undefined
		}),
		// La version envoyée est celle de l'arbre : un déplacement entre-temps l'a fait avancer.
		submit: (values) =>
			api(
				updateLocation(node.id, {
					name: values.name.trim(),
					version: node.version,
					capacity: values.capacity,
					accessibilityNotes: values.accessibilityNotes.trim() || null,
					equipment: values.equipment.map((item) => ({
						name: item.name.trim(),
						quantity: item.quantity ?? 1
					}))
				})
			),
		onSuccess: async (saved) => {
			notifySuccess($_('venues.locations.saved', { values: { name: saved.name } }));
			form.reset(toValues(saved));
			await onsaved();
		}
	});

	async function reload() {
		await onreload();
		form.reset(toValues(node));
	}

	$effect(() =>
		form.registerField('equipment', {
			label: $_('venues.locations.equipment'),
			id: `${uid}-equipment`
		})
	);
	const equipmentError = $derived(form.errorFor('equipment'));
</script>

<Form
	{form}
	label={$_('venues.locations.settingsOf', { values: { name: node.name } })}
	onreload={reload}
>
	<TextField
		{form}
		name="name"
		label={$_('venues.locations.name')}
		maxlength={LIMITS.name}
		required
	/>
	<TextField
		{form}
		name="capacity"
		type="number"
		label={$_('venues.locations.capacity')}
		help={$_('venues.locations.capacityHelp')}
	/>
	<TextField
		{form}
		name="accessibilityNotes"
		label={$_('venues.locations.accessibilityNotes')}
		multiline
		rows={3}
		maxlength={LIMITS.text}
	/>
	<fieldset
		id="{uid}-equipment"
		tabindex="-1"
		aria-describedby={equipmentError ? `${uid}-equipment-error` : undefined}
	>
		<legend class="bx--label">{$_('venues.locations.equipment')}</legend>
		{#each form.values.equipment as item, index (index)}
			<div class="equipment" data-testid="equipment-row">
				<TextInput
					id="{uid}-equipment-{index}-name"
					size="sm"
					labelText={$_('venues.locations.equipmentName', { values: { index: index + 1 } })}
					maxlength={LIMITS.name}
					bind:value={item.name}
				/>
				<TextInput
					id="{uid}-equipment-{index}-quantity"
					size="sm"
					type="number"
					labelText={$_('venues.locations.equipmentQuantity')}
					bind:value={
						() => (item.quantity === null ? '' : String(item.quantity)),
						(value) => (item.quantity = value === '' || value == null ? null : Number(value))
					}
				/>
				<ActionButton
					kind="ghost"
					size="small"
					write={false}
					disabled={!network.online}
					onclick={() => form.values.equipment.splice(index, 1)}
				>
					{$_('venues.locations.equipmentRemove')}<span class="bx--visually-hidden">
						&nbsp;{item.name || index + 1}
					</span>
				</ActionButton>
			</div>
		{/each}
		{#if equipmentError}
			<p id="{uid}-equipment-error" class="error" role="alert">{equipmentError}</p>
		{/if}
		<ActionButton
			kind="tertiary"
			size="small"
			write={false}
			disabled={!network.online || form.values.equipment.length >= 50}
			onclick={() => form.values.equipment.push({ name: '', quantity: 1 })}
			testid="equipment-add"
		>
			{$_('venues.locations.equipmentAdd')}
		</ActionButton>
	</fieldset>
</Form>

<style>
	fieldset {
		margin: 0;
		padding: 0;
		border: 0;
	}
	fieldset:focus {
		outline: none;
	}
	.equipment {
		display: grid;
		grid-template-columns: minmax(0, 2fr) minmax(4.5rem, 1fr) auto;
		gap: 0.5rem;
		align-items: end;
		margin-bottom: 0.5rem;
	}
	.error {
		margin: 0.25rem 0;
		color: var(--cds-text-error, #da1e28);
		font-size: 0.75rem;
	}
</style>
