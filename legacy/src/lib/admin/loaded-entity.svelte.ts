import type { CrudDefinition } from '@orbitale/svelte-admin';

/**
 * Name of the entity of the current View/Edit page (breadcrumb and `<title>`, Q-05), given by
 * SvelteAdmin when it loads the entity (`AdminConfig.onEntityLoaded`): no second request
 * (REVIEW-SVELTEADMIN SA-13). `key` is `<crud>/<operation>/<id>`, so that a name never shows on
 * another page.
 */
export const loadedEntity: { key: string; name: string | null } = $state({ key: '', name: null });

/** Display name of an entity: the title of its crud's View operation, else its `name`. */
export function entityDisplayName(
	crud: CrudDefinition<unknown> | undefined,
	item: unknown
): string {
	if (!item || typeof item !== 'object' || Array.isArray(item)) {
		return '';
	}
	const view = crud?.options.operations.find((operation) => operation.name === 'view');
	const title = (view?.options as { title?: unknown } | undefined)?.title;
	try {
		if (typeof title === 'function') {
			return String(title(item));
		}
	} catch {
		// Falls back to the name.
	}
	const name = (item as Record<string, unknown>).name;
	return typeof name === 'string' ? name : '';
}

/** `AdminConfig.onEntityLoaded` of the dashboard made of `cruds`. */
export function entityLoadedHandler(cruds: CrudDefinition<unknown>[]) {
	return ({ crud, operation, item }: { crud: string; operation: string; item: unknown }) => {
		const id = (item as { id?: unknown } | null)?.id;
		loadedEntity.key = `${crud}/${operation}/${typeof id === 'string' ? id : ''}`;
		loadedEntity.name =
			entityDisplayName(
				cruds.find((definition) => definition.name === crud),
				item
			) || null;
	};
}
