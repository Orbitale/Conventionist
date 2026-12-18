<script lang="ts">
	/** Inscription à une séance, seul ou en groupe, avec ou sans compte (FS INS-01 à INS-04). */
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { registerToSession } from '#lib/api/generated/endpoints/registration/registration.ts';
	import { isLocale } from '#lib/i18n/index.ts';
	import { session as auth } from '#lib/session/session.svelte.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import DemoLink from './DemoLink.svelte';
	import { conflictId, forForm } from './errors.ts';
	import OwnLink from './OwnLink.svelte';
	import Panel from './Panel.svelte';
	import PartyFields, { companionNames } from './PartyFields.svelte';
	import PublicForm from './PublicForm.svelte';
	import type { PublicSession, RegistrationReceipt } from './types.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	let {
		session,
		onchange
	}: {
		session: PublicSession;
		/** Relit la séance : le nombre de places a pu changer. */
		onchange: () => void;
	} = $props();

	/** Inscription déjà prise par cette personne, retrouvée par l'API (INS-02). */
	let existing = $state<string>();
	let receipt = $state<{ data: RegistrationReceipt; email: string; size: number }>();

	const form = createForm({
		initial: {
			name: auth.account?.displayName ?? '',
			partySize: 1 as number | null,
			companions: [] as string[],
			email: '',
			website: ''
		},
		validate: (values) => ({
			name: values.name.trim() ? undefined : $_('public.violation.required'),
			partySize:
				values.partySize !== null &&
				Number.isInteger(values.partySize) &&
				values.partySize >= 1 &&
				values.partySize <= session.maxGroupSize
					? undefined
					: $_('public.party.sizeInvalid', { values: { max: session.maxGroupSize } }),
			email:
				auth.authenticated || values.email.trim() ? undefined : $_('public.violation.emailRequired')
		}),
		submit: async (values) => {
			existing = undefined;
			try {
				return await api(
					registerToSession(session.id, {
						name: values.name.trim(),
						partySize: values.partySize ?? 1,
						companions: companionNames(values),
						...(auth.authenticated ? {} : { email: values.email.trim() }),
						locale: isLocale($locale ?? '') ? ($locale as 'fr' | 'en') : 'fr',
						website: values.website
					})
				);
			} catch (error) {
				existing = conflictId(error, 'already_registered', 'registrationId');
				onchange();
				throw forForm(error);
			}
		},
		onSuccess: (data, values) => {
			receipt = { data, email: values.email.trim(), size: values.partySize ?? 1 };
			onchange();
		}
	});
</script>

{#if receipt}
	{#if receipt.data.outcome === 'confirmed'}
		<Panel title={$_('public.register.confirmed')} tone="success" focus testid="register-confirmed">
			<p>
				{$_('public.register.confirmedText', {
					values: { count: receipt.size, title: session.title }
				})}
			</p>
			<p>
				<AppLink to="/account" class="bx--link">{$_('public.register.mySpace')}</AppLink>
			</p>
		</Panel>
	{:else}
		<Panel title={$_('public.register.checkEmail')} tone="warning" focus testid="register-sent">
			<p>{$_('public.register.checkEmailText', { values: { email: receipt.email } })}</p>
			<p>{$_('public.register.checkEmailDelay')}</p>
			<DemoLink href={receipt.data.demoLink} />
		</Panel>
	{/if}
{:else}
	<PublicForm
		{form}
		submitLabel={$_('public.register.submit')}
		label={$_('public.register.title')}
		purpose={$_('public.register.purpose')}
		honeypot
	>
		{#if existing}<OwnLink kind="registration" id={existing} />{/if}
		<PartyFields
			{form}
			max={session.maxGroupSize}
			seatsHelp={typeof session.seatsLeft === 'number'
				? $_('site.state.seatsLeft', { values: { count: session.seatsLeft } }) + '.'
				: ''}
		/>
		{#if auth.authenticated}
			<p>{$_('public.register.withAccount', { values: { email: auth.account?.email ?? '' } })}</p>
		{:else}
			<TextField
				{form}
				name="email"
				type="email"
				label={$_('public.email')}
				help={$_('public.register.emailHelp')}
				autocomplete="email"
				maxlength={LIMITS.email}
				required
			/>
		{/if}
	</PublicForm>
{/if}
