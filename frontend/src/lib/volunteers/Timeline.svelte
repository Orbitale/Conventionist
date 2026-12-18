<script lang="ts" module>
	import type { Period } from '#lib/schedule/days.ts';

	export type TimelineRow<T> = { id: string; label: string; hint?: string; items: T[] };
	export type TimelineGroup<T> = {
		id: string;
		label: string;
		color?: string | undefined;
		rows: TimelineRow<T>[];
	};
</script>

<script lang="ts" generics="T extends Period & { id: string }">
	/**
	 * Frise d'un jour : une ligne par poste, regroupées par équipe. Seule la frise défile en largeur,
	 * jamais la page ; la même information existe toujours en liste (FS A11Y-05).
	 */
	import type { Snippet } from 'svelte';
	import { axisOf, positionOn } from './axis.ts';
	import { lanes } from './staffing.ts';

	let {
		groups,
		day,
		timeZone,
		label,
		item,
		laneHeight = 3.25
	}: {
		groups: TimelineGroup<T>[];
		day: string;
		timeZone: string;
		/** Nom de la région, déjà traduit. */
		label: string;
		item: Snippet<[T]>;
		/** Hauteur d'un élément, en rem. */
		laneHeight?: number;
	} = $props();

	const axis = $derived(
		axisOf(
			groups.flatMap((group) => group.rows.flatMap((row) => row.items)),
			timeZone,
			day
		)
	);
	const hours = $derived(
		Array.from({ length: axis.end - axis.start }, (_, index) => axis.start + index)
	);
</script>

<!-- svelte-ignore a11y_no_noninteractive_tabindex (zone défilante : atteignable au clavier) -->
<div class="timeline" role="region" aria-label={label} tabindex="0" data-testid="timeline">
	<div class="inner" style:--hours={hours.length}>
		<div class="line ruler" aria-hidden="true">
			<div class="head"></div>
			<div class="track">
				{#each hours as hour, index (hour)}
					<span style:left="{(index / hours.length) * 100}%">
						{String(hour % 24).padStart(2, '0')}:00
					</span>
				{/each}
			</div>
		</div>
		{#each groups as group (group.id)}
			<div class="group" role="group" aria-label={group.label}>
				<p class="group-name">
					<span class="swatch" style:background={group.color ?? 'transparent'}></span>
					<span>{group.label}</span>
				</p>
				{#each group.rows as row (row.id)}
					{const placed = $derived(lanes(row.items))}
					<div class="line">
						<div class="head">
							<strong>{row.label}</strong>
							{#if row.hint}<span>{row.hint}</span>{/if}
						</div>
						<ul
							class="track"
							aria-label={row.label}
							style:height="{Math.max(1, ...placed.map(({ lane }) => lane + 1)) * laneHeight +
								0.5}rem"
						>
							{#each placed as { item: entry, lane } (entry.id)}
								{const position = $derived(positionOn(axis, entry, timeZone, day))}
								<li
									style:left="{position.left}%"
									style:width="{position.width}%"
									style:top="{lane * laneHeight + 0.25}rem"
									style:height="{laneHeight - 0.25}rem"
								>
									{@render item(entry)}
								</li>
							{/each}
						</ul>
					</div>
				{/each}
			</div>
		{/each}
	</div>
</div>

<style>
	.timeline {
		--head: 11rem;
		position: relative;
		overflow-x: auto;
		border: 1px solid var(--cds-border-subtle, #c6c6c6);
		background: var(--cds-background, #fff);
	}
	.timeline:focus-visible {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: 1px;
	}
	.inner {
		min-width: calc(var(--head) + var(--hours) * 4.25rem);
	}
	.line {
		display: grid;
		grid-template-columns: var(--head) 1fr;
		border-top: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.ruler {
		border-top: 0;
	}
	.head {
		position: sticky;
		z-index: 2;
		left: 0;
		display: flex;
		flex-direction: column;
		justify-content: center;
		padding: 0.375rem 0.75rem;
		border-right: 1px solid var(--cds-border-subtle, #c6c6c6);
		background: var(--cds-background, #fff);
		font-size: 0.875rem;
		line-height: 1.25;
		overflow-wrap: anywhere;
	}
	.head span {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.75rem;
	}
	.track {
		position: relative;
		margin: 0;
		padding: 0;
		background-image: linear-gradient(
			to right,
			var(--cds-border-subtle, #c6c6c6) 1px,
			transparent 1px
		);
		background-size: calc(100% / var(--hours)) 100%;
		list-style: none;
	}
	.ruler .track {
		height: 1.75rem;
	}
	.ruler span {
		position: absolute;
		padding: 0.375rem 0.25rem;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.75rem;
		font-variant-numeric: tabular-nums;
	}
	li {
		position: absolute;
		padding-inline: 1px;
		container-type: inline-size;
	}
	.group-name {
		display: flex;
		border-top: 1px solid var(--cds-border-strong, #8d8d8d);
		background: var(--cds-layer-01, #f4f4f4);
		font-size: 0.8125rem;
		font-weight: 600;
	}
	.group-name span:last-child {
		position: sticky;
		left: 0;
		padding: 0.25rem 0.75rem;
	}
	.swatch {
		flex: none;
		width: 0.375rem;
	}
	@media (max-width: 41.98rem) {
		.timeline {
			--head: 7.5rem;
		}
		.head {
			padding-inline: 0.5rem;
		}
	}
</style>
