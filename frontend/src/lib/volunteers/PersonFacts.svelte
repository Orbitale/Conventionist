<script lang="ts">
	/** Ce qu'une personne a déclaré : disponibilités, compétences, message, plages souhaitées. */
	import { _, locale } from 'svelte-i18n';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import { whenText } from './format.ts';
	import type { Person } from './types.ts';

	let { person, withWishes = false }: { person: Person; withWishes?: boolean } = $props();

	const workspace = useEvent();
	const zone = $derived(workspace.summary.timezone);
	const lang = $derived($locale ?? DEFAULT_LOCALE);
	const pending = $derived(person.wishes.filter(({ status }) => status === 'pending'));
</script>

<dl>
	<div>
		<dt>{$_('volunteers.people.availabilities')}</dt>
		<dd>
			{#if person.availabilities.length === 0}
				{$_('volunteers.people.noAvailability')}
			{:else}
				<ul>
					{#each person.availabilities as range (range.startsAt)}
						<li>{whenText(range, zone, lang)}</li>
					{/each}
				</ul>
			{/if}
			{#if person.availabilityComment}<p>« {person.availabilityComment} »</p>{/if}
		</dd>
	</div>
	{#if withWishes && (pending.length > 0 || person.anywhere)}
		<div>
			<dt>{$_('volunteers.people.wishes')}</dt>
			<dd>
				<ul>
					{#each pending as wish (wish.id)}
						<li>{wish.postName} · {whenText(wish, zone, lang)}</li>
					{/each}
					{#if person.anywhere}<li>{$_('volunteers.people.anywhere')}</li>{/if}
				</ul>
			</dd>
		</div>
	{/if}
	{#if person.skills}
		<div>
			<dt>{$_('volunteers.people.skills')}</dt>
			<dd>{person.skills}</dd>
		</div>
	{/if}
	{#if person.message}
		<div>
			<dt>{$_('volunteers.people.personMessage')}</dt>
			<dd>{person.message}</dd>
		</div>
	{/if}
</dl>

<style>
	dl {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr));
		gap: 0.75rem 2rem;
		margin: 0;
		font-size: 0.875rem;
	}
	dt {
		color: var(--cds-text-secondary, #525252);
	}
	dd {
		margin: 0;
		overflow-wrap: anywhere;
		white-space: pre-line;
	}
	dd p {
		font-size: inherit;
	}
	dd ul,
	dd p {
		margin: 0;
		padding: 0;
		list-style: none;
		white-space: normal;
	}
</style>
