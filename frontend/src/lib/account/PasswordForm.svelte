<script lang="ts">
	/** Choix d'un mot de passe : un seul champ, affichable, avec ses règles (SEC-04, WCAG 3.3.8). */
	import { _ } from 'svelte-i18n';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { submitting } from './errors.ts';
	import { passwordProblem } from './password.ts';

	let {
		label,
		submitLabel,
		save,
		onsaved
	}: {
		label: string;
		submitLabel: string;
		save: (password: string) => Promise<unknown>;
		onsaved: () => void;
	} = $props();

	const form = createForm({
		initial: { password: '' },
		validate: ({ password }) => {
			const problem = passwordProblem(password);
			return { password: problem ? $_(`account.${problem}`) : undefined };
		},
		submit: ({ password }) => submitting(save(password)),
		onSuccess: () => {
			form.reset({ password: '' });
			onsaved();
		}
	});
</script>

<Form {form} {label} {submitLabel} guard={false}>
	<TextField
		{form}
		name="password"
		type="password"
		label={$_('account.password.new')}
		help={$_('account.password.rules')}
		autocomplete="new-password"
		required
	/>
</Form>
