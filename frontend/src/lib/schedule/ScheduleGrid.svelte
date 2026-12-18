<script lang="ts" module>
	import type { Period } from './days.ts';

	/** Aspect d'un élément ; toujours doublé d'un texte (`detail`), jamais porté par la seule couleur. */
	export type GridTone = 'empty' | 'filled' | 'hidden' | 'suggestion' | 'conflict' | 'neutral';

	export type GridItem = Period & {
		id: string;
		/** Colonne d'origine ; un emplacement replié s'affiche dans la colonne de son parent. */
		locationId: string;
		title: string;
		detail?: string;
		tone?: GridTone;
		/** Déplaçable et redimensionnable. */
		editable?: boolean;
	};

	/** Période occupée par un emplacement parent, affichée en fond de ses sous-emplacements. */
	export type GridBackground = Period & { id: string; columnId: string };

	export type GridMove = {
		item: GridItem;
		locationId: string;
		/** Nouvelles bornes, heures au mur dans le fuseau de l'évènement (`AAAA-MM-JJTHH:MM`). */
		start: string;
		end: string;
	};
</script>

<script lang="ts">
	/**
	 * Frise d'UN jour : le temps en lignes, des colonnes quelconques (emplacements, postes bénévoles…).
	 * Composant de présentation : il ne lit ni n'écrit rien. Déplacer ou redimensionner n'applique
	 * rien : l'élément revient à sa place et `onmove` ouvre la confirmation de la page.
	 *
	 * La souris et le doigt y sont à l'aise ; au clavier et au lecteur d'écran, la vue liste est
	 * l'équivalent complet (FS PROG-01, A11Y-01) et doit toujours être proposée à côté.
	 */
	import { Calendar, Interaction, ResourceTimeGrid } from '@event-calendar/core';
	import '@event-calendar/core/index.css';
	import { _, locale } from 'svelte-i18n';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import type { Column } from './columns.ts';
	import { wallFromCalendarDate, wallTime } from './days.ts';

	let {
		day,
		timeZone,
		columns,
		items,
		backgrounds = [],
		bounds,
		label,
		editable = false,
		columnOf = (item) => item.locationId,
		ontoggle = undefined,
		onselect = undefined,
		onopen = undefined,
		onmove = undefined
	}: {
		day: string;
		timeZone: string;
		columns: Column[];
		items: GridItem[];
		backgrounds?: GridBackground[];
		bounds: { min: string; max: string };
		/** Nom accessible de la frise. */
		label: string;
		/** Autorise la sélection d'une plage, le déplacement et le redimensionnement. */
		editable?: boolean;
		/** Colonne d'un élément ; `undefined` : non affiché. */
		columnOf?: (item: GridItem) => string | undefined;
		/** Replie ou déplie une colonne qui a des sous-emplacements. */
		ontoggle?: (columnId: string) => void;
		onselect?: (range: { locationId: string; start: string; end: string }) => void;
		onopen?: (item: GridItem) => void;
		onmove?: (move: GridMove) => void;
	} = $props();

	const seconds = (wall: string) => `${wall}:00`;
	const node = (tag: string, className: string, text: string) => {
		const element = document.createElement(tag);
		element.className = className;
		element.textContent = text;
		return element;
	};

	const resources = $derived(
		columns.map((column) => ({
			id: column.id,
			title: column.fullName,
			extendedProps: { column }
		}))
	);
	/** La frise s'ouvre une heure avant le premier créneau du jour, pas sur une matinée vide. */
	const firstTime = $derived.by(() => {
		const times = items
			.map((item) => wallTime(item.startsAt, timeZone))
			.filter((wall) => wall.slice(0, 10) === day)
			.map((wall) => Number(wall.slice(11, 13)));
		if (times.length === 0) return bounds.min;
		const hour = Math.max(Math.min(...times) - 1, 0);
		return `${String(hour).padStart(2, '0')}:00:00`;
	});
	const byId = $derived(new Map(items.map((item) => [item.id, item])));

	const events = $derived([
		...backgrounds.map((background) => ({
			id: `background-${background.id}-${background.columnId}`,
			resourceIds: [background.columnId],
			start: seconds(wallTime(background.startsAt, timeZone)),
			end: seconds(wallTime(background.endsAt, timeZone)),
			display: 'background' as const,
			classNames: ['occupied']
		})),
		...items.flatMap((item) => {
			const column = columnOf(item);
			if (!column) return [];
			const movable = editable && item.editable === true;
			return [
				{
					id: item.id,
					resourceIds: [column],
					title: item.title,
					start: seconds(wallTime(item.startsAt, timeZone)),
					end: seconds(wallTime(item.endsAt, timeZone)),
					startEditable: movable,
					durationEditable: movable,
					classNames: ['item', `tone-${item.tone ?? 'neutral'}`]
				}
			];
		})
	]);

	type Change = {
		event: { id: string | number; start: Date; end: Date };
		newResource?: { id: string | number } | undefined;
		revert: () => void;
	};
	function changed({ event, newResource, revert }: Change) {
		revert();
		const item = byId.get(String(event.id));
		if (!item) return;
		onmove?.({
			item,
			locationId: newResource ? String(newResource.id) : item.locationId,
			start: wallFromCalendarDate(event.start),
			end: wallFromCalendarDate(event.end)
		});
	}

	const options = $derived({
		view: 'resourceTimeGridDay',
		date: day,
		locale: $locale ?? DEFAULT_LOCALE,
		headerToolbar: { start: '', center: '', end: '' },
		allDaySlot: false,
		slotMinTime: bounds.min,
		slotMaxTime: bounds.max,
		slotDuration: '00:30',
		snapDuration: '00:15',
		slotHeight: 28,
		columnWidth: 'minmax(9.5rem, 1fr)',
		height: '70vh',
		scrollTime: firstTime,
		highlightedDates: [],
		slotEventOverlap: false,
		eventTimeFormat: { hour: '2-digit' as const, minute: '2-digit' as const, hour12: false },
		slotLabelFormat: { hour: '2-digit' as const, minute: '2-digit' as const, hour12: false },
		resources,
		events,
		selectable: editable && onselect !== undefined,
		selectMinDistance: 5,
		selectBackgroundColor: 'var(--cds-layer-selected, #e0e0e0)',
		editable,
		longPressDelay: 400,
		eventContent: ({
			event,
			timeText
		}: {
			event: { id: string | number; display: string };
			timeText: string;
		}) => {
			const item = byId.get(String(event.id));
			if (!item) return { domNodes: [] };
			return {
				domNodes: [
					node('span', 'item-time', timeText),
					node('strong', 'item-title', item.title),
					...(item.detail ? [node('span', 'item-detail', item.detail)] : [])
				]
			};
		},
		resourceLabelContent: ({ resource }: { resource: { extendedProps: object } }) => {
			const { column } = resource.extendedProps as { column: Column };
			const name = node('span', 'column-name', column.name);
			const parts: HTMLElement[] = [];
			if (column.parents) parts.push(node('span', 'column-parents', column.parents));
			if (column.expandable && ontoggle) {
				const button = document.createElement('button');
				button.type = 'button';
				button.className = 'column-toggle';
				button.setAttribute('aria-expanded', String(column.expanded));
				button.title = $_(column.expanded ? 'schedule.grid.collapse' : 'schedule.grid.expand');
				button.append(node('span', 'chevron', column.expanded ? '▾' : '▸'), name);
				button.addEventListener('click', () => ontoggle?.(column.id));
				parts.push(button);
			} else parts.push(name);
			return { domNodes: parts };
		},
		select: ({
			start,
			end,
			resource
		}: {
			start: Date;
			end: Date;
			resource?: { id: string | number };
		}) => {
			if (!resource) return;
			onselect?.({
				locationId: String(resource.id),
				start: wallFromCalendarDate(start),
				end: wallFromCalendarDate(end)
			});
		},
		eventClick: ({ event }: { event: { id: string | number } }) => {
			const item = byId.get(String(event.id));
			if (item) onopen?.(item);
		},
		eventDrop: changed,
		eventResize: changed
	});

	/**
	 * La bibliothèque pose des rôles de tableau incomplets (lignes sans cellules) : une lecture
	 * d'écran annoncerait un tableau vide. On les retire ; restent une région nommée, des en-têtes en
	 * texte et des boutons. L'équivalent structuré est la vue liste.
	 */
	const TABLE_ROLES = [
		'table',
		'grid',
		'rowgroup',
		'row',
		'columnheader',
		'rowheader',
		'cell',
		'gridcell'
	]
		.map((role) => `[role="${role}"]`)
		.join(',');
	function plainStructure(root: HTMLElement) {
		const strip = () => {
			for (const element of root.querySelectorAll(TABLE_ROLES)) element.removeAttribute('role');
			for (const element of root.querySelectorAll('[aria-colindex]')) {
				element.removeAttribute('aria-colindex');
				element.removeAttribute('aria-colspan');
			}
		};
		strip();
		const observer = new MutationObserver(strip);
		observer.observe(root, {
			subtree: true,
			childList: true,
			attributeFilter: ['role', 'aria-colindex']
		});
		return () => observer.disconnect();
	}
