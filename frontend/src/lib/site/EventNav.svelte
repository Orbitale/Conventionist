<script lang="ts">
	/** Rubriques d'un évènement : informations, programme, plans, bénévolat. */
	import { _ } from 'svelte-i18n';
	import AppLink from '#lib/ui/AppLink.svelte';
	import type { PublicEvent } from './types.ts';

	let { event, path }: { event: PublicEvent; path: string } = $props();

	const base = $derived(`/e/${event.slug}`);
	const links = $derived([
		{ to: base, label: $_('site.nav.info') },
		{ to: `${base}/schedule`, label: $_('site.nav.schedule') },
		{ to: `${base}/maps`, label: $_('site.nav.maps') },
		...(event.volunteerApplicationsOpen
			? [{ to: `${base}/volunteer`, label: $_('site.nav.volunteer') }]
			: [])
	]);
	const isCurrent = (to: string) => path === to || (to !== base && path.startsWith(`${to}/`));
</script>

<nav aria-label={$_('site.nav.label', { values: { event: event.name } })} data-testid="event-nav">
	<ul>
		{#each links as link (link.to)}
			<li>
				<AppLink to={link.to} current={isCurrent(link.to)}>{link.label}</AppLink>
			</li>
		{/each}
	</ul>
</nav>

<style>
	ul {
		display: flex;
		flex-wrap: wrap;
		border-bottom: 1px solid var(--cds-border-subtle, #e0e0e0);
	}
	ul :global(a) {
		display: flex;
		align-items: center;
		min-height: 2.75rem;
		padding: 0 0.75rem;
		border-bottom: 3px solid transparent;
		color: var(--cds-text-secondary, #525252);
		text-decoration: none;
	}
	ul :global(a:hover) {
		border-color: var(--cds-border-strong, #8d8d8d);
		color: var(--cds-text-primary, #161616);
	}
	ul :global(a[aria-current='page']) {
		border-color: var(--cds-link-primary, #0f62fe);
		color: var(--cds-text-primary, #161616);
		font-weight: 600;
	}
	ul :global(a:focus-visible) {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: -2px;
	}
</style>
