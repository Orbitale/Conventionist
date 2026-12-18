<script lang="ts">
	/** Une séance dans une liste : heure, titre (lien), lieu, animation, durée et places. */
	import Location from 'carbon-icons-svelte/lib/Location.svelte';
	import { _ } from 'svelte-i18n';
	import AppLink from '#lib/ui/AppLink.svelte';
	import SessionBadge from './SessionBadge.svelte';
	import { durationText, hoursText, sessionName, typeText } from './session-text.ts';
	import type { PublicSession } from './types.ts';

	let {
		session,
		timeZone,
		now,
		note = undefined
	}: {
		session: PublicSession;
		timeZone: string;
		now: Date;
		/** Précision, par exemple « Dans toute la salle ». */
		note?: string;
	} = $props();

	const details = $derived(
		[
			typeText(session, $_),
			session.audience ?? '',
			session.hosts.length > 0
				? $_('site.session.with', { values: { hosts: session.hosts.join(', ') } })
				: ''
		].filter(Boolean)
	);
</script>

<li class={['session', session.status]} data-testid="session-item" data-id={session.id}>
	<p class="hours">
		<span class="range">{hoursText(session, timeZone, $_)}</span>
		<span class="duration">{durationText(session)}</span>
	</p>
	<div class="body">
		<AppLink
			to={`/e/${session.eventSlug}/sessions/${session.id}`}
			class="title"
			aria-label={sessionName(session, timeZone, now, $_)}
		>
			{session.title}
		</AppLink>
		<p class="place"><Location size={16} aria-hidden="true" /> {session.locationFullName}</p>
		<p class="details">
			{details.join(' · ')}
		</p>
		{#if note}<p class="note">{note}</p>{/if}
		{#if session.status === 'cancelled' && session.cancellationReason}
			<p class="note">{session.cancellationReason}</p>
		{/if}
	</div>
	<SessionBadge {session} {now} />
</li>

<style>
	.session {
		position: relative;
		display: grid;
		grid-template-columns: 1fr auto;
		gap: 0.25rem 1rem;
		padding: 0.875rem 1rem;
		border: 1px solid var(--cds-border-subtle, #e0e0e0);
		background: var(--cds-layer, #f4f4f4);
	}
	.session:hover {
		background: var(--cds-layer-hover, #e5e5e5);
	}
	p {
		margin: 0;
	}
	.hours {
		align-self: center;
	}
	.range {
		font-weight: 600;
	}
	.duration {
		margin-inline-start: 0.5rem;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.body {
		grid-row: 2;
		grid-column: 1 / -1;
		min-width: 0;
	}
	.session :global(.title) {
		color: var(--cds-link-primary, #0f62fe);
		font-size: 1.125rem;
		font-weight: 600;
		line-height: 1.4;
		overflow-wrap: anywhere;
		text-decoration: none;
	}
	.session:hover :global(.title) {
		text-decoration: underline;
	}
	/* Toute la carte est cliquable, sans second lien pour les lecteurs d'écran. */
	.session :global(.title)::after {
		position: absolute;
		inset: 0;
		content: '';
	}
	.session :global(.title:focus) {
		outline: none;
	}
	.session :global(.title:focus-visible)::after {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: -2px;
	}
	.cancelled :global(.title) {
		text-decoration: line-through;
	}
	.place :global(svg) {
		vertical-align: -0.2em;
	}
	.details,
	.note {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.note {
		font-style: italic;
	}
	@media (min-width: 42rem) {
		.session {
			grid-template-columns: 11rem 1fr auto;
			align-items: start;
		}
		.hours {
			align-self: start;
		}
		.duration {
			display: block;
			margin: 0;
		}
		.body {
			grid-row: 1;
			grid-column: 2;
		}
	}
</style>
