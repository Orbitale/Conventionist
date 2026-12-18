<script lang="ts" generics="T">
	/** Gabarit d'une page de lien signé : lien absent, lecture, échec, puis contenu. */
	import { InlineNotification } from 'carbon-components-svelte';
	import type { Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import Page from '#lib/ui/Page.svelte';
	import LoadingState from '#lib/ui/states/LoadingState.svelte';
	import type { LinkPage } from './link.svelte.ts';
	import LinkButton from './LinkButton.svelte';
	import Panel from './Panel.svelte';

	let {
		link,
		title,
		children,
		recover = undefined
	}: {
		link: LinkPage<T>;
		title: string;
		children: Snippet<[T]>;
		/** Page où redemander un lien valable. */
		recover?: { to: string; label: string };
	} = $props();
</script>

<svelte:head><meta name="referrer" content="no-referrer" /></svelte:head>

<Page {title}>
	{#if link.data !== undefined}
		{#if link.actionError}
			<div role="alert" data-testid="link-action-error">
				<InlineNotification
					kind="error"
					lowContrast
					hideCloseButton
					title={$_('public.link.actionFailed')}
					subtitle={link.actionError}
				/>
			</div>
		{/if}
		{@render children(link.data)}
	{:else if link.loading}
		<LoadingState />
	{:else}
		<Panel
			title={link.token ? $_('public.link.cannotOpen') : $_('public.link.missing')}
			tone="error"
			testid="link-failure"
		>
			<p>{link.failure ?? $_('public.link.missingText')}</p>
			<div class="actions">
				{#if link.token}
					<ActionButton kind="tertiary" write={false} onclick={link.retry}>
						{$_('ui.states.retry')}
					</ActionButton>
				{/if}
				{#if recover}
					<LinkButton to={recover.to} kind="tertiary">{recover.label}</LinkButton>
				{/if}
			</div>
		</Panel>
	{/if}
</Page>

<style>
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem;
	}
</style>
