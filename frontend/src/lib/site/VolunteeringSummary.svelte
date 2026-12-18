<script lang="ts">
	/** État d'une candidature : réponse de l'équipe, missions, souhaits, disponibilités. */
	import { _, locale } from 'svelte-i18n';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { longRange } from './format.ts';
	import type { EventPlaces } from './place.ts';
	import PlaceLink from './PlaceLink.svelte';
	import TimezoneNotice from './TimezoneNotice.svelte';
	import type { VolunteeringByLink } from './types.ts';

	let {
		volunteer,
		places = undefined,
		onwithdraw = undefined,
		onresign = undefined
	}: {
		volunteer: VolunteeringByLink;
		/** Plans de l'évènement : situent les missions (BEN-04). */
		places?: EventPlaces;
		onwithdraw?: (id: string, name: string) => void;
		onresign?: (id: string, name: string) => void;
	} = $props();

	const when = (period: { startsAt: string; endsAt: string }) =>
		longRange(period, volunteer.timezone, $locale ?? 'fr');
	const assignments = $derived(
		volunteer.assignments.filter(({ status }) => status !== 'resigned' && status !== 'removed')
	);
</script>

<div data-testid="volunteering-summary" data-status={volunteer.status}>
	<p class="event">
		<AppLink to={`/e/${volunteer.eventSlug}`} class="bx--link">{volunteer.eventName}</AppLink>
	</p>
	<p>
		{volunteer.name} — <strong>{$_(`public.volunteering.status.${volunteer.status}`)}</strong>
	</p>
	{#if volunteer.decisionMessage}
		<div class="decision" data-testid="decision-message">
			<strong>{$_('public.volunteering.decisionMessage')}</strong>
			<p>{volunteer.decisionMessage}</p>
		</div>
	{/if}
	<TimezoneNotice
		timeZone={volunteer.timezone}
		at={volunteer.wishes[0]?.startsAt ??
			volunteer.availabilities[0]?.startsAt ??
			new Date().toISOString()}
	/>

	{#if assignments.length > 0}
		<h2>{$_('public.volunteering.assignments')}</h2>
		<ul data-testid="assignments">
			{#each assignments as assignment (assignment.id)}
				<li>
					<div>
						<strong>{assignment.postName}</strong><br />
						{when(assignment)}
						{#if assignment.locationFullName}
							<br />{assignment.locationFullName}
							<PlaceLink
								slug={volunteer.eventSlug}
								{places}
								locationId={assignment.locationId}
								name={assignment.locationFullName}
							/>
						{/if}
						{#if assignment.instructions}<br />{assignment.instructions}{/if}
					</div>
					{#if onresign && assignment.status === 'assigned'}
						<ActionButton
							kind="ghost"
							size="field"
							onclick={() => onresign(assignment.id, `${assignment.postName}, ${when(assignment)}`)}
						>
							{$_('public.volunteering.resign')}<span class="bx--visually-hidden">
								: {assignment.postName}, {when(assignment)}
							</span>
						</ActionButton>
					{/if}
				</li>
			{/each}
		</ul>
	{/if}

	<h2>{$_('public.volunteer.wishes')}</h2>
	{#if volunteer.anywhere}<p>{$_('public.volunteer.anywhere')}</p>{/if}
	{#if volunteer.wishes.length > 0}
		<ul data-testid="wish-list">
			{#each volunteer.wishes as wish (wish.id)}
				<li>
					<div>
						<strong>{wish.postName}</strong> — {$_(`public.volunteering.wish.${wish.status}`)}<br />
						{when(wish)}
						{#if !wish.shiftId}<br /><em>{$_('public.volunteering.proposed')}</em>{/if}
						{#if wish.comment}<br />{wish.comment}{/if}
					</div>
					{#if onwithdraw && wish.status === 'pending'}
						<ActionButton
							kind="ghost"
							size="field"
							onclick={() => onwithdraw(wish.id, `${wish.postName}, ${when(wish)}`)}
						>
							{$_('public.volunteering.withdrawWish')}<span class="bx--visually-hidden">
								: {wish.postName}, {when(wish)}
							</span>
						</ActionButton>
					{/if}
				</li>
			{/each}
		</ul>
	{:else if !volunteer.anywhere}
		<p>{$_('public.volunteering.noWish')}</p>
	{/if}

	{#if volunteer.availabilities.length > 0 || volunteer.availabilityComment}
		<h2>{$_('public.volunteer.availabilities')}</h2>
		<ul data-testid="availability-list">
			{#each volunteer.availabilities as range, index (index)}
				<li>{when(range)}</li>
			{/each}
		</ul>
		{#if volunteer.availabilityComment}<p>{volunteer.availabilityComment}</p>{/if}
	{/if}
</div>

<style>
	h2 {
		margin: 1.5rem 0 0.75rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	p {
		margin: 0 0 0.5rem;
	}
	.decision {
		max-width: 44rem;
		margin-bottom: 1rem;
		padding: 0.75rem 1rem;
		border-left: 4px solid var(--cds-border-strong, #8d8d8d);
		background: var(--cds-layer, #f4f4f4);
	}
	.decision p {
		margin: 0.25rem 0 0;
		white-space: pre-line;
		overflow-wrap: anywhere;
	}
	.event :global(a) {
		font-size: 1.125rem;
	}
	ul {
		display: grid;
		gap: 0.5rem;
		max-width: 44rem;
		margin-bottom: 1rem;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		align-items: center;
		justify-content: space-between;
		padding: 0.75rem 1rem;
		background: var(--cds-layer, #f4f4f4);
		line-height: 1.5;
	}
</style>
