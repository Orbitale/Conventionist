import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { createTestDatabase, DRIVER_KINDS, type TestDatabase } from '#lib/server/db/testing.ts';
import { searchCondition, searchFold, searchTerms } from './search.ts';

describe('search normalisation (QUIRKS-1 Q-16)', () => {
	it('folds case, accents and the letters NFKD keeps', () => {
		expect(searchFold('Activité de Jeu')).toBe('activite de jeu');
		expect(searchFold('ÉTAGE Ça Œuvre Æsir Straße Øl Łódź Đakovo')).toBe(
			'etage ca oeuvre aesir strasse ol lodz dakovo'
		);
		// NFKD compatibility forms: ligatures, full-width letters, superscripts.
		expect(searchFold('ﬁnal ＡＢＣ x²')).toBe('final abc x2');
		expect(searchFold(null)).toBeNull();
		expect(searchFold(42)).toBe('42');
	});

	it('splits on any white space and drops empty terms', () => {
		expect(searchTerms('  bulk\t 1 x ')).toEqual(['bulk', '1', 'x']);
		expect(searchTerms('   ')).toEqual([]);
	});

	it('builds an AND of ORs, wildcards escaped', () => {
		expect(searchCondition('', ['a.name'])).toBeNull();
		expect(searchCondition('x', [])).toBeNull();
		expect(searchCondition('Été 50%', ['a.name', 'a.description'])).toEqual({
			sql:
				"((search_fold(a.name) LIKE ? ESCAPE '\\' OR search_fold(a.description) LIKE ? ESCAPE '\\')" +
				" AND (search_fold(a.name) LIKE ? ESCAPE '\\' OR search_fold(a.description) LIKE ? ESCAPE '\\'))",
			params: ['%ete%', '%ete%', '%50\\%%', '%50\\%%']
		});
	});
});

describe.each(DRIVER_KINDS)('search_fold SQL function (%s)', (kind) => {
	let db: TestDatabase;
	beforeEach(async () => {
		db = await createTestDatabase(kind);
	});
	afterEach(() => db.close());

	it('is registered on the connection and matches the TS function', async () => {
		expect(
			await db.get(
				"SELECT search_fold('Activité ÉTÉ') AS a, search_fold(NULL) AS b, search_fold(7) AS c"
			)
		).toEqual({ a: 'activite ete', b: null, c: '7' });
	});

	it('finds every word in any column, case- and accent-insensitively', async () => {
		await db.exec(`CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT, city TEXT);
			INSERT INTO t VALUES (1, 'Bulk activity 01', 'Paris'), (2, 'Bulk activity 12', NULL),
				(3, 'Activité de jeu', 'Évry'), (4, '50% off', 'Lyon')`);
		const ids = async (search: string) => {
			const condition = searchCondition(search, ['name', 'city']);
			const rows = await db.query<{ id: number }>(
				`SELECT id FROM t WHERE ${condition?.sql ?? '1'} ORDER BY id`,
				condition?.params ?? []
			);
			return rows.map((row) => Number(row.id));
		};
		expect(await ids('bulk 1')).toEqual([1, 2]);
		expect(await ids('BULK 12')).toEqual([2]);
		expect(await ids('activite evry')).toEqual([3]);
		expect(await ids('ACTIVITÉ')).toEqual([3]);
		expect(await ids('activit')).toEqual([1, 2, 3]);
		expect(await ids('paris bulk')).toEqual([1]);
		expect(await ids('50%')).toEqual([4]);
		expect(await ids('5_')).toEqual([]);
	});
});
