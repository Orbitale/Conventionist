<script lang="ts">
	/**
	 * Plan en LECTURE (FS PLAN-09, PLAN-12), réutilisé par le site public, « Mon espace » et
	 * l'organisation :
	 *
	 *     <MapView map={publicMap} hrefFor={(element) => localizePath(locale, `/e/${slug}/locations/${element.locationId}`)} exportSlug={slug} />
	 *
	 * - image de fond chargée en `Blob` par la couche réseau (`ApiImage`) : disponible hors ligne ;
	 * - chaque élément est une pastille numérotée focalisable ; avec `hrefFor`, c'est un lien ;
	 * - la légende (UNE liste triée par numéro : nom complet « étage › salle › stand » et type) est
	 *   l'alternative textuelle complète du plan : mêmes numéros, mêmes noms, mêmes liens ;
	 * - survol et focus mettent en évidence l'élément sur le plan ET dans la légende, et affichent
	 *   son nom ;
	 * - sur un écran étroit, la légende passe sous le plan.
	 */
	import { tick } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { goto } from '$app/navigation';
	import Printer from 'carbon-icons-svelte/lib/Printer.svelte';
	import ApiImage from '#lib/api/ApiImage.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { badgeAnchors, svgPoints } from './geometry.ts';
	import MapExport from './MapExport.svelte';
	import { byNumber } from './numbering.ts';
	import PlanImage from './PlanImage.svelte';
	import {
		mapImagePath,
		shortName,
		type LoadPlanImage,
		type MapViewData,
		type MapViewElement
	} from './types.ts';

	let {
		map,
		hrefFor = undefined,
		exportSlug = undefined,
		headingLevel = 2,
		loadImage = undefined,
		highlight = undefined,
		exclusivePrint = true
	}: {
		map: MapViewData;
		/** URL (déjà préfixée par la langue) vers laquelle mène un élément ; `undefined` : pas de lien. */
		hrefFor?: (element: MapViewElement) => string | undefined;
		/** Affiche le bouton d'export PNG ; radical du nom de fichier (slug de l'évènement…). */
		exportSlug?: string;
		/** Niveau du titre « Légende ». */
		headingLevel?: 2 | 3 | 4;
		/** Lecture de l'image de fond ; par défaut `ApiImage` (session, cache du compte). */
		loadImage?: LoadPlanImage;
		/** Emplacement (`locationId`) mis en évidence d'emblée, tant qu'aucun autre n'est désigné. */
		highlight?: string;
		/** Imprimer la page n'imprime que le plan ; sinon, seulement par le bouton « Imprimer ». */
		exclusivePrint?: boolean;
	} = $props();

	const uid = $props.id();
	let active = $state<string>();

	const elements = $derived(byNumber(map.elements));
	const anchors = $derived(
		badgeAnchors(map.elements, map.imageHeight / Math.max(1, map.imageWidth))
	);
	const polygons = $derived(elements.filter((element) => element.shape === 'polygon'));
	const shown = $derived(active ?? elements.find(({ locationId }) => locationId === highlight)?.id);
	/** L'emplacement demandé reste marqué, même quand le pointeur en survole un autre. */
	const isMarked = (element: MapViewElement) =>
		element.id === shown || (highlight !== undefined && element.locationId === highlight);
	const activeElement = $derived(elements.find((element) => element.id === shown));

	/** Impression demandée par le bouton : le plan seul sort, puis la page redevient imprimable. */
	let printing = $state(false);
	async function print() {
		printing = true;
		await tick();
		// Dans l'application, `window.print` est relié à l'impression du système.
		window.print();
	}

	const enter = (id: string) => () => (active = id);
	const leave = (id: string) => () => {
		if (active === id) active = undefined;
	};

	/** Toute la surface d'un polygone mène au même endroit que sa pastille (FS PLAN-12). */
	function open(element: MapViewElement) {
		const href = hrefFor?.(element);
		// eslint-disable-next-line svelte/no-navigation-without-resolve -- URL fournie par l'appelant
		if (href) void goto(href);
	}
</script>

<svelte:window onafterprint={() => (printing = false)} />

<div
	class="map-view"
	data-testid="map-view"
	data-map-print={exclusivePrint || printing ? '' : undefined}
