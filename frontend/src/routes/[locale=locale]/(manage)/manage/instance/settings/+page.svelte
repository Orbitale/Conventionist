<script lang="ts">
	/**
	 * Réglages de l'instance (FS INST-02) : nom, contact, langue par défaut, ouverture de la
	 * création de comptes, textes légaux, logo. Lecture seule en démonstration (DEMO-03) ; le mode
	 * démonstration lui-même n'est pas un réglage (DEMO-04).
	 */
	import { FileUploaderButton, InlineNotification } from 'carbon-components-svelte';
	import { untrack } from 'svelte';
	import { _ } from 'svelte-i18n';
	import ApiImage from '#lib/api/ApiImage.svelte';
	import { api } from '#lib/api/errors.ts';
	import {
		removeInstanceLogo,
		uploadInstanceLogo
	} from '#lib/api/generated/endpoints/instance-logo/instance-logo.ts';
	import {
		getInstanceSettings,
		updateInstanceSettings
	} from '#lib/api/generated/endpoints/instance-settings/instance-settings.ts';
	import type { InstanceSettingsJsonld } from '#lib/api/generated/model/index.ts';
	import { instance, loadInstance } from '#lib/api/instance.svelte.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import RichTextField from '#lib/events/RichTextField.svelte';
	import DemoNotice from '#lib/instance/DemoNotice.svelte';
	import { forForm, instanceErrorText } from '#lib/instance/errors.ts';
	import { network } from '#lib/offline/network.svelte.ts';
	import RichText from '#lib/session/RichText.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { confirm, notify, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import CheckboxField from '#lib/ui/form/CheckboxField.svelte';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import SelectField from '#lib/ui/form/SelectField.svelte';
	import TextField from '#lib/ui/form/TextField.svelte';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

	const settings = createQuery(() => api(getInstanceSettings()));

	const toValues = (data: InstanceSettingsJsonld) => ({
		name: data.name,
		contactEmail: data.contactEmail ?? '',
		defaultLocale: data.defaultLocale,
		registrationOpen: data.registrationOpen,
		legalNotice: data.legalNotice,
		privacyPolicy: data.privacyPolicy,
		serviceWorkerEnabled: data.serviceWorkerEnabled,
		version: data.version
	});

	const form = createForm({
		initial: {
			name: '',
			contactEmail: '',
			defaultLocale: 'fr',
			registrationOpen: true,
			legalNotice: '',
			privacyPolicy: '',
			serviceWorkerEnabled: true,
			version: 0
		},
		validate: (values) => ({
			name: values.name.trim() === '' ? $_('instance.settings.validation.nameRequired') : undefined,
			contactEmail:
				values.contactEmail.trim() !== '' && !EMAIL.test(values.contactEmail.trim())
					? $_('instance.settings.validation.emailInvalid')
					: undefined,
			legalNotice:
				values.legalNotice.length > LIMITS.richText
					? $_('instance.settings.validation.tooLong')
					: undefined,
			privacyPolicy:
				values.privacyPolicy.length > LIMITS.richText
					? $_('instance.settings.validation.tooLong')
					: undefined
		}),
		submit: async (values) => {
			try {
				return await api(
					updateInstanceSettings({
						...values,
						name: values.name.trim(),
						contactEmail: values.contactEmail.trim() === '' ? null : values.contactEmail.trim()
					})
				);
			} catch (error) {
				throw forForm(error);
			}
		},
		onSuccess: async (saved) => {
			form.reset(toValues(saved));
			notifySuccess($_('instance.settings.saved'));
			// Le nom et l'ouverture des comptes sont lus partout par `GET /api/instance`.
			await loadInstance(true);
		}
	});

	// Première lecture (ou relecture au retour du réseau) : jamais par-dessus une saisie en cours.
	$effect(() => {
		const data = settings.data;
		if (!data) return;
		untrack(() => {
			if (!form.dirty && form.values.version !== data.version) form.reset(toValues(data));
		});
	});

	async function reload() {
		await settings.reload();
		if (settings.data) form.reset(toValues(settings.data));
	}

	const localeOptions = $derived(
		(instance.info?.locales ?? ['fr', 'en']).map((value) => ({
			value,
			label: $_(`instance.settings.locales.${value}`, { default: value })
		}))
	);

	let removingLogo = $state(false);
	let uploadingLogo = $state(false);

	/** L'image envoyée devient aussitôt le logo (pas d'enregistrement séparé). */
	async function uploadLogo(files: readonly File[]) {
		const file = files[0];
		if (!file) return;
		uploadingLogo = true;
		try {
			await api(uploadInstanceLogo({ file }));
			notifySuccess($_('instance.settings.logo.updated'));
			await loadInstance(true);
		} catch (error) {
			notify('error', instanceErrorText(error));
		} finally {
			uploadingLogo = false;
		}
	}

	async function removeLogo() {
		const confirmed = await confirm({
			title: $_('instance.settings.logo.removeTitle'),
			message: $_('instance.settings.logo.removeMessage'),
			danger: true,
			confirmLabel: $_('instance.settings.logo.remove')
		});
		if (!confirmed) return;
		removingLogo = true;
		try {
			await api(removeInstanceLogo());
			notifySuccess($_('instance.settings.logo.removed'));
			await loadInstance(true);
		} catch (error) {
			notify('error', instanceErrorText(error));
		} finally {
			removingLogo = false;
		}
	}
