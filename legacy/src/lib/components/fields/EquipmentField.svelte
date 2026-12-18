<script lang="ts">
	import { untrack } from 'svelte';
	import { t } from '#lib/i18n/index.ts';
	import type { Equipment, Violation } from '#lib/types.ts';
	import FieldFeedback from './FieldFeedback.svelte';
	import { describedBy } from './describedby.ts';
	import { toEquipment, toRows, type EquipmentRow } from './equipment.ts';

	interface Props {
		id: string;
		label: string;
		value: Equipment;
		help?: string;
		errors?: Violation[];
	}

	let { id, label, value = $bindable(), help, errors = [] }: Props = $props();

	// Port of the legacy `EquipmentField` collection widget (ADM-022).
	let rows: EquipmentRow[] = $state(untrack(() => toRows(value)));

	function sync() {
		value = toEquipment(rows);
	}

	function add() {
		rows.push({ name: '', quantity: 1 });
	}

	function remove(index: number) {
		rows.splice(index, 1);
		sync();
	}
</script>

<fieldset class="mb-3" aria-describedby={describedBy(id, errors, help)}>
	<!-- `float-none`: Bootstrap floats legends; below `sm` the hidden header did not clear it and the rows were squeezed beside it (SA-11). -->
	<legend class="form-label fs-6 mb-2 float-none">{label}</legend>
	{#if rows.length}
		<div class="d-none d-sm-flex gap-2 small text-body-secondary mb-1">
			<span class="flex-grow-1">{$t('equipment.name')}</span>
			<span style="width: 5.5rem">{$t('equipment.quantity')}</span>
			<span style="width: 2.5rem"></span>
		</div>
	{/if}
	{#each rows as row, index (index)}
		<div class="d-flex gap-2 mb-2">
			<input
				id="{id}-name-{index}"
				type="text"
				class="form-control flex-grow-1"
				style="min-width: 0"
				placeholder={$t('equipment.name')}
				aria-label="{$t('equipment.name')} {index + 1}"
				maxlength="255"
				bind:value={row.name}
				oninput={sync}
			/>
			<input
				id="{id}-quantity-{index}"
				type="number"
				class="form-control flex-shrink-0"
				style="width: 5.5rem"
				min="0"
				step="1"
				aria-label="{$t('equipment.quantity')} {index + 1}"
				bind:value={row.quantity}
				oninput={sync}
			/>
			<button
				type="button"
				class="btn btn-outline-danger"
				aria-label="{$t('labels.remove')} {row.name || index + 1}"
				onclick={() => remove(index)}
			>
				<i class="fas fa-trash" aria-hidden="true"></i>
			</button>
		</div>
	{/each}
	<button type="button" class="btn btn-sm btn-outline-secondary" onclick={add}>
		<i class="fas fa-plus" aria-hidden="true"></i>
		{$t('equipment.add')}
	</button>
	<FieldFeedback {id} {errors} {help} />
</fieldset>