</script>

<div
	{@attach plainStructure}
	class="grid"
	role="region"
	aria-label={label}
	data-testid="schedule-grid"
>
	<!-- Les types du composant ne connaissent pas toutes ses options. -->
	<Calendar plugins={[ResourceTimeGrid, Interaction]} options={options as never} />
</div>

<style>
	.grid {
		min-width: 0;
		border: 1px solid var(--cds-border-subtle, #c6c6c6);
		color: var(--cds-text-primary, #161616);
	}
	/* Posées sur `.ec` : la bibliothèque y définit les siennes, qui masqueraient un héritage. */
	.grid :global(.ec) {
		--ec-bg-color: var(--cds-background, #fff);
		--ec-text-color: var(--cds-text-primary, #161616);
		--ec-border-color: var(--cds-border-subtle, #c6c6c6);
		--ec-event-bg-color: var(--cds-layer-01, #f4f4f4);
		--ec-event-text-color: var(--cds-text-primary, #161616);
		--ec-today-bg-color: transparent;
		--ec-highlight-color: transparent;
	}
	.grid :global(.ec-toolbar) {
		display: none;
	}
	.grid :global(.ec-event.item) {
		display: block;
		padding: 0.25rem 0.375rem;
		border-left: 3px solid var(--cds-border-strong, #8d8d8d);
		border-radius: 0;
		box-shadow: 0 0 0 1px var(--cds-background, #fff);
		font-size: 0.75rem;
		line-height: 1.3;
		cursor: pointer;
	}
	.grid :global(.ec-event.item:focus-visible) {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: 1px;
	}
	.grid :global(.ec-event-body) {
		display: flex;
		flex-direction: column;
		width: 100%;
		overflow: hidden;
	}
	.grid :global(.item-time) {
		font-variant-numeric: tabular-nums;
	}
	.grid :global(.item-title) {
		font-size: 0.8125rem;
		font-weight: 600;
		overflow-wrap: anywhere;
	}
	.grid :global(.tone-empty) {
		border: 1px dashed var(--cds-border-strong, #8d8d8d);
		border-left-width: 3px;
		background: var(--cds-background, #fff);
		color: var(--cds-text-primary, #161616);
	}
	.grid :global(.tone-empty .item-title) {
		font-weight: 400;
	}
	.grid :global(.tone-filled) {
		border-left-color: var(--cds-interactive, #0f62fe);
		background: var(--cds-tag-background-blue, #d0e2ff);
		color: var(--cds-tag-color-blue, #0043ce);
	}
	.grid :global(.tone-hidden) {
		border-left-color: var(--cds-tag-color-purple, #6929c4);
		background: var(--cds-tag-background-purple, #e8daff);
		color: var(--cds-tag-color-purple, #6929c4);
	}
	.grid :global(.tone-suggestion) {
		border: 2px dashed var(--cds-tag-color-teal, #005d5d);
		background: var(--cds-tag-background-teal, #9ef0f0);
		color: var(--cds-tag-color-teal, #005d5d);
	}
	.grid :global(.tone-conflict) {
		border: 2px dashed var(--cds-tag-color-red, #a2191f);
		background: var(--cds-tag-background-red, #ffd7d9);
		color: var(--cds-tag-color-red, #a2191f);
	}
	.grid :global(.occupied) {
		opacity: 1;
		background: repeating-linear-gradient(
			135deg,
			var(--cds-layer-01, #f4f4f4) 0 6px,
			var(--cds-border-subtle, #c6c6c6) 6px 7px
		);
	}
	.grid :global(.column-parents) {
		display: block;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.6875rem;
		font-weight: 400;
		line-height: 1.3;
	}
	.grid :global(.column-name) {
		font-size: 0.875rem;
		font-weight: 600;
		overflow-wrap: anywhere;
	}
	.grid :global(.column-toggle) {
		display: inline-flex;
		gap: 0.25rem;
		align-items: center;
		justify-content: center;
		min-height: 1.5rem;
		padding: 0 0.25rem;
		border: 0;
		background: none;
		color: inherit;
		cursor: pointer;
	}
	.grid :global(.column-toggle:focus-visible) {
		outline: 2px solid var(--cds-focus, #0f62fe);
	}
</style>
