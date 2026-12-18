<script lang="ts">
	/**
	 * Agencement d'un lieu (FS LIEU-04 à LIEU-06, LIEU-10) : arbre étages → salles → stands sur une
	 * seule page. Motif ARIA « tree » : flèches pour parcourir, replier et déplier ; Alt + flèche
	 * haut / bas pour réordonner ; Suppr pour supprimer. À la souris : glisser-déposer. Chaque action
	 * a aussi son bouton dans le panneau de l'emplacement sélectionné (A11Y-05).
	 */
	import { Select, SelectItem, Tag, TextInput } from 'carbon-components-svelte';
	import ChevronDown from 'carbon-icons-svelte/lib/ChevronDown.svelte';
	import ChevronRight from 'carbon-icons-svelte/lib/ChevronRight.svelte';
	import { tick } from 'svelte';
	import { SvelteSet } from 'svelte/reactivity';
	import { _ } from 'svelte-i18n';
	import { api, ValidationError } from '#lib/api/errors.ts';
	import {
		activateLocation,
		createLocation,
		deactivateLocation,
		deleteLocation,
		listVenueLocations,
		moveLocation
	} from '#lib/api/generated/endpoints/venue/venue.ts';
	import type { LocationNodeJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { network } from '#lib/offline/network.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { confirmDeletion, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import { violationMessage } from '#lib/ui/form/form.svelte.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import { collection } from '#lib/ui/list/hydra.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import BlockedNotice from './BlockedNotice.svelte';
	import { blockersOf, type Blockers } from './conflicts.ts';
	import { notifyVenueError, venueErrorText } from './errors.ts';
	import LocationPanel from './LocationPanel.svelte';
	import {
		CHILD_TYPE,
		childrenOf,
		descendantsOf,
		dropMove,
		moveTargets,
		stepMove,
		visibleRows,
		type DropPlacement,
		type LocationType,
		type Move
	} from './tree.ts';

	type Node = LocationNodeJsonld;

	let { venueId }: { venueId: string } = $props();

	const uid = $props.id();
	const query = createQuery(() => api(listVenueLocations(venueId)));
	const nodes = $derived(query.data ? collection<Node>(query.data).member : []);
	const collapsed = new SvelteSet<string>();
	const rows = $derived(visibleRows(nodes, collapsed));

	let selectedId = $state<string>();
	let status = $state('');
	let blocked = $state<{ title: string; blockers: Blockers }>();
	let newFloor = $state('');
	let newChild = $state('');
	let addError = $state<{ floor?: string; child?: string }>({});
	let busy = $state(false);
	let dragId = $state<string>();
	let dropTarget = $state<{ id: string; placement: DropPlacement }>();

	const selected = $derived(nodes.find((node) => node.id === selectedId));
	/** Élément de l'arbre atteint par Tab : l'emplacement sélectionné, sinon le premier. */
	const tabStop = $derived(
		selected && rows.some((row) => row.node.id === selected.id) ? selected.id : rows[0]?.node.id
	);
	const readonly = $derived(!network.online);
	const typeLabel = (type: LocationType) => $_(`venues.locations.types.${type}`);
	const itemId = (id: string) => `${uid}-item-${id}`;

	async function focusItem(id: string) {
		selectedId = id;
		await tick();
		document.getElementById(itemId(id))?.focus();
	}

	function onTreeKey(event: KeyboardEvent) {
		const index = rows.findIndex((row) => row.node.id === selectedId);
		const row = rows[index];
		if (!row) return;
		const go = (target: number) => {
			const next = rows[Math.max(0, Math.min(rows.length - 1, target))];
			if (next) void focusItem(next.node.id);
		};

		if (event.altKey && (event.key === 'ArrowUp' || event.key === 'ArrowDown')) {
			event.preventDefault();
			void step(row.node, event.key === 'ArrowUp' ? -1 : 1);
			return;
		}
		switch (event.key) {
			case 'ArrowDown':
				go(index + 1);
				break;
			case 'ArrowUp':
				go(index - 1);
				break;
			case 'Home':
				go(0);
				break;
			case 'End':
				go(rows.length - 1);
				break;
			case 'ArrowRight':
				if (row.hasChildren && !row.expanded) collapsed.delete(row.node.id);
				else if (row.hasChildren) go(index + 1);
				break;
			case 'ArrowLeft':
				if (row.expanded) collapsed.add(row.node.id);
				else if (row.node.parentId) void focusItem(row.node.parentId);
				break;
			case 'Delete':
				if (!readonly) void remove(row.node);
				break;
			case 'F2':
				document
					.querySelector<HTMLInputElement>(`[data-location-panel] input[name="name"]`)
					?.focus();
				break;
			default:
				return;
		}
		event.preventDefault();
	}

	function toggle(node: Node) {
		if (collapsed.has(node.id)) collapsed.delete(node.id);
		else collapsed.add(node.id);
	}

	// --- Écritures ---
	async function run(action: () => Promise<void>) {
		if (busy || readonly) return;
		busy = true;
		blocked = undefined;
		try {
			await action();
		} catch (error) {
			const overlap = blockersOf(error, 'slot_overlap');
			if (overlap) blocked = { title: $_('venues.locations.moveBlocked'), blockers: overlap };
			else notifyVenueError(error);
			await query.reload();
		} finally {
			busy = false;
		}
	}

	function move(node: Node, target: Move | undefined, message: string) {
		if (!target) return Promise.resolve();
		return run(async () => {
			await api(
				moveLocation(node.id, {
					parentId: target.parentId,
					position: target.position,
					version: node.version
				})
			);
			if (target.parentId) collapsed.delete(target.parentId);
			await query.reload();
			status = message;
			notifySuccess(message);
			await focusItem(node.id);
		});
	}

	function step(node: Node, direction: -1 | 1) {
		const target = stepMove(nodes, node, direction);
		if (!target) {
			status = $_(direction < 0 ? 'venues.locations.alreadyFirst' : 'venues.locations.alreadyLast');
			return Promise.resolve();
		}
		return move(
			node,
			target,
			$_('venues.locations.moved', {
				values: { name: node.name, position: target.position + 1 }
			})
		);
	}

	function moveTo(node: Node, parentId: string) {
		const parent = nodes.find((candidate) => candidate.id === parentId);
		if (!parent || parentId === node.parentId) return Promise.resolve();
		return move(
			node,
			{ parentId, position: childrenOf(nodes, parentId).length },
			$_('venues.locations.movedTo', { values: { name: node.name, parent: parent.name } })
		);
	}

	async function add(type: LocationType, parent: Node | undefined) {
		const key = parent ? 'child' : 'floor';
		const name = (parent ? newChild : newFloor).trim();
		if (name === '') {
			addError = { ...addError, [key]: $_('venues.locations.nameRequired') };
			return;
		}
		if (busy || readonly) return;
		busy = true;
		addError = { ...addError, [key]: undefined };
		try {
			const created = await api(
				createLocation(venueId, { type, name, parentId: parent?.id ?? null })
			);
			if (parent) {
				newChild = '';
				collapsed.delete(parent.id);
			} else newFloor = '';
			await query.reload();
			notifySuccess($_('venues.locations.added', { values: { name: created.name } }));
			await focusItem(created.id);
		} catch (error) {
			const violation = error instanceof ValidationError ? error.violations[0] : undefined;
			addError = {
				...addError,
				[key]: violation ? violationMessage(violation) : venueErrorText(error)
			};
		} finally {
			busy = false;
		}
	}

	async function remove(node: Node) {
		const family = descendantsOf(nodes, node.id).length;
		const confirmed = await confirmDeletion(
			node.name,
			family > 0
				? $_('venues.locations.deleteWithChildren', { values: { name: node.name, count: family } })
				: undefined
		);
		if (!confirmed || busy) return;
		busy = true;
		blocked = undefined;
		try {
			const index = rows.findIndex((row) => row.node.id === node.id);
			await api(deleteLocation(node.id));
			await query.reload();
			notifySuccess($_('venues.locations.deleted', { values: { name: node.name } }));
			const next = rows[Math.min(index, rows.length - 1)];
			if (next) await focusItem(next.node.id);
			else selectedId = undefined;
		} catch (error) {
			const blockers = blockersOf(error);
			if (blockers) {
				blocked = {
					title: $_('venues.locations.deleteBlocked', { values: { name: node.name } }),
					blockers
				};
				await tick();
				document.getElementById(`${uid}-blocked`)?.focus();
			} else notifyVenueError(error);
		} finally {
			busy = false;
		}
	}

	function setActive(node: Node, active: boolean) {
		return run(async () => {
			await api(
				active
					? activateLocation(node.id, { version: node.version })
					: deactivateLocation(node.id, { version: node.version })
			);
			await query.reload();
			notifySuccess(
				$_(active ? 'venues.locations.activated' : 'venues.locations.deactivated', {
					values: { name: node.name }
				})
			);
		});
	}

	// --- Glisser-déposer (souris) ---
	function placementFor(event: DragEvent, target: Node): DropPlacement | undefined {
		const dragged = nodes.find((node) => node.id === dragId);
		if (!dragged) return undefined;
		const rect = (event.currentTarget as HTMLElement).getBoundingClientRect();
		const placement: DropPlacement =
			CHILD_TYPE[target.type] === dragged.type
				? 'inside'
				: event.clientY < rect.top + rect.height / 2
					? 'before'
					: 'after';
		return dropMove(nodes, dragged, target, placement) ? placement : undefined;
	}

	function onDragOver(event: DragEvent, target: Node) {
		const placement = placementFor(event, target);
		if (!placement) {
			if (dropTarget?.id === target.id) dropTarget = undefined;
			return;
		}
		event.preventDefault();
		if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
		dropTarget = { id: target.id, placement };
	}

	function onDrop(event: DragEvent, target: Node) {
		const placement = placementFor(event, target);
		const dragged = nodes.find((node) => node.id === dragId);
		dragId = undefined;
		dropTarget = undefined;
		if (!placement || !dragged) return;
		event.preventDefault();
		const destination = dropMove(nodes, dragged, target, placement);
		const parent = nodes.find((node) => node.id === destination?.parentId);
		void move(
			dragged,
			destination,
			parent && parent.id !== dragged.parentId
				? $_('venues.locations.movedTo', { values: { name: dragged.name, parent: parent.name } })
				: $_('venues.locations.moved', {
						values: { name: dragged.name, position: (destination?.position ?? 0) + 1 }
					})
		);
	}
</script>

<QueryView {query}>
	<div class="layout" data-testid="location-tree-page">
		<div class="tree-column">
			<p id="{uid}-help" class="hint">{$_('venues.locations.help')}</p>

			{#if blocked}
				<div id="{uid}-blocked" tabindex="-1" class="blocked-wrap">
					<BlockedNotice
						title={blocked.title}
						blockers={blocked.blockers}
						onclose={() => (blocked = undefined)}
					/>
				</div>
			{/if}

			{#if rows.length === 0}
				<p class="empty" data-testid="location-tree-empty">{$_('venues.locations.empty')}</p>
			{:else}
				<ul
					class="tree"
					role="tree"
					aria-label={$_('venues.locations.treeLabel')}
					aria-describedby="{uid}-help"
					data-testid="location-tree"
					onkeydown={onTreeKey}
				>
					{#snippet branch(parentId: string | null, level: number)}
						{const siblings = $derived(childrenOf(nodes, parentId))}
						{#each siblings as node, index (node.id)}
							{const hasChildren = $derived(
								nodes.some((candidate) => candidate.parentId === node.id)
							)}
							{const expanded = $derived(hasChildren && !collapsed.has(node.id))}
							<li role="none">
								<!-- svelte-ignore a11y_click_events_have_key_events (le clavier est géré par l'arbre : `onTreeKey`) -->
								<div
									id={itemId(node.id)}
									role="treeitem"
									tabindex={node.id === tabStop ? 0 : -1}
									aria-level={level}
									aria-posinset={index + 1}
									aria-setsize={siblings.length}
									aria-expanded={hasChildren ? expanded : undefined}
									aria-selected={node.id === selectedId}
									data-testid="location-item"
									data-location={node.id}
									data-name={node.name}
									onfocus={() => (selectedId = node.id)}
									class={[
										'row',
										node.id === selectedId && 'selected',
										!node.active && 'inactive',
										dropTarget?.id === node.id &&
											dropTarget.placement === 'before' &&
											'drop-before',
										dropTarget?.id === node.id && dropTarget.placement === 'after' && 'drop-after',
										dropTarget?.id === node.id && dropTarget.placement === 'inside' && 'drop-inside'
									]}
									style:padding-left="{(level - 1) * 1.5 + 0.25}rem"
									draggable={!readonly}
									onclick={() => void focusItem(node.id)}
									ondragstart={(event) => {
										dragId = node.id;
										event.dataTransfer?.setData('text/plain', node.id);
										if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move';
									}}
									ondragend={() => {
										dragId = undefined;
										dropTarget = undefined;
									}}
									ondragover={(event) => onDragOver(event, node)}
									ondrop={(event) => onDrop(event, node)}
								>
									<span
										class="chevron"
										aria-hidden="true"
										onclick={(event) => {
											if (!hasChildren) return;
											event.stopPropagation();
											toggle(node);
										}}
									>
										{#if hasChildren}
											{#if expanded}<ChevronDown />{:else}<ChevronRight />{/if}
										{/if}
									</span>
									<span class="name">{node.name}</span>
									<Tag size="sm">{typeLabel(node.type)}</Tag>
									{#if node.capacity != null}
										<span class="meta">
											{$_('venues.locations.capacityTag', { values: { count: node.capacity } })}
										</span>
									{/if}
									{#if !node.active}
										<Tag size="sm" type="warm-gray">{$_('venues.locations.inactive')}</Tag>
									{/if}
								</div>
								{#if expanded}
									<ul role="group">
										{@render branch(node.id, level + 1)}
									</ul>
								{/if}
							</li>
						{/each}
					{/snippet}
					{@render branch(null, 1)}
				</ul>
			{/if}
			<p class="bx--visually-hidden" role="status" data-testid="location-status">{status}</p>

			<form
				class="add"
				novalidate
				onsubmit={(event) => {
					event.preventDefault();
					void add('floor', undefined);
				}}
			>
				<TextInput
					id="{uid}-new-floor"
					labelText={$_('venues.locations.newFloor')}
					maxlength={LIMITS.name}
					disabled={readonly}
					invalid={Boolean(addError.floor)}
					invalidText={addError.floor ?? ''}
					aria-describedby={addError.floor ? `error-${uid}-new-floor` : undefined}
					bind:value={newFloor}
					data-testid="location-new-floor"
				/>
				<ActionButton type="submit" kind="tertiary" size="field" testid="location-add-floor">
					{$_('venues.locations.addFloor')}
				</ActionButton>
			</form>
		</div>

		<div class="panel-column">
			{#if selected}
				{const childType = $derived(CHILD_TYPE[selected.type])}
				{const targets = $derived(moveTargets(nodes, selected))}
				<section
					class="panel"
					aria-labelledby="{uid}-panel"
					data-testid="location-panel"
					data-location-panel
				>
					<h2 id="{uid}-panel">{selected.name}</h2>
					<p class="hint">{typeLabel(selected.type)}</p>

					<div class="actions" role="group" aria-label={$_('venues.locations.orderGroup')}>
						<ActionButton
							kind="tertiary"
							size="small"
							disabled={busy || !stepMove(nodes, selected, -1)}
							onclick={() => void step(selected, -1)}
							testid="location-up"
						>
							{$_('venues.locations.up')}
						</ActionButton>
						<ActionButton
							kind="tertiary"
							size="small"
							disabled={busy || !stepMove(nodes, selected, 1)}
							onclick={() => void step(selected, 1)}
							testid="location-down"
						>
							{$_('venues.locations.down')}
						</ActionButton>
					</div>

					{#if targets.length > 1}
						<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
						<Select
							id="{uid}-move-to"
							size="sm"
							labelText={$_(`venues.locations.moveTo.${selected.type}`)}
							selected={selected.parentId ?? ''}
							disabled={readonly || busy}
							data-testid="location-move-to"
							on:update={(event) => void moveTo(selected, String(event.detail ?? ''))}
						>
							{#each targets as target (target.id)}
								<SelectItem value={target.id} text={target.name} />
							{/each}
						</Select>
					{/if}

					{#key selected.id}
						<LocationPanel
							node={selected}
							onsaved={() => query.reload()}
							onreload={() => query.reload()}
						/>
					{/key}

					{#if childType}
						<form
							class="add"
							novalidate
							onsubmit={(event) => {
								event.preventDefault();
								void add(childType, selected);
							}}
						>
							<TextInput
								id="{uid}-new-child"
								labelText={$_(`venues.locations.newChild.${childType}`, {
									values: { name: selected.name }
								})}
								maxlength={LIMITS.name}
								disabled={readonly}
								invalid={Boolean(addError.child)}
								invalidText={addError.child ?? ''}
								aria-describedby={addError.child ? `error-${uid}-new-child` : undefined}
								bind:value={newChild}
								data-testid="location-new-child"
							/>
							<ActionButton type="submit" kind="tertiary" size="field" testid="location-add-child">
								{$_(`venues.locations.addChild.${childType}`)}
							</ActionButton>
						</form>
					{/if}

					<div class="actions danger">
						<ActionButton
							kind="tertiary"
							size="small"
							disabled={busy}
							onclick={() => void setActive(selected, !selected.active)}
							testid="location-toggle-active"
						>
							{selected.active
								? $_('venues.locations.deactivate')
								: $_('venues.locations.activate')}
						</ActionButton>
						<ActionButton
							kind="danger-tertiary"
							size="small"
							disabled={busy}
							onclick={() => void remove(selected)}
							testid="location-delete"
						>
							{$_('ui.confirm.delete')}
						</ActionButton>
					</div>
					<p class="hint">{$_('venues.locations.deactivateHelp')}</p>
				</section>
			{:else}
				<p class="hint" data-testid="location-panel-empty">{$_('venues.locations.selectHint')}</p>
			{/if}
		</div>
	</div>
</QueryView>

<style>
	.layout {
		display: grid;
		grid-template-columns: minmax(0, 1fr);
		gap: 2rem;
	}
	@media (min-width: 66rem) {
		.layout {
			grid-template-columns: minmax(0, 1fr) minmax(0, 26rem);
			align-items: start;
		}
	}
	.hint {
		margin: 0 0 0.75rem;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.empty {
		padding: 1.5rem 1rem;
		border: 1px dashed var(--cds-border-strong, #8d8d8d);
	}
	.tree,
	.tree ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.row:focus {
		outline: none;
	}
	.row:focus-visible {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: -2px;
	}
	.row {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem 0.5rem;
		align-items: center;
		min-height: 2.5rem;
		padding-block: 0.25rem;
		padding-right: 0.5rem;
		border-block: 2px solid transparent;
		border-bottom-color: var(--cds-border-subtle, #c6c6c6);
		cursor: pointer;
		overflow-wrap: anywhere;
	}
	.row:hover {
		background: var(--cds-layer-hover-01, #e8e8e8);
	}
	.row.selected {
		background: var(--cds-layer-selected-01, #e0e0e0);
		box-shadow: inset 4px 0 0 var(--cds-interactive, #0f62fe);
	}
	.row.inactive .name {
		color: var(--cds-text-secondary, #525252);
		font-style: italic;
	}
	.row.drop-before {
		border-top-color: var(--cds-interactive, #0f62fe);
	}
	.row.drop-after {
		border-bottom-color: var(--cds-interactive, #0f62fe);
	}
	.row.drop-inside {
		outline: 2px dashed var(--cds-interactive, #0f62fe);
		outline-offset: -2px;
	}
	.chevron {
		display: inline-flex;
		flex: none;
		align-items: center;
		justify-content: center;
		width: 1.5rem;
		height: 1.5rem;
	}
	.meta {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.75rem;
	}
	.add {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		align-items: flex-end;
		max-width: 32rem;
		margin-top: 1.5rem;
	}
	.add :global(.bx--form-item) {
		flex: 1 1 12rem;
	}
	.panel {
		padding: 1rem;
		background: var(--cds-layer-01, #f4f4f4);
	}
	.panel h2 {
		margin: 0;
		font-size: 1.25rem;
		font-weight: 600;
		overflow-wrap: anywhere;
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		margin-block: 0.75rem;
	}
	.actions.danger {
		margin-top: 2rem;
	}
	.blocked-wrap:focus {
		outline: none;
	}
</style>
