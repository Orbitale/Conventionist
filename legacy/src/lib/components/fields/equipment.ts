import type { Equipment } from '#lib/types.ts';

export interface EquipmentRow {
	name: string;
	quantity: number | null;
}

export function toRows(equipment: Equipment | null | undefined): EquipmentRow[] {
	return Object.entries(equipment ?? {}).map(([name, quantity]) => ({ name, quantity }));
}

/**
 * Rows → `{ name: quantity }` (legacy `AssociativeArrayType`, BR-037): names trimmed, empty names
 * ignored, duplicates collapse (last wins), empty quantities count as 0.
 */
export function toEquipment(rows: EquipmentRow[]): Equipment {
	const equipment: Equipment = {};
	for (const row of rows) {
		const name = row.name.trim();
		if (name) {
			equipment[name] = row.quantity ?? 0;
		}
	}
	return equipment;
}
