<script lang="ts">
	/**
	 * Couverture par jour et par équipe, lieu ou poste : chaque case dit ce qui est pourvu et ce qui
	 * manque, et mène au détail (créneaux à pourvoir de cette case).
	 */
	import CheckmarkOutline from 'carbon-icons-svelte/lib/CheckmarkOutline.svelte';
	import WarningAltFilled from 'carbon-icons-svelte/lib/WarningAltFilled.svelte';
	import { _, locale } from 'svelte-i18n';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import { dayLabel } from '#lib/schedule/days.ts';
	import type { Matrix, Tally } from './staffing.ts';

	let {
		matrix,
		caption,
		head,
		selected,
		onselect
	}: {
		matrix: Matrix;
		caption: string;
		/** Titre de la première colonne. */
		head: string;
		selected: { row: string | undefined; day: string | undefined };
		onselect: (row: string | undefined, day: string | undefined) => void;
	} = $props();

	const lang = $derived($locale ?? DEFAULT_LOCALE);
	const text = (cell: Tally) =>
		cell.missing > 0
			? $_('volunteers.staffing.missing', { values: { count: cell.missing } })
			: $_('volunteers.coverage.ok');
</script>

{#snippet value(cell: Tally, row: string | undefined, day: string | undefined, name: string)}
	{#if cell.shifts === 0}
		<span class="none">
			{cell.over > 0 ? $_('volunteers.coverage.over') : '–'}
			{#if cell.over === 0}
				<span class="bx--visually-hidden">{$_('volunteers.coverage.noShift')}</span>
			{/if}
		</span>
	{:else}
		<button
			type="button"
			class={['cell', cell.missing > 0 ? 'missing' : 'ok']}
			aria-pressed={(row !== undefined || day !== undefined) &&
				selected.row === row &&
				selected.day === day}
			onclick={() => onselect(row, day)}
		>
			<span class="bx--visually-hidden">{name} : </span>
			<span class="count">{cell.covered} / {cell.needed}</span>
			<span class="state">
				{#if cell.missing > 0}
					<WarningAltFilled size={16} aria-hidden="true" />
				{:else}
					<CheckmarkOutline size={16} aria-hidden="true" />
				{/if}
				{text(cell)}
			</span>
		</button>
	{/if}
{/snippet}

<!-- svelte-ignore a11y_no_noninteractive_tabindex (zone défilante : atteignable au clavier) -->
<div class="scroll" role="region" aria-label={caption} tabindex="0">
	<table data-testid="coverage-matrix">
		<caption class="bx--visually-hidden">{caption}</caption>
		<thead>
			<tr>
				<th scope="col">{head}</th>
				{#each matrix.days as day (day)}
					<th scope="col">{dayLabel(day, lang, 'short')}</th>
				{/each}
				<th scope="col">{$_('volunteers.coverage.total')}</th>
			</tr>
		</thead>
		<tbody>
			{#each matrix.rows as row (row.id)}
				<tr data-testid="coverage-row">
					<th scope="row">{row.label}</th>
					{#each matrix.days as day, index (day)}
						{const cell = $derived(row.cells[index])}
						<td>
							{#if cell}
								{@render value(cell, row.id, day, `${row.label}, ${dayLabel(day, lang, 'short')}`)}
							{/if}
						</td>
					{/each}
					<td>{@render value(row.total, row.id, undefined, row.label)}</td>
				</tr>
			{/each}
		</tbody>
		<tfoot>
			<tr>
				<th scope="row">{$_('volunteers.coverage.allRows')}</th>
				{#each matrix.days as day, index (day)}
					{const cell = $derived(matrix.totals[index])}
					<td>
						{#if cell}{@render value(cell, undefined, day, dayLabel(day, lang, 'short'))}{/if}
					</td>
				{/each}
				<td>
					{@render value(matrix.total, undefined, undefined, $_('volunteers.coverage.allRows'))}
				</td>
			</tr>
		</tfoot>
	</table>
</div>

<style>
	.scroll {
		/* Contient les textes masqués, sinon ils élargissent la page. */
		position: relative;
		overflow-x: auto;
	}
	.scroll:focus-visible {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: 1px;
	}
	table {
		width: 100%;
		border-collapse: collapse;
	}
	th,
	td {
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
		text-align: start;
		vertical-align: middle;
	}
	td {
		min-width: 7rem;
		padding: 0.125rem;
	}
	th {
		padding: 0.75rem 1rem 0.75rem 0;
		font-size: 0.875rem;
		font-weight: 600;
	}
	thead th {
		padding: 0.5rem 0.625rem;
		color: var(--cds-text-secondary, #525252);
		white-space: nowrap;
	}
	thead th:first-child {
		padding-left: 0;
	}
	tbody th {
		min-width: 7rem;
		overflow-wrap: anywhere;
	}
	tfoot th,
	tfoot td {
		border-top: 1px solid var(--cds-border-strong, #8d8d8d);
	}
	.none {
		display: block;
		padding: 0.5rem;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.cell {
		display: flex;
		flex-direction: column;
		width: 100%;
		min-height: 3rem;
		padding: 0.375rem 0.5rem;
		border: 0;
		border-left: 3px solid var(--cds-support-success, #24a148);
		background: transparent;
		color: var(--cds-text-primary, #161616);
		font: inherit;
		text-align: start;
		cursor: pointer;
	}
	.missing {
		border-left-color: var(--cds-support-error, #da1e28);
		background: var(--cds-layer-01, #f4f4f4);
	}
	.cell:hover {
		background: var(--cds-layer-hover, #e8e8e8);
	}
	.cell:focus-visible,
	.cell[aria-pressed='true'] {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: -2px;
	}
	.count {
		font-size: 1rem;
		font-variant-numeric: tabular-nums;
	}
	.state {
		display: flex;
		gap: 0.25rem;
		align-items: center;
		font-size: 0.75rem;
		white-space: nowrap;
	}
	.state :global(svg) {
		flex: none;
		fill: var(--cds-support-success, #24a148);
	}
	.missing .state :global(svg) {
		fill: var(--cds-support-error, #da1e28);
	}
</style>
