<script lang="ts">
	/** Nom affiché et langue du compte (FS CPT-04). */
	import { untrack } from 'svelte';
	import { _, locale } from 'svelte-i18n';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { getMe, updateMe } from '#lib/api/generated/endpoints/me/me.ts';
	import { isLocale, LOCALES, switchLocalePath } from '#lib/i18n/index.ts';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import SelectField from '#lib/ui/form/SelectField.svelte';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { submitting } from './errors.ts';
	import Section from './Section.svelte';
	import type { Me } from './types.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	let { me, onsaved }: { me: Me; onsaved: () => Promise<void> } = $props();

	let version = untrack(() => me.version);
	const valuesOf = ({ displayName, locale: language }: Me) => ({ displayName, locale: language });

	const form = createForm({
		initial: untrack(() => valuesOf(me)),
		validate: ({ displayName }) => ({
			displayName: displayName.trim() ? undefined : $_('account.violation.required')
		}),
		submit: (values) =>
			submitting(
				api(
					updateMe({
						displayName: values.displayName.trim(),
						locale: values.locale,
						version
					})
				)
			),
		onSuccess: async (saved) => {
			version = saved.version;
			form.reset(valuesOf(saved));
			notifySuccess($_('account.profile.saved'));
			await onsaved();
			if (isLocale(saved.locale) && saved.locale !== $locale) {
				// eslint-disable-next-line svelte/no-navigation-without-resolve -- même page, autre langue
				await goto(switchLocalePath(page.url, saved.locale), { replaceState: true });
			}
		}
	});

	async function reload() {
		const fresh = await api(getMe());
		version = fresh.version;
		form.reset(valuesOf(fresh));
	}
</script>

<Section title={$_('account.profile.title')} testid="profile-panel">
	<Form {form} label={$_('account.profile.title')} onreload={reload}>
		<TextField
			{form}
			name="displayName"
			label={$_('account.profile.displayName')}
			help={$_('account.profile.displayNameHelp')}
			autocomplete="name"
			maxlength={LIMITS.name}
			required
		/>
		<SelectField
			{form}
			name="locale"
			label={$_('account.profile.locale')}
			help={$_('account.profile.localeHelp')}
			options={LOCALES.map((value) => ({ value, label: $_(`account.profile.language.${value}`) }))}
		/>
	</Form>
</Section>
