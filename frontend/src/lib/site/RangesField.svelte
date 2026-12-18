<script lang="ts">
	/** Liste de plages horaires, avec ajout et retrait (disponibilités, horaires proposés). */
	import Add from 'carbon-icons-svelte/lib/Add.svelte';
	import { tick } from 'svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import RangeFields from './RangeFields.svelte';
	import type { RangeDraft } from './ranges.ts';

	let {
		ranges,
		days,
		timeZone,
		label,
		itemLabel,
		addLabel,
		onchange,
		commentLabel = undefined,
		id = undefined,
		error = undefined,
		testid = undefined
	}: {
		ranges: RangeDraft[];
		days: readonly { day: string; phase: 'before' | 'event' | 'after' }[];
		timeZone: string;
		/** Nom du groupe de plages : « Vos disponibilités ». */
		label: string;
		itemLabel: (number: number) => string;
		addLabel: string;
		onchange: (ranges: RangeDraft[]) => void;
		/** Présent : chaque plage accepte une précision libre, sous ce libellé. */
		commentLabel?: string;
		/** Identifiant ciblé par le récapitulatif d'erreurs. */
		id?: string;
		error?: string;
		testid?: string;
	} = $props();

	let root = $state<HTMLElement>();

	async function add() {
		const previous = ranges[ranges.length - 1];
		const day =
			previous?.day ?? days.find(({ phase }) => phase === 'event')?.day ?? days[0]?.day ?? '';
		onchange([...ranges, { key: crypto.randomUUID(), day, from: '', to: '' }]);
		await tick();
		root?.querySelector<HTMLElement>('fieldset:last-of-type select')?.focus();
	}

	async function remove(key: string) {
		onchange(ranges.filter((range) => range.key !== key));
		await tick();
		// Le bouton pressé a disparu : le focus va sur « Ajouter ».
		root?.querySelector<HTMLElement>('.add button')?.focus();
	}
</script>

<!-- svelte-ignore a11y_no_noninteractive_tabindex (toujours -1 : cible du récapitulatif d’erreurs) -->
<div
	class="ranges"
	bind:this={root}
	{id}
	tabindex={id ? -1 : undefined}
	role="group"
	aria-describedby={error && id ? `${id}-error` : undefined}
	aria-label={label}
	data-testid={testid}
>
	{#each ranges as range, index (range.key)}
		<RangeFields
			{range}
			{days}
			{timeZone}
			{commentLabel}
			legend={itemLabel(index + 1)}
			onchange={(next) =>
				onchange(ranges.map((candidate) => (candidate.key === next.key ? next : candidate)))}
			onremove={() => void remove(range.key)}
		/>
	{/each}
	{#if error && id}<p class="error" id={`${id}-error`}>{error}</p>{/if}
	<div class="add">
		<ActionButton kind="tertiary" size="field" icon={Add} write={false} onclick={() => void add()}>
			{addLabel}
		</ActionButton>
	</div>
</div>

<style>
	.ranges {
		display: grid;
		gap: 0.75rem;
		min-width: 0;
	}
	.error {
		margin: 0;
		color: var(--cds-text-error, #da1e28);
		font-size: 0.875rem;
	}
	.add :global(.bx--btn) {
		max-width: 100%;
	}
</style>
