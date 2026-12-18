<script lang="ts">
	/**
	 * Inviter une personne à créer son compte (FS INST-04) : lien à usage unique valable 48 h.
	 * Rôle initial « aucun » ou administrateur, jamais super-administrateur. La réponse est la même
	 * que l'adresse ait déjà un compte ou non : le message de succès le dit.
	 */
	import { InlineNotification } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { inviteUser } from '#lib/api/generated/endpoints/admin-user-detail/admin-user-detail.ts';
	import { instance } from '#lib/api/instance.svelte.ts';
	import DemoNotice from '#lib/instance/DemoNotice.svelte';
	import { forForm } from '#lib/instance/errors.ts';
	import { withReauthentication } from '#lib/session/reauth.svelte.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import SelectField from '#lib/ui/form/SelectField.svelte';
	import TextField from '#lib/ui/form/TextField.svelte';
	import Page from '#lib/ui/Page.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
	const blank = { email: '', displayName: '', role: 'none', locale: '' };

	let sentTo = $state<string>();

	const form = createForm({
		initial: blank,
		validate: (values) => ({
			email:
				values.email.trim() === ''
					? $_('instance.invite.validation.emailRequired')
					: !EMAIL.test(values.email.trim())
						? $_('instance.invite.validation.emailInvalid')
						: undefined,
			displayName:
				values.displayName.trim() === '' ? $_('instance.invite.validation.nameRequired') : undefined
		}),
		submit: async (values) => {
			sentTo = undefined;
			try {
				await withReauthentication(() =>
					api(
						inviteUser({
							email: values.email.trim(),
							displayName: values.displayName.trim(),
							role: values.role === 'admin' ? 'admin' : 'none',
							locale: values.locale === '' ? null : values.locale
						})
					)
				);
			} catch (error) {
				throw forForm(error);
			}
			return values.email.trim();
		},
		onSuccess: (email) => {
			sentTo = email;
			form.reset(blank);
		}
	});

	const roleOptions = $derived([
		{ value: 'none', label: $_('instance.invite.roleNone') },
		{ value: 'admin', label: $_('instance.invite.roleAdmin') }
	]);
	const localeOptions = $derived([
		{ value: '', label: $_('instance.invite.localeDefault') },
		...(instance.info?.locales ?? []).map((value) => ({
			value,
			label: $_(`instance.settings.locales.${value}`, { default: value })
		}))
	]);
</script>

<Page
	title={$_('instance.invite.title')}
	breadcrumb={[
		{ label: $_('instance.title'), to: '/manage/instance' },
		{ label: $_('instance.users.title'), to: '/manage/instance/users' },
		{ label: $_('instance.invite.title') }
	]}
>
	<DemoNotice />
	<p class="intro">{$_('instance.invite.intro')}</p>

	{#if sentTo}
		<div data-testid="invite-sent">
			<InlineNotification
				kind="success"
				role="status"
				lowContrast
				hideCloseButton
				title={$_('instance.invite.sent', { values: { email: sentTo } })}
				subtitle={$_('instance.invite.sentHelp')}
			/>
		</div>
	{/if}

	<Form {form} submitLabel={$_('instance.invite.submit')} label={$_('instance.invite.title')}>
		<TextField
			{form}
			name="email"
			type="email"
			label={$_('instance.invite.email')}
			maxlength={LIMITS.email}
			autocomplete="off"
			required
		/>
		<TextField
			{form}
			name="displayName"
			label={$_('instance.invite.displayName')}
			help={$_('instance.invite.displayNameHelp')}
			maxlength={LIMITS.name}
			autocomplete="off"
			required
		/>
		<SelectField
			{form}
			name="role"
			label={$_('instance.invite.role')}
			help={$_('instance.invite.roleHelp')}
			options={roleOptions}
			required
		/>
		<SelectField
			{form}
			name="locale"
			label={$_('instance.invite.locale')}
			options={localeOptions}
		/>
	</Form>

	<p class="back">
		<AppLink to="/manage/instance/users" class="bx--link">{$_('instance.invite.back')}</AppLink>
	</p>
</Page>

<style>
	.intro {
		max-width: 44rem;
		margin-bottom: 1.5rem;
	}
	.back {
		margin-top: 2rem;
	}
	.back :global(a) {
		display: inline-block;
		min-height: 1.5rem;
	}
</style>
