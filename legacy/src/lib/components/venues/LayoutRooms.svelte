<script lang="ts">
	import { newRoom, type RoomNode } from '#lib/admin/layout.ts';
	import { confirm } from '#lib/confirm.svelte.ts';
	import TextField from '#lib/components/fields/TextField.svelte';
	import type { FormState } from '#lib/forms.svelte.ts';
	import { t } from '#lib/i18n/index.ts';
	import LayoutBooths from './LayoutBooths.svelte';

	interface Props {
		rooms: RoomNode[];
		form: FormState;
		path: string;
		idPrefix: string;
		onchange?: () => void;
	}

	let { rooms = $bindable(), form, path, idPrefix, onchange = () => {} }: Props = $props();

	function add() {
		rooms.push(newRoom());
		onchange();
	}

	async function remove(index: number) {
		const room = rooms[index];
		if (room.id && !(await confirm($t('admin.layout.remove_confirm', { name: room.name })))) {
			return;
		}
		rooms.splice(index, 1);
		onchange();
	}
</script>

<div class="ms-2 ms-md-3 ps-2 ps-md-3 border-start">
	{#each rooms as room, index (room.key)}
		{@const prefix = `${path}rooms.${index}.`}
		{@const id = `${idPrefix}-r${room.key}`}
		<div class="mb-3">
			<div class="d-flex align-items-start gap-2">
				<i
					class="fas fa-person-shelter text-body-secondary mt-2 d-none d-sm-inline"
					aria-hidden="true"
				></i>
				<div class="flex-grow-1" style="min-width: 0">
					<TextField
						id="{id}-name"
						label={$t('labels.room_name')}
						bind:value={room.name}
						required
						errors={form.errors(`${prefix}name`)}
					/>
				</div>
				<button
					type="button"
					class="btn btn-sm btn-outline-danger mt-4"
					aria-label={$t('admin.layout.remove_room', { name: room.name })}
					onclick={() => remove(index)}
				>
					<i class="fas fa-trash" aria-hidden="true"></i>
				</button>
			</div>
			<LayoutBooths bind:booths={room.booths} {form} path={prefix} idPrefix={id} {onchange} />
		</div>
	{/each}
	<button type="button" class="btn btn-sm btn-outline-secondary mb-2" onclick={add}>
		<i class="fas fa-plus" aria-hidden="true"></i>
		{$t('admin.layout.add_room')}
	</button>
</div>
