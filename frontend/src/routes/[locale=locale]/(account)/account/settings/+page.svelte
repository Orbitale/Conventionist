<script lang="ts">
	/** Mon compte (FS CPT-04 à CPT-06, CPT-10) : une rubrique par besoin, sommaire en tête. */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { getMe } from '#lib/api/generated/endpoints/me/me.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import AuthSessionsPanel from '#lib/account/AuthSessionsPanel.svelte';
	import DataPanel from '#lib/account/DataPanel.svelte';
	import DeletePanel from '#lib/account/DeletePanel.svelte';
	import EmailPanel from '#lib/account/EmailPanel.svelte';
	import Notice from '#lib/account/Notice.svelte';
	import PasswordPanel from '#lib/account/PasswordPanel.svelte';
	import ProfilePanel from '#lib/account/ProfilePanel.svelte';
	import ThemePanel from '#lib/account/ThemePanel.svelte';
	import TotpPanel from '#lib/account/TotpPanel.svelte';
	import { loadSession } from '#lib/session/session.svelte.ts';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const query = createQuery(() => api(getMe()));

	/** Relit le compte ici et dans l'en-tête (nom, second facteur, droits). */
	async function refresh() {
		await Promise.all([query.reload(), loadSession(true)]);
	}
</script>

<Page title={$_('account.settings.title')} subtitle={query.data?.ownEmail}>
	<QueryView {query}>
		{#snippet children(me)}
			{#if me.demoLocked}
				<Notice title={$_('account.settings.demoTitle')} tone="warning" testid="demo-locked">
					<p>{$_('account.settings.demoText')}</p>
				</Notice>
			{/if}
			<ProfilePanel {me} onsaved={refresh} />
			<ThemePanel />
			{#if !me.demoLocked}
				<EmailPanel email={me.ownEmail} />
				<PasswordPanel />
				<TotpPanel {me} onchanged={refresh} />
			{/if}
			<AuthSessionsPanel />
			{#if !me.demoLocked}
				<DataPanel />
				<DeletePanel />
			{/if}
		{/snippet}
	</QueryView>
</Page>
