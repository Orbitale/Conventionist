import demoData from '../../../database/fixtures/demo.json';
import type { SqlDriver, SqlValue } from './driver.ts';
import { formatDbDateTime } from './sql.ts';

/**
 * Loader of `database/fixtures/*.json` (format documented in `database/fixtures/README.md`).
 * The Rust `load_demo_data` command implements exactly the same conversions.
 */
export interface FixtureFile {
	version: number;
	tables: { table: string; rows: Record<string, unknown>[] }[];
}

export const DEMO_FIXTURES = demoData as FixtureFile;

const RELATIVE_DATE = /^\$today([+-]\d+)d (\d{2}):(\d{2}):(\d{2})$/;
const IDENTIFIER = /^[a-z_][a-z0-9_]*$/;

export function resolveFixtureValue(value: unknown, now: Date): SqlValue {
	if (value === null || value === undefined) {
		return null;
	}
	if (typeof value === 'boolean') {
		return value ? 1 : 0;
	}
	if (typeof value === 'number') {
		return value;
	}
	if (typeof value === 'string') {
		if (value === '$now') {
			return formatDbDateTime(now);
		}
		const match = RELATIVE_DATE.exec(value);
		if (match) {
			const date = new Date(now.getFullYear(), now.getMonth(), now.getDate() + Number(match[1]));
			date.setHours(Number(match[2]), Number(match[3]), Number(match[4]));
			return formatDbDateTime(date);
		}
		return value;
	}
	return JSON.stringify(value);
}

function assertIdentifier(name: string): string {
	if (!IDENTIFIER.test(name)) {
		throw new Error(`Invalid identifier in fixtures: "${name}"`);
	}
	return name;
}

/** Inserts the fixtures in one transaction (the caller decides whether to wipe first). */
export async function loadFixtures(
	db: SqlDriver,
	fixtures: FixtureFile = DEMO_FIXTURES,
	now: Date = new Date()
): Promise<void> {
	await db.transaction(async (tx) => {
		for (const { table, rows } of fixtures.tables) {
			for (const row of rows) {
				const columns = Object.keys(row).map(assertIdentifier);
				await tx.run(
					`INSERT INTO ${assertIdentifier(table)} (${columns.join(', ')}) VALUES (${columns.map(() => '?').join(', ')})`,
					columns.map((column) => resolveFixtureValue(row[column], now))
				);
			}
		}
	});
}

/**
 * Deletes every row of the tables listed in the fixtures (children first), then loads them.
 * Users that are not in the fixtures (e.g. the local administrator) are kept, as are their
 * sessions.
 */
export async function resetToFixtures(
	db: SqlDriver,
	fixtures: FixtureFile = DEMO_FIXTURES,
	now: Date = new Date()
): Promise<void> {
	await db.transaction(async (tx) => {
		const tables = fixtures.tables.map(({ table }) => assertIdentifier(table));
		for (const table of [...tables].reverse()) {
			if (table === 'users') {
				const ids =
					fixtures.tables.find((t) => t.table === 'users')?.rows.map((r) => String(r.id)) ?? [];
				if (ids.length) {
					await tx.run(`DELETE FROM users WHERE id IN (${ids.map(() => '?').join(', ')})`, ids);
				}
			} else {
				await tx.run(`DELETE FROM ${table}`);
			}
		}
		await loadFixtures(tx, fixtures, now);
	});
}
