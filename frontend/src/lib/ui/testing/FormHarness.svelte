<script lang="ts">
	/** Banc d'essai des tests de composant du formulaire (jamais importé par une page). */
	import Form from '../form/Form.svelte';
	import { createForm, type FormController } from '../form/form.svelte.ts';
	import TextField from '../form/TextField.svelte';

	type Values = { name: string; capacity: number | null; version: number };

	let {
		submit,
		onready = undefined,
		onreload = undefined
	}: {
		submit: (values: Values) => Promise<unknown>;
		onready?: (form: FormController<Values>) => void;
		onreload?: () => void;
	} = $props();

	const form = createForm<Values>({
		initial: { name: '', capacity: 10, version: 1 },
		// svelte-ignore state_referenced_locally
		submit,
		validate: (values) => ({
			capacity: values.capacity !== null && values.capacity < 0 ? 'Capacité négative.' : undefined
		})
	});
	// svelte-ignore state_referenced_locally
	onready?.(form);
</script>

<Form {form} submitLabel="Enregistrer" guard={false} {onreload}>
	<TextField {form} name="name" label="Nom" help="Nom affiché au public." required />
	<TextField {form} name="capacity" label="Capacité" type="number" />
</Form>
