<script lang="ts">
	/**
	 * Refus motivé d'une suppression, d'une dépublication ou d'un déplacement (409 `has_dependents`,
	 * `slot_overlap` — FS RT-03, LIEU-06, PLAN-11) : NOMME ce qui bloque, borné à ce que le compte
	 * peut lire, et compte le reste (SEC-21).
	 */
	import { InlineNotification } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import type { Blockers } from './conflicts.ts';

	let {
		title,
		blockers,
		onclose = undefined
	}: { title: string; blockers: Blockers; onclose?: () => void } = $props();
</script>

<div class="blocked" data-testid="blocked-notice">
	<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
	<InlineNotification
		kind="error"
		lowContrast
		{title}
		hideCloseButton={!onclose}
		closeButtonDescription={$_('ui.close')}
		statusIconDescription={$_('venues.blocked.icon')}
		on:close={() => onclose?.()}
	>
		{#snippet subtitleChildren()}
			<div>
				{#if blockers.items.length > 0}
					<p>{$_('venues.blocked.intro')}</p>
					<ul>
						{#each blockers.items as item, index (index)}
							<li>
								{#if item.objectType}
									{$_(`venues.blocked.types.${item.objectType}`, {
										default: $_('venues.blocked.types.other')
									})} :
								{/if}
								<strong>{item.label}</strong>
							</li>
						{/each}
					</ul>
				{/if}
				{#if blockers.hiddenCount > 0}
					<p>
						{$_(
							blockers.items.length > 0 ? 'venues.blocked.hiddenMore' : 'venues.blocked.hiddenOnly',
							{
								values: { count: blockers.hiddenCount }
							}
						)}
					</p>
				{/if}
				{#if blockers.items.length === 0 && blockers.hiddenCount === 0}
					<p>{$_('venues.blocked.unknown')}</p>
				{/if}
			</div>
		{/snippet}
	</InlineNotification>
</div>

<style>
	.blocked :global(.bx--inline-notification) {
		max-width: none;
	}
	ul {
		margin: 0.25rem 0;
		padding-left: 1.25rem;
		list-style: disc;
	}
</style>
