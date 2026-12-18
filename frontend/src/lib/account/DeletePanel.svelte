<script lang="ts">
	/** Supprimer son compte (FS CPT-06) : effets annoncés, blocages expliqués un par un. */
	import { tick } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { deleteMyAccount } from '#lib/api/generated/endpoints/me/me.ts';
	import { withReauthentication } from '#lib/session/reauth.svelte.ts';
	import { logout } from '#lib/session/session.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { confirm, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import { BLOCKER_CODES, blockerPath, blockersOf, type Blocker } from './deletion.ts';
	import { notifyAccountError } from './errors.ts';
	import { navigate } from './navigate.ts';
	import Notice from './Notice.svelte';
	import Section from './Section.svelte';

	let busy = $state(false);
	let blockers = $state.raw<Blocker[]>();
	let report = $state<HTMLElement>();

	const label = ({ code }: Blocker) =>
		$_(`account.delete.blocker.${BLOCKER_CODES.includes(code) ? code : 'other'}`);

	async function remove() {
		const accepted = await confirm({
			title: $_('account.delete.confirmTitle'),
			message: $_('account.delete.confirmText'),
			confirmLabel: $_('account.delete.action'),
			danger: true
		});
		if (!accepted) return;
		busy = true;
		blockers = undefined;
		try {
			await withReauthentication(() => api(deleteMyAccount({})));
			await logout();
			notifySuccess($_('account.delete.done'));
			await navigate('/');
		} catch (error) {
			blockers = blockersOf(error);
			if (blockers) {
				await tick();
				report?.focus();
			} else notifyAccountError(error);
		} finally {
			busy = false;
		}
	}
</script>

<Section title={$_('account.delete.title')} intro={$_('account.delete.text')} testid="delete-panel">
	{#if blockers}
		<div bind:this={report} tabindex="-1" role="alert">
			<Notice title={$_('account.delete.blocked')} tone="error" testid="delete-blocked">
				<ul>
					{#each blockers as blocker (`${blocker.code}-${blocker.objectId}`)}
						{const path = $derived(blockerPath(blocker))}
						<li data-code={blocker.code}>
							{#if path}
								<AppLink to={path} class="bx--link">{blocker.label}</AppLink>
							{:else}
								<strong>{blocker.label}</strong>
							{/if}
							— {label(blocker)}
						</li>
					{/each}
				</ul>
			</Notice>
		</div>
	{/if}
	<ActionButton
		kind="danger-tertiary"
		loading={busy}
		onclick={() => void remove()}
		testid="delete-account"
	>
		{$_('account.delete.action')}
	</ActionButton>
</Section>

<style>
	div:focus {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: 2px;
	}
</style>
