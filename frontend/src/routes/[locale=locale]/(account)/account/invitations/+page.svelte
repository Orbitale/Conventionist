<script lang="ts">
	/** Invitations reçues (FS ROL-04). */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { listMyInvitations } from '#lib/api/generated/endpoints/my-invitation/my-invitation.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import InvitationList from '#lib/account/InvitationList.svelte';
	import type { MyInvitation } from '#lib/account/types.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { collection } from '#lib/ui/list/hydra.ts';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const query = createQuery(
		async () => collection<MyInvitation>(await api(listMyInvitations())).member
	);
</script>

<Page
	title={$_('account.invitation.listTitle')}
	subtitle={$_('account.invitation.listSubtitle', {
		values: { email: session.account?.email ?? '' }
	})}
>
	<QueryView
		{query}
		isEmpty={(items) => items.length === 0}
		emptyTitle={$_('account.invitation.empty')}
		emptyText={$_('account.invitation.emptyText')}
	>
		{#snippet children(invitations)}
			<div class="list">
				<InvitationList {invitations} headingLevel={2} onchanged={() => query.reload()} />
			</div>
		{/snippet}
	</QueryView>
</Page>

<style>
	.list {
		max-width: 52rem;
	}
</style>
