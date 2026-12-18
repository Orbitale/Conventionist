<script lang="ts">
	/**
	 * Éditeur visuel d'un plan (FS PLAN-03 à PLAN-09, PLAN-11) : image de fond, emplacements du lieu
	 * « placés / non placés », pose d'un marqueur ou d'un polygone, déplacement, numéros, légende.
	 *
	 * Tout se fait à la souris, au toucher ET au clavier (A11Y-05) :
	 * - poser : choisir un emplacement puis « Marqueur » ou « Polygone » ; cliquer sur le plan, ou
	 *   déplacer le curseur aux flèches et valider par Entrée ; « Terminer » ferme un polygone ;
	 * - déplacer : glisser une pastille, un polygone ou un sommet ; ou focus sur la pastille (ou le
	 *   sommet) puis flèches — 1 % de l'image, 0,1 % avec Maj ; Suppr retire.
	 *
	 * Les coordonnées sont relatives à l'image (0 à 1). Chaque modification est enregistrée aussitôt
	 * (verrou optimiste par élément) : pas de bouton « Enregistrer » global à oublier.
	 */
	import { Checkbox, InlineNotification, Tag, TextInput, Toggle } from 'carbon-components-svelte';
	import { flushSync, tick } from 'svelte';
	import { _ } from 'svelte-i18n';
	import ApiImage from '#lib/api/ApiImage.svelte';
	import { api } from '#lib/api/errors.ts';
	import {
		createMapElement,
		listMapElements,
		removeMapElement,
		setMapElementNumber,
		updateMapElement
	} from '#lib/api/generated/endpoints/venue/venue.ts';
	import type {
		LocationNodeJsonld,
		MapElementForManagerJsonld,
		MapForManagerJsonld
	} from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { network } from '#lib/offline/network.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import { collection } from '#lib/ui/list/hydra.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { numberTakenOwner } from '#lib/venues/conflicts.ts';
	import { ancestorsOf, descendantsOf, fullName } from '#lib/venues/tree.ts';
	import { mapErrorText, notifyMapError } from './errors.ts';
	import {
		anchor,
		arrowDelta,
		canClose,
		clampPoint,
		distance,
		insertVertexAfter,
		MAX_VERTICES,
		MIN_VERTICES,
		moveVertex,
		removeVertex,
		svgPoints,
		translate,
		type Point
	} from './geometry.ts';
	import {
		byNumber,
		checkNumber,
		MAX_NUMBER,
		MIN_NUMBER,
		smallestFreeNumber
	} from './numbering.ts';
	import { mapImagePath } from './types.ts';
	import {
		clampZoom,
		MAX_ZOOM,
		MIN_ZOOM,
		pinchScroll,
		pinchZoom,
		startPinch,
		stepZoom,
		type Pinch
	} from './zoom.ts';

	type MapElement = MapElementForManagerJsonld;
	type Tool =
		| { kind: 'idle' }
		| { kind: 'marker' | 'polygon'; locationId: string; name: string; points: Point[] };

	let {
		map,
		locations,
		onchange = undefined
	}: {
		map: MapForManagerJsonld;
		/** Arbre des emplacements du lieu (`listVenueLocations`), dans l'ordre d'agencement. */
		locations: LocationNodeJsonld[];
		/** Le plan a changé côté serveur (nombre d'éléments, version) : la page le relit. */
		onchange?: () => void | Promise<void>;
	} = $props();

	const uid = $props.id();
	const CLOSE_DISTANCE = 0.015;
	const KEY_SAVE_DELAY = 600;

	// svelte-ignore state_referenced_locally
	const mapId = map.id;
	const query = createQuery(() => api(listMapElements(mapId)));
	let elements = $state<MapElement[]>([]);
	$effect(() => {
		if (query.data === undefined) return;
		elements = collection<MapElement>(query.data).member.map((element) => ({
			...element,
			points: element.points.map((point) => ({ ...point }))
		}));
	});

	let tool = $state<Tool>({ kind: 'idle' });
	let cursor = $state<Point>({ x: 0.5, y: 0.5 });
	let selectedId = $state<string>();
	let selectedVertex = $state<number>();
	let zoom = $state(1);
	let status = $state('');
	let pendingSaves = $state(0);
	let subjectOnly = $state(true);
	let canvas = $state<HTMLElement>();
	let numberInput = $state('');
	let numberError = $state<string>();
	let numberBusy = $state(false);

	const readonly = $derived(!network.online);
	const sorted = $derived(byNumber(elements));
	const selected = $derived(elements.find((element) => element.id === selectedId));
	const placedByLocation = $derived(
		new Map(elements.map((element) => [element.locationId, element]))
	);
	const subject = $derived(locations.find((location) => location.id === map.subjectLocationId));
	const listed = $derived.by(() => {
		const scope =
			subject && subjectOnly
				? new Set([subject.id, ...descendantsOf(locations, subject.id).map((node) => node.id)])
				: undefined;
		return locations.filter(
			(location) =>
				(!scope || scope.has(location.id)) && (location.active || placedByLocation.has(location.id))
		);
	});
	const numberCheck = $derived(
		selected ? checkNumber(numberInput, elements, selected.id) : undefined
	);
	const numberOwnerElement = $derived(
		numberCheck?.status === 'taken'
			? elements.find((element) => element.id === numberCheck.ownerId)
			: undefined
	);
	const clientNumberError = $derived.by(() => {
		if (!numberCheck || numberInput.trim() === '') return undefined;
		if (numberCheck.status === 'invalid' || numberCheck.status === 'out_of_range') {
			return $_('maps.number.invalid', { values: { min: MIN_NUMBER, max: MAX_NUMBER } });
		}
		if (numberCheck.status === 'taken') {
			return $_('maps.number.taken', {
				values: { number: numberCheck.number, name: numberOwnerElement?.locationFullName ?? '' }
			});
		}
		return undefined;
	});

	// La saisie repart du numéro de l'élément quand la sélection ou son numéro change.
	const selectedNumber = $derived(selected?.number);
	$effect(() => {
		void selectedId;
		numberInput = selectedNumber === undefined ? '' : String(selectedNumber);
		numberError = undefined;
	});

	const typeLabel = (type: string) => $_(`maps.types.${type}`);
	const level = (location: LocationNodeJsonld) => ancestorsOf(locations, location).length;
	const percent = (value: number) => (Math.round(value * 1000) / 10).toLocaleString();

	function announce(message: string) {
		status = message;
	}

	function replace(id: string, patch: Partial<MapElement>) {
		elements = elements.map((element) => (element.id === id ? { ...element, ...patch } : element));
	}

	async function reload() {
		await query.reload();
		await onchange?.();
	}

	/** Erreur d'écriture : message qui dit quoi faire, puis relecture de l'état du serveur. */
	async function failed(error: unknown) {
		notifyMapError(error);
		await reload();
	}

	// --- Enregistrement des déplacements : en file, un élément à la fois, version à jour ---
	// eslint-disable-next-line svelte/prefer-svelte-reactivity -- registre interne de minuteries
	const timers = new Map<string, ReturnType<typeof setTimeout>>();
	let chain: Promise<void> = Promise.resolve();

	function scheduleSave(id: string, delay: number) {
		const existing = timers.get(id);
		if (existing !== undefined) clearTimeout(existing);
		else pendingSaves += 1;
		timers.set(
			id,
			setTimeout(() => {
				timers.delete(id);
				chain = chain.then(() => save(id)).finally(() => (pendingSaves -= 1));
			}, delay)
		);
	}

	async function save(id: string) {
		const element = elements.find((candidate) => candidate.id === id);
		if (!element) return;
		try {
			const saved = await api(
				updateMapElement(id, {
					points: element.points.map(clampPoint),
					version: element.version,
					labelHidden: element.labelHidden
				})
			);
			replace(id, { version: saved.version });
		} catch (error) {
			await failed(error);
		}
	}

	// --- Pose d'un élément ---
	async function startTool(kind: 'marker' | 'polygon', location: LocationNodeJsonld) {
		tool = { kind, locationId: location.id, name: fullName(locations, location), points: [] };
		selectedId = undefined;
		selectedVertex = undefined;
		announce(
			$_(kind === 'marker' ? 'maps.tool.markerHint' : 'maps.tool.polygonHint', {
				values: { name: location.name }
			})
		);
		await tick();
		canvas?.focus();
		canvas?.scrollIntoView({ block: 'nearest' });
	}

	function cancelTool() {
		if (tool.kind === 'idle') return;
		tool = { kind: 'idle' };
		announce($_('maps.tool.cancelled'));
	}

	async function createElement(shape: 'marker' | 'polygon', locationId: string, points: Point[]) {
		tool = { kind: 'idle' };
		try {
			const created = await api(
				createMapElement(mapId, { locationId, shape, points: points.map(clampPoint) })
			);
			elements = [...elements, created];
			selectedId = created.id;
			selectedVertex = undefined;
			notifySuccess(
				$_('maps.editor.placed', {
					values: { name: created.locationFullName, number: created.number }
				})
			);
			await onchange?.();
			await tick();
			document.getElementById(`${uid}-pin-${created.id}`)?.focus();
		} catch (error) {
			await failed(error);
		}
	}

	async function addPoint(point: Point) {
		if (tool.kind === 'idle' || readonly) return;
		cursor = point;
		if (tool.kind === 'marker') return createElement('marker', tool.locationId, [point]);
		const first = tool.points[0];
		if (first && canClose(tool.points) && distance(first, point) <= CLOSE_DISTANCE) {
			return finishPolygon();
		}
		if (tool.points.length >= MAX_VERTICES) {
			announce($_('maps.tool.maxVertices', { values: { max: MAX_VERTICES } }));
			return;
		}
		tool.points = [...tool.points, point];
		announce($_('maps.tool.vertexAdded', { values: { count: tool.points.length } }));
	}

	async function finishPolygon() {
		if (tool.kind !== 'polygon' || !canClose(tool.points)) return;
		await createElement('polygon', tool.locationId, tool.points);
	}

	function undoVertex() {
		if (tool.kind !== 'polygon' || tool.points.length === 0) return;
		tool.points = tool.points.slice(0, -1);
		announce($_('maps.tool.vertexRemoved', { values: { count: tool.points.length } }));
	}

	function toPoint(event: MouseEvent): Point {
		const rect = canvas?.getBoundingClientRect();
		if (!rect || rect.width === 0 || rect.height === 0) return { x: 0.5, y: 0.5 };
		return {
			x: (event.clientX - rect.left) / rect.width,
			y: (event.clientY - rect.top) / rect.height
		};
	}

	function onCanvasClick(event: MouseEvent) {
		if (tool.kind !== 'idle') {
			void addPoint(clampPoint(toPoint(event)));
			return;
		}
		// Clic dans le vide : désélectionne.
		const target = event.target as Element;
		if (!target.closest('button, polygon')) {
			selectedId = undefined;
			selectedVertex = undefined;
		}
	}

	function onCanvasKey(event: KeyboardEvent) {
		if (event.target !== event.currentTarget) return;
		if (tool.kind === 'idle') {
			if (event.key === 'Escape') selectedId = undefined;
			return;
		}
		const delta = arrowDelta(event.key, event.shiftKey);
		if (delta) {
			event.preventDefault();
			cursor = clampPoint({ x: cursor.x + delta.dx, y: cursor.y + delta.dy });
			announce(
				$_('maps.tool.cursorAt', { values: { x: percent(cursor.x), y: percent(cursor.y) } })
			);
		} else if (event.key === 'Enter' || event.key === ' ') {
			event.preventDefault();
			void addPoint(cursor);
		} else if (event.key === 'Escape') {
			event.preventDefault();
			cancelTool();
		} else if (event.key === 'Backspace') {
			event.preventDefault();
			undoVertex();
		}
	}

	// --- Sélection, déplacement à la souris et au toucher ---
	type Drag = {
		id: string;
		vertex: number | undefined;
		pointerId: number;
		start: Point;
		origin: Point[];
		moved: boolean;
	};
	let drag: Drag | undefined;

	function select(id: string, vertex?: number) {
		selectedId = id;
		selectedVertex = vertex;
	}

	function startDrag(event: PointerEvent, element: MapElement, vertex?: number) {
		// Un second doigt ne saisit rien : il commence un pincement.
		if (tool.kind !== 'idle' || event.button !== 0 || !event.isPrimary) return;
		select(element.id, vertex);
		if (readonly) return;
		drag = {
			id: element.id,
			vertex,
			pointerId: event.pointerId,
			start: toPoint(event),
			origin: element.points.map((point) => ({ ...point })),
			moved: false
		};
		(event.currentTarget as Element).setPointerCapture?.(event.pointerId);
	}

	function moveDrag(event: PointerEvent) {
		if (!drag || event.pointerId !== drag.pointerId) return;
		const rect = canvas?.getBoundingClientRect();
		const at = toPoint(event);
		const dx = at.x - drag.start.x;
		const dy = at.y - drag.start.y;
		// Un simple clic ne déplace rien : seuil de 3 px.
		if (!drag.moved && Math.hypot(dx * (rect?.width ?? 0), dy * (rect?.height ?? 0)) < 3) return;
		drag.moved = true;
		const origin = drag.origin;
		const vertexOrigin = drag.vertex === undefined ? undefined : origin[drag.vertex];
		replace(drag.id, {
			points: vertexOrigin
				? moveVertex(origin, drag.vertex as number, {
						x: vertexOrigin.x + dx,
						y: vertexOrigin.y + dy
					})
				: translate(origin, dx, dy)
		});
	}

	function endDrag(event: PointerEvent) {
		if (!drag || event.pointerId !== drag.pointerId) return;
		const finished = drag;
		drag = undefined;
		if (finished.moved) scheduleSave(finished.id, 0);
	}

	// --- Déplacement et suppression au clavier ---
	function onElementKey(event: KeyboardEvent, element: MapElement, vertex?: number) {
		if (readonly || tool.kind !== 'idle') return;
		const delta = arrowDelta(event.key, event.shiftKey);
		if (delta) {
			event.preventDefault();
			select(element.id, vertex);
			const origin = vertex === undefined ? undefined : element.points[vertex];
			const points = origin
				? moveVertex(element.points, vertex as number, {
						x: origin.x + delta.dx,
						y: origin.y + delta.dy
					})
				: translate(element.points, delta.dx, delta.dy);
			replace(element.id, { points });
			const at = origin ? (points[vertex as number] as Point) : anchor(points);
			announce($_('maps.editor.movedTo', { values: { x: percent(at.x), y: percent(at.y) } }));
			scheduleSave(element.id, KEY_SAVE_DELAY);
		} else if (event.key === 'Delete' || event.key === 'Backspace') {
			event.preventDefault();
			if (vertex === undefined) void removeElement(element);
			else dropVertex(element, vertex);
		} else if (vertex !== undefined && (event.key === '+' || event.key === 'Insert')) {
			event.preventDefault();
			addVertex(element, vertex);
		}
	}

	function addVertex(element: MapElement, after: number) {
		if (element.points.length >= MAX_VERTICES) return;
		replace(element.id, { points: insertVertexAfter(element.points, after) });
		selectedVertex = after + 1;
		announce($_('maps.editor.vertexCount', { values: { count: element.points.length + 1 } }));
		scheduleSave(element.id, 0);
	}

	function dropVertex(element: MapElement, index: number) {
		if (element.points.length <= MIN_VERTICES) {
			announce($_('maps.editor.minVertices', { values: { min: MIN_VERTICES } }));
			return;
		}
		replace(element.id, { points: removeVertex(element.points, index) });
		selectedVertex = Math.max(0, index - 1);
		announce($_('maps.editor.vertexCount', { values: { count: element.points.length - 1 } }));
		scheduleSave(element.id, 0);
	}

	async function removeElement(element: MapElement) {
		try {
			await api(removeMapElement(element.id));
			elements = elements.filter((candidate) => candidate.id !== element.id);
			if (selectedId === element.id) selectedId = undefined;
			notifySuccess($_('maps.editor.removed', { values: { name: element.locationFullName } }));
			await onchange?.();
			canvas?.focus();
		} catch (error) {
			await failed(error);
		}
	}

	function toggleLabel(element: MapElement, hidden: boolean) {
		replace(element.id, { labelHidden: hidden });
		scheduleSave(element.id, 0);
	}

	// --- Numéro manuel (FS PLAN-08) ---
	async function applyNumber(swap = false) {
		if (!selected || !numberCheck || numberBusy) return;
		numberError = undefined;
		if (numberCheck.status === 'unchanged') return;
		// Contrôle immédiat : un doublon n'est jamais envoyé sans demande d'échange explicite.
		if (numberCheck.status === 'invalid' || numberCheck.status === 'out_of_range') return;
		if (numberCheck.status === 'taken' && !swap) return;
		const target = selected;
		numberBusy = true;
		try {
			// Les déplacements en attente partent d'abord : la version envoyée est la bonne.
			await chain;
			const current = elements.find((element) => element.id === target.id) ?? target;
			const saved = await api(
				setMapElementNumber(target.id, {
					number: numberCheck.number,
					version: current.version,
					...(swap ? { swap: true } : {})
				})
			);
			notifySuccess(
				$_(swap ? 'maps.number.swapped' : 'maps.number.saved', {
					values: { number: saved.number, name: saved.locationFullName }
				})
			);
			await query.reload();
		} catch (error) {
			const owner = numberTakenOwner(error);
			if (owner) {
				// Refus du serveur (un autre gestionnaire a pris le numéro entre-temps) : rattaché au champ.
				numberError = $_('maps.number.taken', {
					values: { number: numberCheck.number, name: owner.name ?? '' }
				});
				await query.reload();
				numberInput = String(numberCheck.number);
			} else {
				numberError = mapErrorText(error);
				await failed(error);
			}
		} finally {
			numberBusy = false;
		}
	}

	const setZoom = (next: number) => (zoom = clampZoom(next));
	const zoomStep = (direction: 1 | -1) => setZoom(stepZoom(zoom, direction));
	function onWheel(event: WheelEvent) {
		if (!event.ctrlKey) return;
		event.preventDefault();
		zoomStep(event.deltaY < 0 ? 1 : -1);
	}

	/**
	 * Zoom à deux doigts (FS PLAN-05). Évènements tactiles et non « pointer » : le navigateur annule
	 * ces derniers dès qu'il fait défiler le plan. Écoutés sans `passive`, pour pouvoir l'en empêcher.
	 */
	function pinchable(viewport: HTMLElement) {
		let pinch: Pinch | undefined;
		const fingers = (event: TouchEvent): [Point, Point] | undefined => {
			const [a, b, ...others] = [...event.touches].filter((touch) =>
				viewport.contains(touch.target as Node)
			);
			if (!a || !b || others.length > 0) return undefined;
			return [
				{ x: a.clientX, y: a.clientY },
				{ x: b.clientX, y: b.clientY }
			];
		};
		const start = (event: TouchEvent) => {
			const both = fingers(event);
			pinch =
				both && canvas ? startPinch(...both, zoom, canvas.getBoundingClientRect()) : undefined;
			if (!pinch) return;
			if (event.cancelable) event.preventDefault();
			// Le premier doigt avait saisi un élément : il revient à sa place, rien n'est enregistré.
			if (drag?.moved) replace(drag.id, { points: drag.origin });
			drag = undefined;
		};
		const move = (event: TouchEvent) => {
			const both = pinch && fingers(event);
			if (!pinch || !both || !canvas) return;
			if (event.cancelable) event.preventDefault();
			const next = pinchZoom(pinch, ...both);
			flushSync(() => setZoom(next));
			const { x, y } = pinchScroll(pinch, ...both, canvas.getBoundingClientRect());
			viewport.scrollBy({ left: x, top: y, behavior: 'instant' });
		};
		viewport.addEventListener('touchstart', start, { passive: false });
		viewport.addEventListener('touchmove', move, { passive: false });
		// Un doigt levé : le geste s'arrête ; un doigt reposé en commence un autre.
		viewport.addEventListener('touchend', start, { passive: false });
		viewport.addEventListener('touchcancel', start, { passive: false });
		return () => {
			viewport.removeEventListener('touchstart', start);
			viewport.removeEventListener('touchmove', move);
			viewport.removeEventListener('touchend', start);
			viewport.removeEventListener('touchcancel', start);
		};
	}

	async function focusElement(id: string) {
		select(id);
		await tick();
		document.getElementById(`${uid}-pin-${id}`)?.focus();
	}
