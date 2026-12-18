<script lang="ts">
	/** Suivre et modifier une candidature bénévole depuis son lien (FS BEN-07 à BEN-09). */
	import { _ } from 'svelte-i18n';
	import { api, NotFoundError } from '#lib/api/errors.ts';
	import { getPublicEvent } from '#lib/api/generated/endpoints/event/event.ts';
	import {
		addShiftWishByLink,
		attachVolunteeringByLink,
		listPublicVolunteerPosts,
		requestVolunteerDeletionByLink,
		resignShiftAssignmentByLink,
		updateVolunteeringByLink,
		viewVolunteeringByLink,
		withdrawShiftWishByLink,
		withdrawVolunteeringByLink
	} from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { session as auth } from '#lib/session/session.svelte.ts';
	import { createLinkPage } from '#lib/site/link.svelte.ts';
	import LinkFrame from '#lib/site/LinkFrame.svelte';
	import { loadPlaces } from '#lib/site/place.ts';
	import type { PublicVolunteerPost, VolunteeringByLink } from '#lib/site/types.ts';
	import { publicErrorText, submitting } from '#lib/site/errors.ts';
	import VolunteeringEdit from '#lib/site/VolunteeringEdit.svelte';
	import VolunteeringSummary from '#lib/site/VolunteeringSummary.svelte';
	import WishAdd from '#lib/site/WishAdd.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { confirm, notify, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import { collection } from '#lib/ui/list/hydra.ts';

	const link = createLinkPage((token) => api(viewVolunteeringByLink({ token })));

	const slug = $derived(link.data?.eventSlug);
	/** Évènement et postes publics : absents si l'évènement n'est plus publié ou les postes fermés. */
	const offer = createQuery(async () => {
		const current = slug;
		if (!current) return undefined;
		try {
			const event = await api(getPublicEvent(current));
			const posts = event.volunteerApplicationsOpen
				? collection<PublicVolunteerPost>(await api(listPublicVolunteerPosts(current))).member
				: [];
			return { event, posts, places: await loadPlaces(event) };
		} catch (error) {
			if (error instanceof NotFoundError) return undefined;
			throw error;
		}
	});

	async function ask(
		texts: { title: string; message: string; confirmLabel: string },
		action: (token: string) => Promise<VolunteeringByLink>,
		done: string
	) {
		if (!(await confirm({ ...texts, danger: true }))) return;
		if (await link.run(action)) notifySuccess(done);
	}

	const withdrawWish = (targetId: string, name: string) =>
		ask(
			{
				title: $_('public.volunteering.withdrawWishTitle'),
				message: name,
				confirmLabel: $_('public.volunteering.withdrawWish')
			},
			(token) => api(withdrawShiftWishByLink({ token, targetId })),
			$_('public.volunteering.wishWithdrawn')
		);
	const resign = (targetId: string, name: string) =>
		ask(
			{
				title: $_('public.volunteering.resignTitle'),
				message: $_('public.volunteering.resignMessage', { values: { name } }),
				confirmLabel: $_('public.volunteering.resign')
			},
			(token) => api(resignShiftAssignmentByLink({ token, targetId })),
			$_('public.volunteering.resigned')
		);
	const withdrawAll = () =>
		ask(
			{
				title: $_('public.volunteering.withdrawTitle'),
				message: $_('public.volunteering.withdrawMessage'),
				confirmLabel: $_('public.volunteering.withdraw')
			},
			(token) => api(withdrawVolunteeringByLink({ token })),
			$_('public.volunteering.withdrawn')
		);

	let erasing = $state(false);
	let eraseRequested = $state(false);
	async function erase() {
		const token = link.token;
		const accepted = await confirm({
			title: $_('public.volunteering.eraseTitle'),
			message: $_('public.volunteering.eraseMessage'),
			confirmLabel: $_('public.volunteering.erase'),
			danger: true
		});
		if (!accepted || !token) return;
		erasing = true;
		try {
			await api(requestVolunteerDeletionByLink({ token }));
			eraseRequested = true;
			notifySuccess($_('public.volunteering.eraseRequested'));
		} catch (error) {
			notify('error', publicErrorText(error));
		} finally {
			erasing = false;
		}
	}

	let attaching = $state(false);
	async function attach() {
		if (!link.token) return;
		attaching = true;
		try {
			await api(attachVolunteeringByLink({ token: link.token }));
			notifySuccess($_('public.volunteering.attached'));
		} catch (error) {
			notify('error', publicErrorText(error));
		} finally {
			attaching = false;
		}
	}

	const editable = (volunteer: VolunteeringByLink) =>
		volunteer.status === 'pending' || volunteer.status === 'accepted';
</script>

<LinkFrame {link} title={$_('public.volunteering.title')}>
	{#snippet children(volunteer)}
		<VolunteeringSummary
			{volunteer}
			places={offer.data?.places}
			onwithdraw={editable(volunteer) ? withdrawWish : undefined}
			onresign={editable(volunteer) ? resign : undefined}
		/>

		{#if editable(volunteer)}
			{#if offer.data && offer.data.posts.length > 0}
				<h2>{$_('public.volunteering.addWish')}</h2>
				<WishAdd
					event={offer.data.event}
					posts={offer.data.posts}
					onadd={(wish) => link.run((token) => api(addShiftWishByLink({ token, wish })))}
				/>
			{/if}

			{#if offer.data}
				<h2>{$_('public.volunteering.edit')}</h2>
				<VolunteeringEdit
					{volunteer}
					event={offer.data.event}
					save={async (input) => {
						const token = link.token ?? '';
						link.set(await submitting(api(updateVolunteeringByLink({ token, ...input }))));
						notifySuccess($_('public.manage.saved'));
					}}
				/>
			{/if}

			{#if auth.authenticated}
				<h2>{$_('public.volunteering.attachTitle')}</h2>
				<p>
					{$_('public.volunteering.attachText', { values: { email: auth.account?.email ?? '' } })}
				</p>
				<ActionButton kind="tertiary" loading={attaching} onclick={() => void attach()}>
					{$_('public.volunteering.attach')}
				</ActionButton>
			{/if}

			<h2>{$_('public.volunteering.stop')}</h2>
			<p>{$_('public.volunteering.stopText')}</p>
			<div class="actions">
				<ActionButton
					kind="danger-tertiary"
					loading={link.busy}
					onclick={() => void withdrawAll()}
					testid="withdraw-volunteering"
				>
					{$_('public.volunteering.withdraw')}
				</ActionButton>
			</div>
		{/if}

		<h2>{$_('public.volunteering.eraseHeading')}</h2>
		{#if eraseRequested}
			<p role="status">{$_('public.volunteering.eraseRequested')}</p>
		{:else}
			<p>{$_('public.volunteering.eraseText')}</p>
			<ActionButton kind="danger-tertiary" loading={erasing} onclick={() => void erase()}>
				{$_('public.volunteering.erase')}
			</ActionButton>
		{/if}
	{/snippet}
</LinkFrame>

<style>
	h2 {
		margin: 2rem 0 1rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	p {
		max-width: 44rem;
		margin-bottom: 1rem;
	}
</style>
