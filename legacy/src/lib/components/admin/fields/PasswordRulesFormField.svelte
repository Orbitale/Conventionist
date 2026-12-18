<script lang="ts">
	import { PasswordField, type ThemeConfig, type Violation } from '@orbitale/svelte-admin';
	import type { PasswordRulesField } from '#lib/admin/fields.ts';
	import PasswordRules from '#lib/components/auth/PasswordRules.svelte';

	interface Props {
		field: PasswordRulesField;
		theme: ThemeConfig;
		value: unknown;
		errors?: Violation[];
		id?: string;
		onChange?: (value: unknown) => void;
		[key: string]: unknown;
	}

	let { field, theme, value, errors = [], id, onChange = () => {}, ...rest }: Props = $props();

	let password = $state('');
	let inputId = $derived(id ?? `field-${field.name}`);
	let base = $derived(
		new PasswordField(field.name, field.label, {
			...field.options,
			autocomplete: 'new-password',
			attributes: {
				maxlength: '4096',
				...(password ? { 'aria-details': `${inputId}-rules` } : {})
			}
		})
	);
	let Component = $derived(theme.formFields.password);

	function change(next: unknown) {
		password = typeof next === 'string' ? next : '';
		onChange(next);
	}
</script>

<Component {...rest} field={base} {theme} {value} {errors} id={inputId} onChange={change} />
{#if password}
	<!-- Q-08: the single password rule, checked as the administrator types. -->
	<PasswordRules id="{inputId}-rules" {password} />
{/if}