</script>

<Page
	title={$_('instance.settings.title')}
	breadcrumb={[
		{ label: $_('instance.title'), to: '/manage/instance' },
		{ label: $_('instance.settings.title') }
	]}
>
	<DemoNotice />

	<QueryView query={settings}>
		{#snippet children(data)}
			{#if data.readOnly}
				<p class="read-only" data-testid="settings-read-only">
					{$_('instance.settings.readOnly')}
				</p>
				<dl class="facts" data-testid="settings-values">
					<div>
						<dt>{$_('instance.settings.name')}</dt>
						<dd>{data.name}</dd>
					</div>
					<div>
						<dt>{$_('instance.settings.contactEmail')}</dt>
						<dd>{data.contactEmail ?? $_('instance.settings.empty')}</dd>
					</div>
					<div>
						<dt>{$_('instance.settings.defaultLocale')}</dt>
						<dd>
							{$_(`instance.settings.locales.${data.defaultLocale}`, {
								default: data.defaultLocale
							})}
						</dd>
					</div>
					<div>
						<dt>{$_('instance.settings.registrationOpen')}</dt>
						<dd>
							{data.registrationOpen ? $_('instance.settings.yes') : $_('instance.settings.no')}
						</dd>
					</div>
				</dl>
				<section aria-labelledby="settings-legal-title">
					<h2 id="settings-legal-title">{$_('instance.settings.legalNotice')}</h2>
					{#if data.legalNotice}<RichText html={data.legalNotice} />{:else}
						<p>{$_('instance.settings.empty')}</p>
					{/if}
				</section>
				<section aria-labelledby="settings-privacy-title">
					<h2 id="settings-privacy-title">{$_('instance.settings.privacyPolicy')}</h2>
					{#if data.privacyPolicy}<RichText html={data.privacyPolicy} />{:else}
						<p>{$_('instance.settings.empty')}</p>
					{/if}
				</section>
			{:else}
				<Form {form} label={$_('instance.settings.title')} onreload={reload}>
					<fieldset>
						<legend>{$_('instance.settings.general')}</legend>
						<TextField
							{form}
							name="name"
							label={$_('instance.settings.name')}
							help={$_('instance.settings.nameHelp')}
							maxlength={LIMITS.name}
							required
						/>
						<TextField
							{form}
							name="contactEmail"
							type="email"
							label={$_('instance.settings.contactEmail')}
							help={$_('instance.settings.contactEmailHelp')}
							maxlength={LIMITS.email}
							autocomplete="off"
						/>
						<SelectField
							{form}
							name="defaultLocale"
							label={$_('instance.settings.defaultLocale')}
							help={$_('instance.settings.defaultLocaleHelp')}
							options={localeOptions}
							required
						/>
						<CheckboxField
							{form}
							name="registrationOpen"
							label={$_('instance.settings.registrationOpen')}
							help={$_('instance.settings.registrationOpenHelp')}
						/>
						{#if !form.values.registrationOpen}
							<div data-testid="registration-closed-warning">
								<InlineNotification
									kind="warning"
									lowContrast
									hideCloseButton
									title={$_('instance.settings.registrationClosedWarning')}
								/>
							</div>
						{/if}
					</fieldset>

					<fieldset>
						<legend>{$_('instance.settings.legal')}</legend>
						<RichTextField
							{form}
							name="legalNotice"
							label={$_('instance.settings.legalNotice')}
							help={$_('instance.settings.richTextHelp')}
						/>
						<RichTextField
							{form}
							name="privacyPolicy"
							label={$_('instance.settings.privacyPolicy')}
							help={$_('instance.settings.richTextHelp')}
						/>
					</fieldset>

					<fieldset>
						<legend>{$_('instance.settings.advanced')}</legend>
						<CheckboxField
							{form}
							name="serviceWorkerEnabled"
							label={$_('instance.settings.serviceWorkerEnabled')}
							help={$_('instance.settings.serviceWorkerHelp')}
						/>
					</fieldset>
				</Form>
			{/if}
		{/snippet}
	</QueryView>

	<section aria-labelledby="settings-logo-title" data-testid="settings-logo">
		<h2 id="settings-logo-title">{$_('instance.settings.logo.title')}</h2>
		{#if instance.info?.logo}
			<p>
				<ApiImage src={instance.info.logo} alt={$_('instance.settings.logo.current')} height={64} />
			</p>
		{:else}
			<p data-testid="logo-none">{$_('instance.settings.logo.none')}</p>
		{/if}

		{#if instance.info && !instance.info.demo}
			<div class="upload" data-testid="logo-upload">
				<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
				<FileUploaderButton
					labelText={$_(
						instance.info.logo ? 'instance.settings.logo.replace' : 'instance.settings.logo.upload'
					)}
					kind="tertiary"
					size="field"
					accept={['image/jpeg', 'image/png', 'image/webp']}
					disableLabelChanges
					disabled={uploadingLogo || !network.online}
					on:change={({ detail }) => void uploadLogo(detail)}
				/>
				<p class="help">{$_('instance.settings.logo.help')}</p>
			</div>
		{/if}

		{#if instance.info?.logo && !instance.info.demo}
			<ActionButton
				kind="danger-tertiary"
				loading={removingLogo}
				onclick={() => void removeLogo()}
				testid="logo-remove"
			>
				{$_('instance.settings.logo.remove')}
			</ActionButton>
		{/if}
	</section>
</Page>

<style>
	section {
		margin-block: 2.5rem;
		max-width: 44rem;
	}
	h2,
	legend {
		margin-bottom: 1rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	fieldset {
		display: flex;
		flex-direction: column;
		gap: 1.5rem;
		min-width: 0;
		margin: 0 0 1rem;
		padding: 0;
		border: 0;
	}
	legend {
		padding: 0;
	}
	.read-only {
		margin-bottom: 1.5rem;
	}
	.facts {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr));
		gap: 1rem 2rem;
		max-width: 44rem;
	}
	dt,
	.help {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	dd {
		margin: 0.125rem 0 0;
		overflow-wrap: anywhere;
	}
	.upload {
		display: flex;
		flex-direction: column;
		gap: 0.5rem;
		margin-block: 1rem;
	}
	.help {
		margin: 0;
	}
</style>
