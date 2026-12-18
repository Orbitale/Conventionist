import type { BindParams, Database } from 'sql.js';
import {
	createDriver,
	type DriverHooks,
	type RawConnection,
	type Row,
	type SqlDriver
} from '../driver.ts';
import { SEARCH_FOLD_FUNCTION, searchFold } from '../search.ts';

/** sql.js (SQLite compiled to WASM) implementation of `SqlDriver` (demo target). */
export function createSqlJsDriver(db: Database, hooks: DriverHooks = {}): SqlDriver {
	db.exec('PRAGMA foreign_keys = ON');
	// List searches (Q-16, `../search.ts`): same function as the node:sqlite driver and Rust.
	db.create_function(SEARCH_FOLD_FUNCTION, (value: string | number | null) => searchFold(value));

	const raw: RawConnection = {
		all(sql, params) {
			const statement = db.prepare(sql);
			try {
				statement.bind(params as BindParams);
				const rows: Row[] = [];
				while (statement.step()) {
					rows.push(statement.getAsObject() as Row);
				}
				return rows;
			} finally {
				statement.free();
			}
		},
		run(sql, params) {
			db.run(sql, params as BindParams);
			return { changes: db.getRowsModified() };
		},
		exec(sql) {
			db.exec(sql);
		}
	};

	return createDriver(raw, hooks);
}
