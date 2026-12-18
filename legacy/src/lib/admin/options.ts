import { api_call } from '#lib/api.ts';
import type { Paginated, Ref } from '#lib/types.ts';

/** Select options from `Ref`s (`list_*_options` commands). */
export function toOptions(refs: { id: string; name: string; label?: string }[]): {
	value: string;
	label: string;
}[] {
	return refs.map((ref) => ({ value: ref.id, label: ref.label ?? ref.name }));
}

/** Every item of a paginated `list_*` command (pages of 100, the contract's maximum). */
export async function listAll<T>(
	command: string,
	params: Record<string, unknown> = {}
): Promise<T[]> {
	const items: T[] = [];
	for (let page = 1; page < 1000; page++) {
		const result = await api_call<Paginated<T>>(command, { ...params, page, perPage: 100 });
		items.push(...result.items);
		if (items.length >= result.total || result.items.length === 0) {
			break;
		}
	}
	return items;
}

export function refName(refs: Ref[], id: string | null | undefined): string {
	return refs.find((ref) => ref.id === id)?.name ?? '';
}
