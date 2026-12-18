<script lang="ts">
	/** Appareils connectés (FS CPT-05) : en déconnecter un, ou tous les autres. */
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		listMyAuthSessions,
		revokeMyAuthSession,
		revokeMyOtherAuthSessions
	} from '#lib/api/generated/endpoints/my-auth-session/my-auth-session.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { formatDateTime } from '#lib/i18n/format.ts';
	import { withReauthentication } from '#lib/session/reauth.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { confirm, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import { collection } from '#lib/ui/list/hydra.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import CardList from './CardList.svelte';
	import { notifyAccountError } from './errors.ts';
	import ItemCard from './ItemCard.svelte';
	import Section from './Section.svelte';
	import StatusTag from './StatusTag.svelte';
	import type { MyAuthSession } from './types.ts';

	const query = createQuery(async () =>
		collection<MyAuthSession>(await api(listMyAuthSessions()))
			.member.slice()
			.sort(
				(a, b) =>
					Number(b.current) - Number(a.current) ||
					Date.parse(b.lastActiveAt) - Date.parse(a.lastActiveAt)
			)
	);
	let busy = $state<string>();

	const at = (value: string) => formatDateTime(value, $locale ?? 'fr');

	async function run(key: string, work: () => Promise<unknown>, done: string) {
		busy = key;
		try {
			await work();
			notifySuccess(done);
		} catch (error) {
			notifyAccountError(error);
		} finally {
			busy = undefined;
			await query.reload();
		}
	}

	async function revokeAll() {
		const accepted = await confirm({
			title: $_('account.sessions.allTitle'),
			message: $_('account.sessions.allText'),
			confirmLabel: $_('account.sessions.all'),
			danger: true
		});
		if (!accepted) return;
		await run(
			'all',
			() => withReauthentication(() => api(revokeMyOtherAuthSessions({}))),
			$_('account.sessions.allDone')
		);
	}
</script>

<Section
	title={$_('account.sessions.title')}
	intro={$_('account.sessions.text')}
	testid="sessions-panel"
>
	<QueryView {query}>
		{#snippet children(sessions)}
			<CardList items={sessions} key={({ id }) => id}>
				{#snippet children(item)}
					<ItemCard title={item.device || $_('account.sessions.unknown')} testid="auth-session">
						{#snippet tags()}
							{#if item.current}
								<StatusTag tone="success" label={$_('account.sessions.current')} />
							{/if}
						{/snippet}
						<p class="meta">
							{$_(item.transport === 'app' ? 'account.sessions.app' : 'account.sessions.web')} ·
							{$_('account.sessions.active', { values: { date: at(item.lastActiveAt) } })}
						</p>
						<p class="meta">
							{$_('account.sessions.since', { values: { date: at(item.createdAt) } })}
						</p>
						{#snippet actions()}
							{#if !item.current}
								<ActionButton
									kind="ghost"
									size="field"
									loading={busy === item.id}
									onclick={() =>
										void run(
											item.id,
											() => api(revokeMyAuthSession(item.id)),
											$_('account.sessions.revoked')
										)}
									testid="revoke-session"
								>
									{$_('account.sessions.revoke')}<span class="bx--visually-hidden">
										&nbsp;: {item.device}, {at(item.createdAt)}
									</span>
								</ActionButton>
							{/if}
						{/snippet}
					</ItemCard>
				{/snippet}
			</CardList>
			{#if sessions.length > 1}
				<div class="all">
					<ActionButton
						kind="danger-tertiary"
						loading={busy === 'all'}
						onclick={() => void revokeAll()}
						testid="revoke-all"
					>
						{$_('account.sessions.all')}
					</ActionButton>
				</div>
			{/if}
		{/snippet}
	</QueryView>
</Section>

<style>
	.all {
		margin-top: 1rem;
	}
</style>
