<script lang="ts">
	import { untrack } from 'svelte';
	import type { CrudOperation, FieldOptions, ThemeConfig, Violation } from '@orbitale/svelte-admin';
	import type { DynamicField } from '#lib/admin/fields.ts';

	interface Props {
		field: DynamicField;
		operation?: CrudOperation;
		theme: ThemeConfig;
		value: unknown;
		data?: Record<string, unknown>;
		errors?: Violation[];
		id?: string;
		onChange?: (value: unknown) => void;
		onFieldChange?: (data: { key: string; value: unknown }) => void;
	}

	let {
		field,
		operation,
		theme,
		value,
		data = {},
		errors = [],
		id,
		onChange = () => {},
		onFieldChange
	}: Props = $props();

	// `DynamicField`: the base field with options computed from the edited entity, once, then
	// again only when a `dependsOn` value changes (SA-02: the choices loaders stay the same while
	// the user types in other fields).
	const initial = untrack(() => ({ ...data }));
	let dependencies = $derived(field.dependencyKey(data));
	let resolved = $derived.by(() => {
		void dependencies;
		return untrack(() => {
			const base = field.base;
			const options: FieldOptions = {
				...base.options,
				...field.derive(field.derivationData(initial, data), initial)
			};
			return Object.assign(Object.create(Object.getPrototypeOf(base)), base, { options });
		});
	});
	let Component = $derived(theme.formFields[field.base.formComponent] ?? theme.formFields.default);
	let current = $state<unknown>(undefined);
	let submitted = $derived(current === undefined ? value : current);

	function change(next: unknown) {
		current = next;
		onChange(next);
	}
</script>

<Component
	field={resolved}
	{operation}
	{theme}
	{value}
	{data}
	{errors}
	{id}
	onChange={change}
	{onFieldChange}
/>
{#if resolved.options.disabled}
	<!-- A disabled input is not submitted: its value still is (e.g. a time slot preset by the URL). -->
	{#each Array.isArray(submitted) ? submitted : [submitted] as item, index (index)}
		{#if item !== null && item !== undefined}
			<input type="hidden" name={field.name} value={String(item)} />
		{/if}
	{/each}
{/if}
