<script lang="ts">
	import { newBooth, type BoothNode } from '#lib/admin/layout.ts';
	import { confirm } from '#lib/confirm.svelte.ts';
	import CheckboxField from '#lib/components/fields/CheckboxField.svelte';
	import EquipmentField from '#lib/components/fields/EquipmentField.svelte';
	import NumberField from '#lib/components/fields/NumberField.svelte';
	import TextField from '#lib/components/fields/TextField.svelte';
	import type { FormState } from '#lib/forms.svelte.ts';
	import { t } from '#lib/i18n/index.ts';

	interface Props {
		booths: BoothNode[];
		form: FormState;
		/** Violation path prefix (`floors.0.rooms.1.`). */
		path: string;
		idPrefix: string;
		onchange?: () => void;
	}

	let { booths = $bindable(), form, path, idPrefix, onchange = () => {} }: Props = $props();

	function add() {
		booths.push(newBooth());
		onchange();
	}

	async function remove(index: number) {
		const booth = booths[index];
		if (booth.id && !(await confirm($t('admin.layout.remove_confirm', { name: booth.name })))) {
			return;
		}
		booths.splice(index, 1);
		onchange();
	}
</script>

<div class="ms-2 ms-md-3 ps-2 ps-md-3 border-start">
	{#each booths as booth, index (booth.key)}
		{@const prefix = `${path}booths.${index}.`}
		{@const id = `${idPrefix}-b${booth.key}`}
		<div class="card mb-2">
			<div class="card-body p-2 p-md-3">
				<div class="d-flex align-items-start gap-2">
					<i
						class="fas fa-person-booth text-body-secondary mt-2 d-none d-sm-inline"
						aria-hidden="true"
					></i>
					<div class="flex-grow-1" style="min-width: 0">
						<div class="row g-2">
							<div class="col-md-7">
								<TextField
									id="{id}-name"
									label={$t('labels.booth_name')}
									bind:value={booth.name}
									required
									errors={form.errors(`${prefix}name`)}
								/>
							</div>
							<div class="col-md-5">
								<NumberField
									id="{id}-max"
									label={$t('labels.max_number_of_participants')}
									bind:value={booth.max_number_of_participants}
									min={0}
									errors={form.errors(`${prefix}max_number_of_participants`)}
								/>
							</div>
						</div>
						<CheckboxField
							id="{id}-allow"
							label={$t('labels.allow_attendee_registration')}
							bind:checked={booth.allow_attendee_registration}
						/>
						<EquipmentField
							id="{id}-equipment"
							label={$t('labels.available_equipment')}
							bind:value={booth.available_equipment}
							errors={form.errors(`${prefix}available_equipment`)}
						/>
					</div>
					<button
						type="button"
						class="btn btn-sm btn-outline-danger"
						aria-label={$t('admin.layout.remove_booth', { name: booth.name })}
						onclick={() => remove(index)}
					>
						<i class="fas fa-trash" aria-hidden="true"></i>
					</button>
				</div>
			</div>
		</div>
	{/each}
	<button type="button" class="btn btn-sm btn-outline-secondary mb-2" onclick={add}>
		<i class="fas fa-plus" aria-hidden="true"></i>
		{$t('admin.layout.add_booth')}
	</button>
</div>
