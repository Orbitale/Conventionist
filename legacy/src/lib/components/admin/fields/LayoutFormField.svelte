<script lang="ts">
	import { untrack } from 'svelte';
	import type { Violation as AdminViolation } from '@orbitale/svelte-admin';
	import type { LayoutField } from '#lib/admin/fields.ts';
	import {
		boothsPayload,
		floorsPayload,
		roomsPayload,
		type BoothNode,
		type FloorNode,
		type RoomNode,
		withKeys
	} from '#lib/admin/layout.ts';
	import LayoutBooths from '#lib/components/venues/LayoutBooths.svelte';
	import LayoutFloors from '#lib/components/venues/LayoutFloors.svelte';
	import LayoutRooms from '#lib/components/venues/LayoutRooms.svelte';
	import { FormState } from '#lib/forms.svelte.ts';
	import { t } from '#lib/i18n/index.ts';
	import type { Violation } from '#lib/types.ts';

	interface Props {
		field: LayoutField;
		value: unknown;
		data?: Record<string, unknown>;
		errors?: AdminViolation[];
		id?: string;
		onChange?: (value: unknown) => void;
	}

	let { field, value, data = {}, errors = [], id, onChange = () => {} }: Props = $props();

	// Nested editing of ADM-004 / ADM-007 / ADM-008 (BR-039), with the editors of the earlier admin.
	function initialNodes<T>(): T[] {
		return untrack(() =>
			Array.isArray(value) ? (withKeys($state.snapshot(value) as unknown[]) as T[]) : []
		);
	}
	const level = untrack(() => field.options.level);
	let floors: FloorNode[] = $state(level === 'floors' ? initialNodes<FloorNode>() : []);
	let rooms: RoomNode[] = $state(level === 'rooms' ? initialNodes<RoomNode>() : []);
	let booths: BoothNode[] = $state(level === 'booths' ? initialNodes<BoothNode>() : []);

	function payload(): unknown[] {
		switch (level) {
			case 'floors':
				return floorsPayload(floors);
			case 'rooms':
				return roomsPayload(rooms);
			default:
				return boothsPayload(booths);
		}
	}

	// Values carried over a language switch (SA-01, `carry-over.ts`) are edits: always submitted.
	const carried = untrack(
		() => Array.isArray(data.__carried) && data.__carried.includes(field.name)
	);
	const initial = carried ? null : untrack(() => JSON.stringify(payload()));
	// Only submitted when edited: an absent list leaves the nested items untouched.
	let json = $derived.by(() => {
		const current = JSON.stringify(payload());
		return current === initial ? '' : current;
	});

	// Violations of nested items (`floors.0.rooms.1.name`) were moved to this field by the crud,
	// with their path in `params.path`: the editors show them under each input.
	let form = $derived.by(() => {
		const state = new FormState();
		const byPath: Record<string, Violation[]> = {};
		for (const error of errors) {
			const path = typeof error.params?.path === 'string' ? error.params.path : field.name;
			(byPath[path] ??= []).push({
				field: path,
				message: error.message,
				params: error.params as Violation['params']
			});
		}
		state.violations = byPath;
		return state;
	});

	let rootErrors = $derived(
		errors.filter((error) => !error.params?.path || error.params.path === field.name)
	);

	function changed() {
		onChange($state.snapshot(level === 'floors' ? floors : level === 'rooms' ? rooms : booths));
	}

	let help = $derived(typeof field.options.help === 'string' ? field.options.help : null);
	let baseId = $derived(id ?? `field-${field.name}`);
</script>

<fieldset class="mb-3" id={baseId}>
	<legend class="h5">{$t(field.label)}</legend>
	{#if help}
		<p class="form-text mt-0">{$t(help)}</p>
	{/if}
	{#if level === 'floors'}
		<LayoutFloors bind:floors {form} onchange={changed} />
	{:else if level === 'rooms'}
		<LayoutRooms bind:rooms {form} path="" idPrefix={baseId} onchange={changed} />
	{:else}
		<LayoutBooths bind:booths {form} path="" idPrefix={baseId} onchange={changed} />
	{/if}
	{#each rootErrors as error, index (index)}
		<div class="invalid-feedback d-block">{$t(error.message, error.params as never)}</div>
	{/each}
	<input type="hidden" name={field.name} value={json} />
</fieldset>
