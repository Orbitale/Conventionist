<script lang="ts">
	/**
	 * Arrivée par un lien d'invitation à un rôle (FS ROL-04) : dit qui invite à quoi, puis demande de
	 * se connecter ou de créer un compte, et enfin d'accepter. Rien n'est accepté à l'ouverture.
	 */
	import { untrack } from 'svelte';
	import { _, locale } from 'svelte-i18n';
	import { api, ForbiddenError } from '#lib/api/errors.ts';
	import {
		acceptInvitation,
		previewInvitation
	} from '#lib/api/generated/endpoints/my-invitation/my-invitation.ts';
	import { instance } from '#lib/api/instance.svelte.ts';
	import { accountErrorText } from '#lib/account/errors.ts';
	import {
		forgetInvitation,
		rememberedInvitation,
		rememberInvitation
	} from '#lib/account/invitation-memo.ts';
	import { invitationTarget } from '#lib/account/invitations.ts';
	import Notice from '#lib/account/Notice.svelte';
	import type { MyInvitation } from '#lib/account/types.ts';
	import { formatDate } from '#lib/i18n/format.ts';
	import { loadSession, logout, session } from '#lib/session/session.svelte.ts';
	import { tokenFromHash } from '#lib/site/link-token.ts';
	import LinkButton from '#lib/site/LinkButton.svelte';
	import Panel from '#lib/site/Panel.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import Page from '#lib/ui/Page.svelte';
	import LoadingState from '#lib/ui/states/LoadingState.svelte';

	let token = $state(untrack(() => tokenFromHash(location.hash) ?? rememberedInvitation()));
	let invitation = $state.raw<MyInvitation>();
	let failure = $state<string>();
	let mismatch = $state(false);
	let accepted = $state(false);
	let busy = $state(false);

	async function preview() {
		if (!token) return;
		failure = undefined;
		try {
			invitation = await api(previewInvitation({ token }));
			rememberInvitation(token);
		} catch (error) {
			failure = accountErrorText(error);
			forgetInvitation();
		}
	}

	$effect(() => {
		if (location.hash) history.replaceState(history.state, '', location.pathname);
		untrack(() => void preview());
	});

	async function accept() {
		if (!token || busy) return;
		busy = true;
		failure = undefined;
		mismatch = false;
		try {
			await api(acceptInvitation({ token }));
			forgetInvitation();
			accepted = true;
			// Les menus suivent les nouveaux droits.
			await loadSession(true);
		} catch (error) {
			mismatch = error instanceof ForbiddenError && error.code === 'invitation_address_mismatch';
			failure = accountErrorText(error);
		} finally {
			busy = false;
		}
	}

	async function switchAccount() {
		await logout();
		// La déconnexion efface l'invitation gardée ; celle-ci attend justement l'autre compte.
		if (token) rememberInvitation(token);
		mismatch = false;
		failure = undefined;
	}
	const target = $derived(invitation ? invitationTarget(invitation.type) : '/account');
</script>

<svelte:head><meta name="referrer" content="no-referrer" /></svelte:head>

<Page title={$_('account.invitation.title')}>
	{#if accepted && invitation}
		<Panel title={$_('account.invitation.accepted')} tone="success" focus testid="link-done">
			<p>
				{$_(`account.invitation.now.${invitation.type}`, {
					values: { name: invitation.objectName }
				})}
			</p>
			<LinkButton to={target}>{$_('account.invitation.continue')}</LinkButton>
		</Panel>
	{:else if invitation}
		<div data-testid="invitation-preview" data-type={invitation.type}>
			<p class="what">
				{$_(`account.invitation.what.${invitation.type}`, {
					values: { name: invitation.objectName }
				})}
			</p>
			<p class="meta">
				{$_('account.invitation.expires', {
					values: { date: formatDate(invitation.expiresAt, $locale ?? 'fr') }
				})}
			</p>
			{#if failure}
				<div role="alert">
					<Notice title={failure} tone="error" testid="link-failure">
						{#if mismatch}
							<p>
								{$_('account.invitation.mismatch', {
									values: { email: session.account?.email ?? '' }
								})}
							</p>
							<ActionButton kind="tertiary" write={false} onclick={() => void switchAccount()}>
								{$_('account.invitation.switch')}
							</ActionButton>
						{/if}
					</Notice>
				</div>
			{/if}
			{#if session.authenticated}
				<p>
					{$_('account.invitation.as', { values: { name: session.account?.displayName ?? '' } })}
				</p>
				<div class="actions">
					<ActionButton onclick={() => void accept()} loading={busy} testid="link-submit">
						{$_('account.invitation.accept')}
					</ActionButton>
					<LinkButton to="/account/invitations" kind="tertiary">
						{$_('account.invitation.later')}
					</LinkButton>
				</div>
			{:else}
				<p>{$_('account.invitation.needAccount')}</p>
				<div class="actions">
					<LinkButton to="/account/login" testid="to-login">
						{$_('session.login.submit')}
					</LinkButton>
					{#if instance.info}
						<LinkButton to="/account/register" kind="tertiary" testid="to-register">
							{$_('account.register.title')}
						</LinkButton>
					{/if}
				</div>
			{/if}
		</div>
	{:else if failure || !token}
		<Panel
			title={$_(failure ? 'account.link.refused' : 'account.link.missing')}
			tone="error"
			testid="link-failure"
		>
			<p>{failure ?? $_('account.link.missingText')}</p>
			<p>{$_('account.invitation.askAgain')}</p>
		</Panel>
	{:else}
		<LoadingState />
	{/if}
</Page>

<style>
	.what {
		max-width: 44rem;
		font-size: 1.125rem;
	}
	.meta {
		margin: 0.25rem 0 1.5rem;
		color: var(--cds-text-secondary, #525252);
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem;
		margin-top: 1rem;
	}
</style>
