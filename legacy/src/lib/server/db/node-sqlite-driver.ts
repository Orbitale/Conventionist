import { DatabaseSync, type SQLInputValue, type StatementSync } from 'node:sqlite';
import {
	createDriver,
	type RawConnection,
	type Row,
	type SqlDriver,
	type SqlParams
} from '#lib/backend/driver.ts';
import { SEARCH_FOLD_FUNCTION, searchFold } from '#lib/backend/search.ts';

export interface NodeSqliteDriver extends SqlDriver {
	close(): void;
}

/**
 * `node:sqlite` implementation of `SqlDriver` (web target, and the command tests).
 * `path` is a file path or `:memory:`.
 */
export function openNodeSqlite(path: string): NodeSqliteDriver {
	const db = new DatabaseSync(path);
	db.exec('PRAGMA foreign_keys = ON');
	db.exec('PRAGMA busy_timeout = 5000');
	if (path !== ':memory:') {
		db.exec('PRAGMA journal_mode = WAL');
	}
	// List searches (Q-16, `#lib/backend/search.ts`).
	db.function(SEARCH_FOLD_FUNCTION, { deterministic: true }, (value) =>
		searchFold(value as string | number | null)
	);

	const statements = new Map<string, StatementSync>();
	function prepare(sql: string): StatementSync {
		let statement = statements.get(sql);
		if (!statement) {
			statement = db.prepare(sql);
			statements.set(sql, statement);
		}
		return statement;
	}

	const bind = (params: SqlParams) => params as SQLInputValue[];

	const raw: RawConnection = {
		all: (sql, params) => prepare(sql).all(...bind(params)) as Row[],
		run: (sql, params) => ({ changes: Number(prepare(sql).run(...bind(params)).changes) }),
		exec: (sql) => db.exec(sql)
	};

	return Object.assign(createDriver(raw), {
		close: () => {
			statements.clear();
			db.close();
		}
	});
}