</script>

<QueryView {query}>
	<div
		class="editor"
		data-testid="map-editor"
		data-saving={pendingSaves > 0 || numberBusy ? 'true' : 'false'}
	>
		<div class="work">
			{#if map.published}
				<InlineNotification
					kind="info"
					lowContrast
					hideCloseButton
					title={$_('maps.editor.publishedTitle')}
					subtitle={$_('maps.editor.publishedText')}
					statusIconDescription={$_('maps.editor.info')}
				/>
			{/if}

			<div class="toolbar" role="toolbar" aria-label={$_('maps.editor.toolbar')}>
				<ActionButton
					kind="ghost"
					size="small"
					write={false}
					disabled={zoom <= MIN_ZOOM}
					onclick={() => zoomStep(-1)}
					testid="map-zoom-out"
				>
					{$_('maps.editor.zoomOut')}
				</ActionButton>
				<span class="zoom" data-testid="map-zoom">{Math.round(zoom * 100)} %</span>
				<ActionButton
					kind="ghost"
					size="small"
					write={false}
					disabled={zoom >= MAX_ZOOM}
					onclick={() => zoomStep(1)}
					testid="map-zoom-in"
				>
					{$_('maps.editor.zoomIn')}
				</ActionButton>
				<ActionButton
					kind="ghost"
					size="small"
					write={false}
					disabled={zoom === 1}
					onclick={() => setZoom(1)}
				>
					{$_('maps.editor.zoomReset')}
				</ActionButton>
			</div>

			{#if tool.kind !== 'idle'}
				<div class="tool" data-testid="map-tool">
					<p>
						<strong>{tool.name}</strong> —
						{tool.kind === 'marker'
							? $_('maps.tool.markerHelp')
							: $_('maps.tool.polygonHelp', { values: { count: tool.points.length } })}
					</p>
					<div class="tool-actions">
						{#if tool.kind === 'polygon'}
							<ActionButton
								size="small"
								disabled={!canClose(tool.points)}
								onclick={() => void finishPolygon()}
								testid="map-polygon-finish"
							>
								{$_('maps.tool.finish')}
							</ActionButton>
							<ActionButton
								kind="tertiary"
								size="small"
								write={false}
								disabled={tool.points.length === 0}
								onclick={undoVertex}
							>
								{$_('maps.tool.undo')}
							</ActionButton>
						{/if}
						<ActionButton
							kind="secondary"
							size="small"
							write={false}
							onclick={cancelTool}
							testid="map-tool-cancel"
						>
							{$_('ui.confirm.cancel')}
						</ActionButton>
					</div>
				</div>
			{/if}

			<p id="{uid}-help" class="help">{$_('maps.editor.help')}</p>

			<div class="viewport" {@attach pinchable} onwheel={onWheel} data-testid="map-viewport">
				<!-- svelte-ignore a11y_no_noninteractive_tabindex, a11y_no_noninteractive_element_interactions (surface de dessin : rôle « application », tout y est faisable au clavier) -->
				<div
					bind:this={canvas}
					class={['canvas', tool.kind !== 'idle' && 'placing']}
					role="application"
					tabindex="0"
					aria-label={$_('maps.editor.canvasLabel', { values: { name: map.name } })}
					aria-describedby="{uid}-help"
					style:width="{zoom * 100}%"
					style:aspect-ratio="{map.imageWidth} / {map.imageHeight}"
					data-testid="map-canvas"
					onclick={onCanvasClick}
					onkeydown={onCanvasKey}
				>
					<ApiImage src={mapImagePath(map.imageId)} alt="" />
					<svg class="shapes" viewBox="0 0 1 1" preserveAspectRatio="none" aria-hidden="true">
						{#each sorted as element (element.id)}
							{#if element.shape === 'polygon'}
								<!-- svelte-ignore a11y_no_static_element_interactions (surface de pointage ; l’équivalent clavier est la pastille numérotée) -->
								<polygon
									points={svgPoints(element.points)}
									class={[selectedId === element.id && 'selected']}
									data-testid="map-polygon"
									data-number={element.number}
									onpointerdown={(event) => startDrag(event, element)}
									onpointermove={moveDrag}
									onpointerup={endDrag}
									onpointercancel={endDrag}
								/>
							{/if}
						{/each}
						{#if tool.kind === 'polygon' && tool.points.length > 0}
							<polyline class="draft" points={svgPoints([...tool.points, cursor])} />
						{/if}
					</svg>

					{#each sorted as element (element.id)}
						{const at = $derived(anchor(element.points))}
						<button
							type="button"
							id="{uid}-pin-{element.id}"
							class={['pin', selectedId === element.id && 'selected']}
							style:left="{at.x * 100}%"
							style:top="{at.y * 100}%"
							aria-pressed={selectedId === element.id}
							aria-label={$_('maps.editor.pinLabel', {
								values: {
									number: element.number,
									name: element.locationFullName,
									shape: $_(`maps.shapes.${element.shape}`)
								}
							})}
							data-testid="map-pin"
							data-number={element.number}
							data-location={element.locationId}
							data-x={at.x}
							data-y={at.y}
							onclick={() => select(element.id)}
							onkeydown={(event) => onElementKey(event, element)}
							onpointerdown={(event) => startDrag(event, element)}
							onpointermove={moveDrag}
							onpointerup={endDrag}
							onpointercancel={endDrag}
						>
							<span class="number">{element.number}</span>
						</button>
					{/each}

					{#if selected?.shape === 'polygon' && tool.kind === 'idle'}
						{#each selected.points as point, index (index)}
							<button
								type="button"
								class={['vertex', selectedVertex === index && 'selected']}
								style:left="{point.x * 100}%"
								style:top="{point.y * 100}%"
								aria-label={$_('maps.editor.vertexLabel', {
									values: { index: index + 1, count: selected.points.length }
								})}
								data-testid="map-vertex"
								data-index={index}
								onclick={() => select(selected.id, index)}
								onkeydown={(event) => onElementKey(event, selected, index)}
								onpointerdown={(event) => startDrag(event, selected, index)}
								onpointermove={moveDrag}
								onpointerup={endDrag}
								onpointercancel={endDrag}
							></button>
						{/each}
					{/if}

					{#if tool.kind !== 'idle'}
						{#each tool.points as point, index (index)}
							<span
								class={['draft-vertex', index === 0 && 'first']}
								style:left="{point.x * 100}%"
								style:top="{point.y * 100}%"
							></span>
						{/each}
						<span
							class="cursor"
							style:left="{cursor.x * 100}%"
							style:top="{cursor.y * 100}%"
							data-testid="map-cursor"
							data-x={cursor.x}
							data-y={cursor.y}
						></span>
					{/if}
				</div>
			</div>
			<p class="bx--visually-hidden" role="status" data-testid="map-status">{status}</p>
		</div>

		<div class="side">
			{#if selected}
				<section class="panel" aria-labelledby="{uid}-selected" data-testid="map-selected">
					<h2 id="{uid}-selected">{$_('maps.editor.selectedTitle')}</h2>
					<p class="selected-name">
						<strong>{selected.locationFullName}</strong>
						<Tag size="sm">{typeLabel(selected.locationType)}</Tag>
						<Tag size="sm" type="outline">{$_(`maps.shapes.${selected.shape}`)}</Tag>
					</p>
					<form
						class="number-form"
						novalidate
						onsubmit={(event) => {
							event.preventDefault();
							void applyNumber();
						}}
					>
						<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
						<TextInput
							id="{uid}-number"
							labelText={$_('maps.number.label')}
							helperText={$_('maps.number.help', {
								values: { min: MIN_NUMBER, max: MAX_NUMBER }
							})}
							inputmode="numeric"
							autocomplete="off"
							disabled={readonly}
							invalid={(numberError ?? clientNumberError) !== undefined}
							invalidText={numberError ?? clientNumberError ?? ''}
							aria-describedby={(numberError ?? clientNumberError) !== undefined
								? `error-${uid}-number`
								: undefined}
							bind:value={numberInput}
							on:input={() => (numberError = undefined)}
							data-testid="map-number-input"
						/>
						<div class="row">
							<ActionButton
								type="submit"
								size="small"
								loading={numberBusy}
								disabled={numberCheck?.status !== 'ok'}
								testid="map-number-apply"
							>
								{$_('maps.number.apply')}
							</ActionButton>
							{#if numberCheck?.status === 'taken'}
								<ActionButton
									kind="tertiary"
									size="small"
									loading={numberBusy}
									onclick={() => void applyNumber(true)}
									testid="map-number-swap"
								>
									{$_('maps.number.swap', { values: { number: numberCheck.number } })}
								</ActionButton>
							{/if}
						</div>
					</form>
					<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
					<Checkbox
						id="{uid}-label-hidden"
						labelText={$_('maps.editor.labelHidden')}
						checked={selected.labelHidden}
						disabled={readonly}
						on:check={(event) => toggleLabel(selected, event.detail)}
					/>
					{#if selected.shape === 'polygon'}
						<p class="hint">
							{$_('maps.editor.vertexHelp', { values: { count: selected.points.length } })}
						</p>
						<div class="row">
							<ActionButton
								kind="tertiary"
								size="small"
								disabled={selected.points.length >= MAX_VERTICES}
								onclick={() => addVertex(selected, selectedVertex ?? 0)}
								testid="map-vertex-add"
							>
								{$_('maps.editor.vertexAdd')}
							</ActionButton>
							<ActionButton
								kind="tertiary"
								size="small"
								disabled={selectedVertex === undefined || selected.points.length <= MIN_VERTICES}
								onclick={() => selectedVertex !== undefined && dropVertex(selected, selectedVertex)}
								testid="map-vertex-remove"
							>
								{$_('maps.editor.vertexRemove')}
							</ActionButton>
						</div>
					{/if}
					<div class="row">
						<ActionButton
							kind="danger-tertiary"
							size="small"
							onclick={() => void removeElement(selected)}
							testid="map-element-remove"
						>
							{$_('maps.editor.remove')}
						</ActionButton>
					</div>
				</section>
			{/if}

			<section class="panel" aria-labelledby="{uid}-locations" data-testid="map-locations">
				<h2 id="{uid}-locations">{$_('maps.editor.locationsTitle')}</h2>
				<p class="hint">
					{$_('maps.editor.locationsHelp', {
						values: { placed: elements.length, next: smallestFreeNumber(elements) }
					})}
				</p>
				{#if subject}
					<Toggle
						size="sm"
						labelText={$_('maps.editor.subjectOnly', { values: { name: subject.name } })}
						labelA={$_('maps.editor.no')}
						labelB={$_('maps.editor.yes')}
						bind:toggled={subjectOnly}
					/>
				{/if}
				{#if listed.length === 0}
					<p class="hint">{$_('maps.editor.noLocations')}</p>
				{/if}
				<ul class="locations">
					{#each listed as location (location.id)}
						{const placed = $derived(placedByLocation.get(location.id))}
						<li
							style:padding-left="{level(location)}rem"
							data-testid="map-location"
							data-location={location.id}
							data-placed={placed ? 'true' : 'false'}
						>
							<div class="location-name">
								<span>{location.name}</span>
								<Tag size="sm">{typeLabel(location.type)}</Tag>
								{#if placed}
									<Tag size="sm" type="green">
										{$_('maps.editor.placedTag', { values: { number: placed.number } })}
									</Tag>
								{:else}
									<Tag size="sm" type="outline">{$_('maps.editor.notPlaced')}</Tag>
								{/if}
							</div>
							<div class="row">
								{#if placed}
									<ActionButton
										kind="ghost"
										size="small"
										write={false}
										onclick={() => void focusElement(placed.id)}
										testid="map-location-select"
									>
										{$_('maps.editor.select')}<span class="bx--visually-hidden">
											&nbsp;{location.name}
										</span>
									</ActionButton>
								{:else}
									<ActionButton
										kind="tertiary"
										size="small"
										disabled={elements.length >= 500}
										onclick={() => void startTool('marker', location)}
										testid="map-place-marker"
									>
										{$_('maps.editor.marker')}<span class="bx--visually-hidden">
											&nbsp;: {location.name}
										</span>
									</ActionButton>
									<ActionButton
										kind="tertiary"
										size="small"
										disabled={elements.length >= 500}
										onclick={() => void startTool('polygon', location)}
										testid="map-place-polygon"
									>
										{$_('maps.editor.polygon')}<span class="bx--visually-hidden">
											&nbsp;: {location.name}
										</span>
									</ActionButton>
								{/if}
							</div>
						</li>
					{/each}
				</ul>
			</section>

			<section class="panel" aria-labelledby="{uid}-legend" data-testid="map-editor-legend">
				<h2 id="{uid}-legend">{$_('maps.view.legend')}</h2>
				{#if sorted.length === 0}
					<p class="hint">{$_('maps.view.empty')}</p>
				{/if}
				<ol class="legend">
					{#each sorted as element (element.id)}
						<li data-testid="map-legend-row" data-number={element.number}>
							<button
								type="button"
								class={['legend-button', selectedId === element.id && 'selected']}
								aria-pressed={selectedId === element.id}
								onclick={() => void focusElement(element.id)}
							>
								<span class="badge">{element.number}</span>
								<span class="legend-name">{element.locationFullName}</span>
								<span class="legend-type">{typeLabel(element.locationType)}</span>
							</button>
						</li>
					{/each}
				</ol>
			</section>
		</div>
	</div>
</QueryView>

<style>
	.editor {
		display: grid;
		grid-template-columns: minmax(0, 1fr);
		gap: 1.5rem;
	}
	@media (min-width: 66rem) {
		.editor {
			grid-template-columns: minmax(0, 1fr) 22rem;
			align-items: start;
		}
	}
	.work :global(.bx--inline-notification) {
		max-width: none;
		margin-top: 0;
	}
	.toolbar,
	.row,
	.tool-actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		align-items: center;
	}
	.row {
		margin-top: 0.5rem;
	}
	.zoom {
		min-width: 3.5rem;
		text-align: center;
		font-variant-numeric: tabular-nums;
	}
	.tool {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem;
		align-items: center;
		justify-content: space-between;
		margin-block: 0.5rem;
		padding: 0.75rem 1rem;
		border-left: 4px solid var(--cds-interactive, #0f62fe);
		background: var(--cds-layer-01, #f4f4f4);
	}
	.tool p {
		margin: 0;
	}
	.help,
	.hint {
		margin: 0.5rem 0;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.viewport {
		max-height: 75vh;
		overflow: auto;
		border: 1px solid var(--cds-border-strong, #8d8d8d);
		background: var(--cds-layer-01, #f4f4f4);
	}
	.canvas {
		position: relative;
		touch-action: pan-x pan-y;
	}
	.canvas:focus-visible {
		outline: 3px solid var(--cds-focus, #0f62fe);
		outline-offset: -3px;
	}
	.canvas.placing {
		cursor: crosshair;
	}
	.canvas.placing .pin,
	.canvas.placing polygon {
		pointer-events: none;
	}
	.canvas :global(img) {
		display: block;
		width: 100%;
		height: 100%;
		user-select: none;
		-webkit-user-drag: none;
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
		cursor: move;
		touch-action: none;
	}
	polygon.selected {
		fill: rgb(15 98 254 / 0.35);
		stroke-width: 5;
		stroke-dasharray: 8 4;
	}
	.draft {
		fill: none;
		stroke: #da1e28;
		stroke-width: 3;
		stroke-dasharray: 6 4;
		vector-effect: non-scaling-stroke;
		pointer-events: none;
	}
	.pin,
	.vertex {
		position: absolute;
		transform: translate(-50%, -50%);
		padding: 0;
		border: 0;
		background: none;
		cursor: move;
		touch-action: none;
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
	.pin:focus-visible,
	.vertex:focus-visible {
		outline: none;
	}
	.pin.selected .number,
	.pin:focus-visible .number {
		outline: 3px solid #0f62fe;
		outline-offset: 1px;
		background: #0043ce;
	}
	.pin.selected {
		z-index: 2;
	}
	.vertex {
		z-index: 3;
		width: 1.5rem;
		height: 1.5rem;
	}
	.vertex::after {
		position: absolute;
		inset: 0.3125rem;
		border: 2px solid #0043ce;
		background: #ffffff;
		content: '';
	}
	.vertex.selected::after,
	.vertex:focus-visible::after {
		inset: 0.1875rem;
		border-color: #ffffff;
		outline: 2px solid #0043ce;
		background: #0043ce;
	}
	.draft-vertex,
	.cursor {
		position: absolute;
		transform: translate(-50%, -50%);
		pointer-events: none;
	}
	.draft-vertex {
		width: 0.625rem;
		height: 0.625rem;
		border: 2px solid #ffffff;
		border-radius: 50%;
		background: #da1e28;
	}
	.draft-vertex.first {
		width: 0.875rem;
		height: 0.875rem;
	}
	.cursor {
		z-index: 4;
		width: 1.5rem;
		height: 1.5rem;
		background:
			linear-gradient(#da1e28, #da1e28) center / 2px 100% no-repeat,
			linear-gradient(#da1e28, #da1e28) center / 100% 2px no-repeat;
		filter: drop-shadow(0 0 1px #ffffff) drop-shadow(0 0 1px #ffffff);
	}
	.panel {
		margin-bottom: 1.5rem;
		padding: 1rem;
		background: var(--cds-layer-01, #f4f4f4);
	}
	.panel h2 {
		margin: 0 0 0.5rem;
		font-size: 1rem;
		font-weight: 600;
	}
	.selected-name {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem;
		align-items: center;
		margin: 0 0 0.75rem;
		overflow-wrap: anywhere;
	}
	.number-form {
		margin-bottom: 0.75rem;
	}
	.locations,
	.legend {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.locations li {
		padding-block: 0.5rem;
		border-top: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.location-name {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem;
		align-items: center;
		overflow-wrap: anywhere;
	}
	.legend-button {
		display: flex;
		gap: 0.5rem;
		align-items: center;
		width: 100%;
		min-height: 2rem;
		padding: 0.25rem;
		border: 0;
		background: none;
		color: inherit;
		font: inherit;
		text-align: left;
		cursor: pointer;
	}
	.legend-button:hover,
	.legend-button.selected {
		background: var(--cds-layer-hover-01, #e8e8e8);
	}
	.legend-button.selected {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: -2px;
	}
	.legend-button:focus-visible {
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
	.legend-name {
		flex: 1;
		overflow-wrap: anywhere;
	}
	.legend-type {
		flex: none;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.75rem;
	}
</style>
