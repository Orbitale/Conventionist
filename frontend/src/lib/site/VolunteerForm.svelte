<script lang="ts">
	/** Candidature bénévole, avec ou sans compte (FS BEN-01 à BEN-05). */
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { applyAsVolunteer } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { isLocale } from '#lib/i18n/index.ts';
	import { session as auth } from '#lib/session/session.svelte.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import CheckboxField from '#lib/ui/form/CheckboxField.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import DemoLink from './DemoLink.svelte';
	import { conflictId, forForm } from './errors.ts';
	import OwnLink from './OwnLink.svelte';
	import Panel from './Panel.svelte';
	import PublicForm from './PublicForm.svelte';
	import { volunteerDays, type RangeDraft } from './ranges.ts';
	import RangesField from './RangesField.svelte';
	import type { PublicEvent, PublicVolunteerPost, VolunteerReceipt } from './types.ts';
	import { resolveRanges, toWishes, wishProblem, type WishDrafts } from './volunteer-form.ts';
	import WishesField from './WishesField.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	let { event, posts }: { event: PublicEvent; posts: readonly PublicVolunteerPost[] } = $props();

	const uid = $props.id();
	const availabilitiesId = `${uid}-availabilities`;
	const wishesId = `${uid}-wishes`;
	const days = $derived(volunteerDays(event.days, new Date(), event.timezone));

	let receipt = $state<{ data: VolunteerReceipt; email: string }>();
	/** Candidature en cours retrouvée par l'API au moment de l'envoi (BEN-05). */
	let existing = $state<string>();

	const form = createForm({
		initial: {
			name: auth.account?.displayName ?? '',
			email: '',
			phone: '',
			skills: '',
			availabilities: [] as RangeDraft[],
			availabilityComment: '',
			anywhere: false,
			wishes: {} as WishDrafts,
			message: '',
			website: ''
		},
		validate: (values) => {
			const now = new Date();
			const problem = resolveRanges(values.availabilities, event.timezone, now).problem;
			const wish = wishProblem(values.wishes, event.timezone, now);
			return {
				name: values.name.trim() ? undefined : $_('public.violation.required'),
				email:
					auth.authenticated || values.email.trim()
						? undefined
						: $_('public.violation.emailRequired'),
				availabilities: problem ? $_(`public.range.problem.${problem}`) : undefined,
				// Ni poste ni « peu importe » : permis, l'équipe proposera (BEN-01).
				wishes: wish ? $_(`public.range.problem.${wish}`) : undefined
			};
		},
		submit: async (values) => {
			const now = new Date();
			existing = undefined;
			try {
				return await api(
					applyAsVolunteer(event.slug, {
						name: values.name.trim(),
						...(auth.authenticated ? {} : { email: values.email.trim() }),
						phone: values.phone.trim() || null,
						skills: values.skills.trim() || null,
						availabilities: resolveRanges(values.availabilities, event.timezone, now).ranges,
						availabilityComment: values.availabilityComment.trim() || null,
						message: values.message.trim() || null,
						anywhere: values.anywhere,
						wishes: toWishes(values.wishes, event.timezone, now),
						locale: isLocale($locale ?? '') ? ($locale as 'fr' | 'en') : 'fr',
						website: values.website
					})
				);
			} catch (error) {
				existing = conflictId(error, 'already_applied', 'volunteerId');
				throw forForm(error);
			}
		},
		onSuccess: (data, values) => {
			receipt = { data, email: values.email.trim() };
		}
	});

	$effect(() =>
		form.registerField('availabilities', {
			label: $_('public.volunteer.availabilities'),
			id: availabilitiesId
		})
	);
	$effect(() =>
		form.registerField('wishes', { label: $_('public.volunteer.wishes'), id: wishesId })
	);
</script>

{#if receipt}
	{#if receipt.data.outcome === 'submitted'}
		<Panel title={$_('public.volunteer.sent')} tone="success" focus testid="volunteer-sent">
			<p>{$_('public.volunteer.sentText')}</p>
			<p><AppLink to="/account" class="bx--link">{$_('public.register.mySpace')}</AppLink></p>
		</Panel>
	{:else}
		<Panel
			title={$_('public.volunteer.checkEmail')}
			tone="warning"
			focus
			testid="volunteer-check-email"
		>
			<p>{$_('public.volunteer.checkEmailText', { values: { email: receipt.email } })}</p>
			<DemoLink href={receipt.data.demoLink} />
		</Panel>
	{/if}
{:else}
	<PublicForm
		{form}
		submitLabel={$_('public.volunteer.submit')}
		label={$_('public.volunteer.title')}
		purpose={$_('public.volunteer.purpose')}
		honeypot
	>
		{#if existing}<OwnLink kind="volunteering" id={existing} />{/if}
		<h2>{$_('public.volunteer.you')}</h2>
		<TextField
			{form}
			name="name"
			label={$_('public.volunteer.name')}
			autocomplete="name"
			maxlength={LIMITS.name}
			required
		/>
		{#if auth.authenticated}
			<p>{$_('public.register.withAccount', { values: { email: auth.account?.email ?? '' } })}</p>
		{:else}
			<TextField
				{form}
				name="email"
				type="email"
				label={$_('public.email')}
				help={$_('public.volunteer.emailHelp')}
				autocomplete="email"
				maxlength={LIMITS.email}
				required
			/>
		{/if}
		<TextField
			{form}
			name="phone"
			type="tel"
			label={$_('public.volunteer.phone')}
			help={$_('public.volunteer.phoneHelp')}
			autocomplete="tel"
			maxlength={LIMITS.phone}
		/>

		<h2>{$_('public.volunteer.what')}</h2>
		<CheckboxField {form} name="anywhere" label={$_('public.volunteer.anywhere')} />
		{#if posts.length > 0}
			<p>{$_('public.volunteer.wishesHelp')}</p>
			<WishesField
				id={wishesId}
				{posts}
				wishes={form.values.wishes}
				{days}
				timeZone={event.timezone}
				error={form.errorFor('wishes')}
				onchange={(wishes) => (form.values.wishes = wishes)}
			/>
		{:else}
			<p id={wishesId} tabindex="-1">{$_('public.volunteer.noPost')}</p>
		{/if}

		<h2>{$_('public.volunteer.availabilities')}</h2>
		<p>{$_('public.volunteer.availabilitiesHelp')}</p>
		<RangesField
			id={availabilitiesId}
			ranges={form.values.availabilities}
			{days}
			timeZone={event.timezone}
			label={$_('public.volunteer.availabilities')}
			itemLabel={(number) => $_('public.volunteer.availability', { values: { number } })}
			addLabel={$_('public.volunteer.addAvailability')}
			error={form.errorFor('availabilities')}
			onchange={(ranges) => (form.values.availabilities = ranges)}
			testid="availabilities"
		/>
		<TextField
			{form}
			name="availabilityComment"
			label={$_('public.volunteer.availabilityComment')}
			multiline
			rows={2}
			maxlength={LIMITS.text}
		/>

		<h2>{$_('public.volunteer.more')}</h2>
		<TextField
			{form}
			name="skills"
			label={$_('public.volunteer.skills')}
			help={$_('public.volunteer.skillsHelp')}
			multiline
			rows={2}
			maxlength={LIMITS.text}
		/>
		<TextField
			{form}
			name="message"
			label={$_('public.volunteer.message')}
			multiline
			rows={3}
			maxlength={LIMITS.text}
		/>
	</PublicForm>
{/if}

<style>
	h2 {
		margin: 1rem 0 0;
		font-size: 1.25rem;
		font-weight: 600;
	}
	p {
		margin: 0;
	}
</style>
