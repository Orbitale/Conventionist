<script lang="ts">
	import { newFloor, type FloorNode } from '#lib/admin/layout.ts';
	import { confirm } from '#lib/confirm.svelte.ts';
	import TextField from '#lib/components/fields/TextField.svelte';
	import type { FormState } from '#lib/forms.svelte.ts';
	import { t } from '#lib/i18n/index.ts';
	import LayoutRooms from './LayoutRooms.svelte';

	interface Props {
		floors: FloorNode[];
		form: FormState;
		onchange?: () => void;
	}

	let { floors = $bindable(), form, onchange = () => {} }: Props = $props();

	function add() {
		floors.push(newFloor());
		onchange();
	}

	async function remove(index: number) {
		const floor = floors[index];
		if (floor.id && !(await confirm($t('admin.layout.remove_confirm', { name: floor.name })))) {
			return;
		}
		floors.splice(index, 1);
		onchange();
	}
</script>

{#each floors as floor, index (floor.key)}
	{@const prefix = `floors.${index}.`}
	{@const id = `layout-f${floor.key}`}
	<div class="card mb-3">
		<div class="card-body p-2 p-sm-3">
			<div class="d-flex align-items-start gap-2">
				<i class="fas fa-layer-group text-body-secondary mt-2 d-none d-sm-inline" aria-hidden="true"
				></i>
				<div class="flex-grow-1" style="min-width: 0">
					<TextField
						id="{id}-name"
						label={$t('labels.floor_name')}
						bind:value={floor.name}
						required
						errors={form.errors(`${prefix}name`)}
					/>
				</div>
				<button
					type="button"
					class="btn btn-sm btn-outline-danger mt-4"
					aria-label={$t('admin.layout.remove_floor', { name: floor.name })}
					onclick={() => remove(index)}
				>
					<i class="fas fa-trash" aria-hidden="true"></i>
				</button>
			</div>
			<LayoutRooms bind:rooms={floor.rooms} {form} path={prefix} idPrefix={id} {onchange} />
		</div>
	</div>
{/each}
<button type="button" class="btn btn-outline-secondary" onclick={add}>
	<i class="fas fa-plus" aria-hidden="true"></i>
	{$t('admin.layout.add_floor')}
</button>
