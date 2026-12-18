<script lang="ts">
	/**
	 * Qui affecter à ce créneau ? Personnes acceptées, les mieux placées d'abord : ce qu'elles
	 * souhaitent, leurs disponibilités, leurs heures déjà prévues, et le conflit s'il y en a un.
	 */
	import { Search } from 'carbon-components-svelte';
	import CheckmarkOutline from 'carbon-icons-svelte/lib/CheckmarkOutline.svelte';
	import Favorite from 'carbon-icons-svelte/lib/FavoriteFilled.svelte';
	import Misuse from 'carbon-icons-svelte/lib/MisuseOutline.svelte';
	import Time from 'carbon-icons-svelte/lib/Time.svelte';
	import WarningAlt from 'carbon-icons-svelte/lib/WarningAlt.svelte';
	import { _, locale } from 'svelte-i18n';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import { timeRange } from '#lib/schedule/days.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { assignPerson } from './actions.ts';
	import { hoursText } from './format.ts';
	import { rankPeople } from './staffing.ts';
	import type { AcceptedPerson, Shift } from './types.ts';

	let {
		shift,
		people,
		onassigned
	}: {
		shift: Shift;
		people: readonly AcceptedPerson[];
		onassigned: () => void | Promise<void>;
	} = $props();

	const STEP = 20;
	const workspace = useEvent();
	const zone = $derived(workspace.summary.timezone);
	const lang = $derived($locale ?? DEFAULT_LOCALE);
	const plain = (text: string) =>
		text
			.normalize('NFD')
			.replaceAll(/\p{Diacritic}/gu, '')
			.toLowerCase();

	let search = $state('');
	let limit = $state(STEP);
	let busy = $state<string>();
	const ranked = $derived(rankPeople(people, shift));
	const found = $derived(
		ranked.filter(({ person }) =>
			plain(`${person.name} ${person.skills ?? ''}`).includes(plain(search.trim()))
		)
	);

	async function assign(person: AcceptedPerson, outside: boolean) {
		busy = person.id;
		try {
			if (await assignPerson(shift, person, outside)) await onassigned();
		} finally {
			busy = undefined;
		}
	}
</script>

{#if ranked.length === 0}
	<p class="muted">
		{$_(workspace.manager ? 'volunteers.assign.nobody' : 'volunteers.assign.nobodyLead')}
	</p>
{:else}
	{#if ranked.length > 8}
		<div class="search">
			<Search
				size="lg"
				labelText={$_('volunteers.assign.search')}
				placeholder={$_('volunteers.assign.search')}
				bind:value={search}
			/>
		</div>
	{/if}
	<p class="bx--visually-hidden" role="status">
		{$_('volunteers.assign.found', { values: { count: found.length } })}
	</p>
	<ul data-testid="candidates">
		{#each found.slice(0, limit) as { person, fit } (person.id)}
			<li data-testid="candidate" data-verdict={fit.verdict}>
				<div class="who">
					<strong>{person.name}</strong>
					<ul class="facts">
						{#if fit.wish !== 'none'}
							<li class="wish">
								<Favorite size={16} aria-hidden="true" />{$_(`volunteers.fit.wish.${fit.wish}`)}
							</li>
						{/if}
						{#if fit.clashes.length > 0}
							<li class="bad">
								<Misuse size={16} aria-hidden="true" />
								{$_('volunteers.fit.clash', {
									values: {
										list: fit.clashes
											.map((clash) => `${clash.postName} ${timeRange(clash, zone)}`)
											.join(', ')
									}
								})}
							</li>
						{:else}
							<li class={fit.availability}>
								{#if fit.availability === 'no'}
									<WarningAlt size={16} aria-hidden="true" />
								{:else}
									<CheckmarkOutline size={16} aria-hidden="true" />
								{/if}
								{$_(`volunteers.fit.availability.${fit.availability}`)}
							</li>
						{/if}
						<li>
							<Time size={16} aria-hidden="true" />
							{$_('volunteers.fit.hours', { values: { hours: hoursText(fit.hours, lang) } })}
						</li>
					</ul>
					{#if person.availabilityComment}<p>« {person.availabilityComment} »</p>{/if}
					{#if person.skills}<p>{person.skills}</p>{/if}
				</div>
				{#if fit.verdict !== 'blocked'}
					<ActionButton
						kind={fit.verdict === 'ready' ? 'tertiary' : 'ghost'}
						size="small"
						loading={busy === person.id}
						disabled={busy !== undefined}
						onclick={() => void assign(person, fit.verdict === 'force')}
						testid="assign"
					>
						{$_(fit.verdict === 'ready' ? 'volunteers.assign.action' : 'volunteers.assign.force')}
						<span class="bx--visually-hidden">: {person.name}</span>
					</ActionButton>
				{/if}
			</li>
		{:else}
			<li>{$_('volunteers.assign.noMatch')}</li>
		{/each}
	</ul>
	{#if found.length > limit}
		<ActionButton kind="ghost" write={false} onclick={() => (limit += STEP)}>
			{$_('volunteers.assign.more', { values: { count: found.length - limit } })}
		</ActionButton>
	{/if}
{/if}

<style>
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.search {
		max-width: 28rem;
		margin-bottom: 0.75rem;
	}
	[data-testid='candidates'] {
		border-top: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	[data-testid='candidates'] > li {
		display: flex;
		gap: 0.5rem 1rem;
		align-items: center;
		justify-content: space-between;
		padding-block: 0.75rem;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.who {
		min-width: 0;
		overflow-wrap: anywhere;
	}
	.who p {
		margin: 0.25rem 0 0;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.facts {
		display: flex;
		flex-wrap: wrap;
		gap: 0.125rem 1rem;
		margin-top: 0.25rem;
		font-size: 0.875rem;
	}
	.facts li {
		display: inline-flex;
		gap: 0.25rem;
		align-items: center;
	}
	.facts :global(svg) {
		flex: none;
	}
	.yes :global(svg) {
		fill: var(--cds-support-success, #24a148);
	}
	.wish :global(svg) {
		fill: var(--cds-link-primary, #0f62fe);
	}
	.bad :global(svg) {
		fill: var(--cds-support-error, #da1e28);
	}
	.muted {
		color: var(--cds-text-secondary, #525252);
	}
</style>
