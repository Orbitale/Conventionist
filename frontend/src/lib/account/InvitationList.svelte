<script lang="ts">
	/** Invitations à accepter ou refuser (FS ROL-04, CPT-07) : accueil et page « Invitations ». */
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		acceptMyInvitation,
		declineMyInvitation
	} from '#lib/api/generated/endpoints/my-invitation/my-invitation.ts';
	import { formatDate } from '#lib/i18n/format.ts';
	import { loadSession } from '#lib/session/session.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { confirm, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import CardList from './CardList.svelte';
	import { notifyAccountError } from './errors.ts';
	import ItemCard from './ItemCard.svelte';
	import type { MyInvitation } from './types.ts';

	let {
		invitations,
		onchanged,
		headingLevel = 3
	}: {
		invitations: readonly MyInvitation[];
		onchanged: () => Promise<void>;
		headingLevel?: 2 | 3;
	} = $props();
	let busy = $state<string>();

	async function answer(invitation: MyInvitation, accept: boolean) {
		if (!accept) {
			const sure = await confirm({
				title: $_('account.invitation.declineTitle'),
				message: $_(`account.invitation.what.${invitation.type}`, {
					values: { name: invitation.objectName }
				}),
				confirmLabel: $_('account.invitation.decline'),
				danger: true
			});
			if (!sure) return;
		}
		busy = invitation.id;
		try {
			await api((accept ? acceptMyInvitation : declineMyInvitation)(invitation.id, {}));
			notifySuccess(
				accept
					? $_(`account.invitation.now.${invitation.type}`, {
							values: { name: invitation.objectName }
						})
					: $_('account.invitation.declined')
			);
			// Les menus suivent les nouveaux droits.
			if (accept) await loadSession(true);
		} catch (error) {
			notifyAccountError(error);
		} finally {
			busy = undefined;
			await onchanged();
		}
	}
</script>

<CardList items={invitations} key={({ id }) => id} testid="invitations">
	{#snippet children(invitation)}
		<ItemCard title={invitation.objectName} {headingLevel} accent testid="invitation">
			<p>
				{$_(`account.invitation.what.${invitation.type}`, {
					values: { name: invitation.objectName }
				})}
			</p>
			<p class="meta">
				{$_('account.invitation.expires', {
					values: { date: formatDate(invitation.expiresAt, $locale ?? 'fr') }
				})}
			</p>
			{#snippet actions()}
				<ActionButton
					size="field"
					loading={busy === invitation.id}
					onclick={() => void answer(invitation, true)}
					testid="invitation-accept"
				>
					{$_('account.invitation.accept')}<span class="bx--visually-hidden">
						&nbsp;: {invitation.objectName}
					</span>
				</ActionButton>
				<ActionButton
					kind="ghost"
					size="field"
					disabled={busy === invitation.id}
					onclick={() => void answer(invitation, false)}
					testid="invitation-decline"
				>
					{$_('account.invitation.decline')}<span class="bx--visually-hidden">
						&nbsp;: {invitation.objectName}
					</span>
				</ActionButton>
			{/snippet}
		</ItemCard>
	{/snippet}
</CardList>