>
	<div class="plan-column">
		<div
			class="plan"
			role="group"
			aria-label={$_('maps.view.planLabel', { values: { name: map.name } })}
			style:aspect-ratio="{map.imageWidth} / {map.imageHeight}"
			style:--map-ratio={map.imageWidth / Math.max(1, map.imageHeight)}
			data-testid="map-plan"
		>
			{#if loadImage}
				<PlanImage imageId={map.imageId} {loadImage} />
			{:else}
				<ApiImage src={mapImagePath(map.imageId)} alt="" />
			{/if}
			<svg class="shapes" viewBox="0 0 1 1" preserveAspectRatio="none" aria-hidden="true">
				{#each polygons as element (element.id)}
					<!-- svelte-ignore a11y_no_static_element_interactions, a11y_click_events_have_key_events (surface de pointage ; l’équivalent clavier est la pastille numérotée) -->
					<polygon
						points={svgPoints(element.points)}
						class={[isMarked(element) && 'active', hrefFor && 'link']}
						onclick={() => open(element)}
						onpointerenter={enter(element.id)}
						onpointerleave={leave(element.id)}
					/>
				{/each}
			</svg>
			{#each elements as element (element.id)}
				{const at = $derived(anchors.get(element.id) ?? { x: 0.5, y: 0.5 })}
				{const href = $derived(hrefFor?.(element))}
				<!-- eslint-disable svelte/no-navigation-without-resolve -- URL fournie par l'appelant, déjà préfixée par la langue -->
				<svelte:element
					this={href ? 'a' : 'button'}
					{...href ? { href } : { type: 'button' }}
					class={['pin', isMarked(element) && 'active']}
					style:left="{at.x * 100}%"
					style:top="{at.y * 100}%"
					aria-describedby={shown === element.id ? `${uid}-tip` : undefined}
					data-testid="map-pin"
					data-number={element.number}
					onpointerenter={enter(element.id)}
					onpointerleave={leave(element.id)}
					onfocus={enter(element.id)}
					onblur={leave(element.id)}
				>
					<span class="number">{element.number}</span>
					<!-- Le nom accessible est le contenu : numéro, nom (visible ou non), type. -->
					<span class={element.labelHidden ? 'bx--visually-hidden' : 'name'}>
						{shortName(element.fullName)}
					</span>
					<span class="bx--visually-hidden">({$_(`maps.types.${element.type}`)})</span>
				</svelte:element>
				<!-- eslint-enable svelte/no-navigation-without-resolve -->
			{/each}
			{#if activeElement}
				{const at = $derived(anchors.get(activeElement.id) ?? { x: 0.5, y: 0.5 })}
				<div
					id="{uid}-tip"
					class={['tip', at.y < 0.2 && 'below']}
					role="tooltip"
					style:left="{Math.min(0.85, Math.max(0.15, at.x)) * 100}%"
					style:top="{at.y * 100}%"
					data-testid="map-tip"
				>
					{activeElement.fullName}
				</div>
			{/if}
		</div>
		{#if exportSlug !== undefined}
			<div class="tools">
				<ActionButton
					kind="tertiary"
					size="small"
					icon={Printer}
					write={false}
					onclick={() => void print()}
					testid="map-print"
				>
					{$_('maps.view.print')}
				</ActionButton>
				<MapExport {map} slug={exportSlug} {loadImage} />
			</div>
		{/if}
	</div>

	<section class="legend" aria-labelledby="{uid}-legend" data-testid="map-legend">
		<svelte:element
			this={`h${headingLevel}`}
			id="{uid}-legend"
			class={['legend-title', headingLevel === 4 && 'small']}
		>
			{$_('maps.view.legend')}
		</svelte:element>
		{#if elements.length === 0}
			<p class="empty">{$_('maps.view.empty')}</p>
		{:else}
			<ol>
				{#each elements as element (element.id)}
					{const href = $derived(hrefFor?.(element))}
					<li
						class={[isMarked(element) && 'active']}
						data-testid="map-legend-entry"
						data-number={element.number}
						onpointerenter={enter(element.id)}
						onpointerleave={leave(element.id)}
					>
						<span class="badge" aria-hidden="true">{element.number}</span>
						<span class="bx--visually-hidden">
							{$_('maps.view.numberPrefix', { values: { number: element.number } })}
						</span>
						<span class="entry">
							{#if href}
								<!-- eslint-disable svelte/no-navigation-without-resolve -- URL fournie par l'appelant -->
								<a
									{href}
									class="bx--link"
									aria-current={element.locationId === highlight ? 'location' : undefined}
									onfocus={enter(element.id)}
									onblur={leave(element.id)}
								>
									{element.fullName}
								</a>
								<!-- eslint-enable svelte/no-navigation-without-resolve -->
							{:else}
								<!-- Sans lien, un bouton met l'élément en évidence sur le plan (FS PLAN-09). -->
								<button
									type="button"
									class="highlight"
									aria-current={element.locationId === highlight ? 'location' : undefined}
									onclick={enter(element.id)}
									onfocus={enter(element.id)}
									onblur={leave(element.id)}
								>
									{element.fullName}
								</button>
							{/if}
							<span class="type">{$_(`maps.types.${element.type}`)}</span>
						</span>
					</li>
				{/each}
			</ol>
		{/if}
	</section>
</div>

<style>
	.map-view {
		display: grid;
		grid-template-columns: minmax(0, 1fr);
		gap: 1.5rem;
		container-type: inline-size;
	}
	@media (min-width: 66rem) {
		.map-view {
			grid-template-columns: minmax(0, 2fr) minmax(14rem, 1fr);
			align-items: start;
		}
	}
	.plan {
		position: relative;
		width: 100%;
		background: var(--cds-layer-01, #f4f4f4);
		border: 1px solid var(--cds-border-subtle, #c6c6c6);
		container-type: inline-size;
	}
	.plan :global(img) {
		display: block;
		width: 100%;
		height: 100%;
	}
	.shapes {
		position: absolute;
		inset: 0;
		width: 100%;
		height: 100%;
	}
	polygon {
		fill: rgb(15 98 254 / 0.18);
		stroke: #0043ce;
		stroke-width: 3;
		vector-effect: non-scaling-stroke;
		paint-order: stroke;
	}
	polygon.link {
		cursor: pointer;
	}
	polygon.active {
		fill: rgb(15 98 254 / 0.4);
		stroke-width: 5;
	}
	.pin {
		position: absolute;
		display: inline-flex;
		align-items: center;
		gap: 0.25rem;
		transform: translate(-0.875rem, -50%);
		padding: 0;
		border: 0;
		background: none;
		color: #161616;
		font: inherit;
		text-decoration: none;
		cursor: pointer;
	}
	.number {
		display: inline-flex;
		align-items: center;
		justify-content: center;
		min-width: 1.75rem;
		height: 1.75rem;
		padding-inline: 0.375rem;
		border: 2px solid #ffffff;
		border-radius: 1rem;
		outline: 1px solid #161616;
		background: #161616;
		color: #ffffff;
		font-size: 0.875rem;
		font-weight: 600;
		line-height: 1;
	}
	.name {
		display: none;
		max-width: 9rem;
		padding: 0.0625rem 0.25rem;
		overflow: hidden;
		background: rgb(255 255 255 / 0.92);
		color: #161616;
		font-size: 0.75rem;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	@container (min-width: 40rem) {
		.name {
			display: inline-block;
		}
	}
	.pin.active .number,
	.pin:focus-visible .number {
		outline: 3px solid #0f62fe;
		outline-offset: 1px;
		background: #0043ce;
	}
	.pin:focus-visible {
		outline: none;
	}
	.pin.active {
		z-index: 2;
	}
	.tip {
		position: absolute;
		z-index: 3;
		max-width: min(18rem, 70%);
		transform: translate(-50%, calc(-100% - 1.25rem));
		padding: 0.25rem 0.5rem;
		background: #161616;
		color: #ffffff;
		font-size: 0.875rem;
		pointer-events: none;
	}
	.tip.below {
		transform: translate(-50%, 1.25rem);
	}
	.tools {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem 1.5rem;
		align-items: flex-end;
		margin-top: 0.75rem;
	}
	.legend-title {
		margin: 0 0 0.5rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.legend-title.small {
		font-size: 1rem;
	}
	ol {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: flex;
		gap: 0.5rem;
		align-items: center;
		min-height: 2rem;
		padding: 0.25rem;
		overflow-wrap: anywhere;
	}
	.entry {
		display: flex;
		flex-wrap: wrap;
		gap: 0 0.5rem;
		align-items: baseline;
		min-width: 0;
	}
	.entry a,
	.highlight {
		display: inline-block;
		min-height: 1.5rem;
		padding: 0.125rem 0;
	}
	.highlight {
		border: 0;
		background: none;
		color: inherit;
		font: inherit;
		text-align: start;
		cursor: pointer;
	}
	.highlight:focus-visible {
		outline: 2px solid var(--cds-focus, #0f62fe);
	}
	.type {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.75rem;
	}
	li.active {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: -2px;
	}
	.badge {
		display: inline-flex;
		flex: none;
		align-items: center;
		justify-content: center;
		min-width: 1.75rem;
		height: 1.5rem;
		padding-inline: 0.375rem;
		border-radius: 1rem;
		background: var(--cds-background-inverse, #161616);
		color: var(--cds-text-inverse, #ffffff);
		font-size: 0.875rem;
		font-weight: 600;
	}
	.empty {
		color: var(--cds-text-secondary, #525252);
	}
	/* Impression (FS PLAN-10) : seuls le plan et sa légende ; le plan tient sur une page, aucune
	   ligne de légende n'est coupée. Le reste de la page est retiré, pas seulement masqué : ni page
	   blanche, ni marge des blocs qui contiennent le plan. */
	@media print {
		:global(
			body:has([data-map-print]) *:not(:has([data-map-print]), [data-map-print], [data-map-print] *)
		) {
			display: none !important;
		}
		:global(body :has([data-map-print])) {
			display: block !important;
			width: auto !important;
			max-width: none !important;
			margin: 0 !important;
			padding: 0 !important;
			border: 0 !important;
		}
		.map-view {
			display: block;
			color: #000000;
			background: #ffffff;
		}
		.plan {
			width: min(100%, calc(22cm * var(--map-ratio, 1)));
			margin-bottom: 1rem;
			break-inside: avoid;
			print-color-adjust: exact;
			-webkit-print-color-adjust: exact;
		}
		.tools,
		.tip {
			display: none;
		}
		.legend {
			columns: 2;
		}
		li {
			break-inside: avoid;
		}
		.badge,
		.pin .number {
			print-color-adjust: exact;
			-webkit-print-color-adjust: exact;
		}
	}
</style>
