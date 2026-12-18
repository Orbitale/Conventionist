import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { LOCAL_USER, type CommandContext } from '#lib/backend/context.ts';
import { executeCommand } from '#lib/backend/commands/index.ts';
import { BackendError } from '#lib/backend/errors.ts';
import { DEMO_FIXTURES, loadFixtures, type FixtureFile } from '#lib/backend/fixtures.ts';
import {
	createTestDatabase,
	FIXED_NOW,
	type DriverKind,
	type TestDatabase
} from '#lib/server/db/testing.ts';
import type { CurrentUser, Role } from '#lib/types.ts';
import { match, resolveParams, type Results, type Scenario, type ScenarioFile } from './matcher.ts';

export const CONTRACT_DIR = join(import.meta.dirname);
export const SCENARIO_DIR = join(CONTRACT_DIR, 'scenarios');

export interface LoadedScenario extends Scenario {
	file: string;
}

export function loadScenarios(): LoadedScenario[] {
	return readdirSync(SCENARIO_DIR)
		.filter((file) => file.endsWith('.json'))
		.sort()
		.flatMap((file) => {
			const content = JSON.parse(readFileSync(join(SCENARIO_DIR, file), 'utf8')) as ScenarioFile;
			return content.scenarios.map((scenario) => ({ ...scenario, file }));
		});
}

export interface KnownFailures {
	[backend: string]: Record<string, string>;
}

export function loadKnownFailures(): KnownFailures {
	const content = JSON.parse(readFileSync(join(CONTRACT_DIR, 'known-failures.json'), 'utf8'));
	return Object.fromEntries(
		Object.entries(content).filter(([key]) => !key.startsWith('$'))
	) as KnownFailures;
}

/** Scenario users: the fixture users (same ids as `testing.ts`), the local admin and anonymous. */
export function scenarioUser(key: string): CurrentUser | null {
	if (key === 'anonymous') {
		return null;
	}
	if (key === 'local') {
		return LOCAL_USER;
	}
	const row = DEMO_FIXTURES.tables
		.find((table) => table.table === 'users')
		?.rows.find((user) => user.username === key);
	if (!row) {
		throw new Error(`Unknown scenario user "${key}"`);
	}
	const stored = row.roles as Role[];
	const roles: Role[] = ['ROLE_USER', ...stored.filter((role) => role !== 'ROLE_USER')];
	return {
		id: String(row.id),
		username: String(row.username),
		email: String(row.email),
		roles,
		locale: String(row.locale),
		timezone: String(row.timezone),
		is_admin: roles.includes('ROLE_ADMIN')
	};
}

function usersOnly(fixtures: FixtureFile): FixtureFile {
	return { ...fixtures, tables: fixtures.tables.filter((table) => table.table === 'users') };
}

async function openScenarioDatabase(scenario: Scenario, kind: DriverKind): Promise<TestDatabase> {
	const db = await createTestDatabase(kind);
	const fixtures = scenario.fixtures === 'users' ? usersOnly(DEMO_FIXTURES) : DEMO_FIXTURES;
	await loadFixtures(db, fixtures, FIXED_NOW);
	return db;
}

const wire = (value: unknown): unknown =>
	value === undefined ? undefined : JSON.parse(JSON.stringify(value));

/**
 * Runs a scenario against the TS commands; returns the list of failures (empty = pass).
 * Steps run as `web` (context user from the session) except the `local` user, which runs in
 * `tauri` mode like the desktop app and the demo.
 */
export async function runScenario(scenario: Scenario, kind: DriverKind): Promise<string[]> {
	const db = await openScenarioDatabase(scenario, kind);
	const results: Results = new Map();
	try {
		for (const [index, step] of scenario.steps.entries()) {
			const label = `step ${index + 1} (${step.name ?? step.command})`;
			const userKey = step.user ?? scenario.user ?? 'admin';
			const ctx: CommandContext = {
				user: scenarioUser(userKey),
				mode: userKey === 'local' ? 'tauri' : 'web',
				now: () => FIXED_NOW
			};
			let ok: unknown;
			let error: unknown;
			let failed = false;
			try {
				ok = wire(
					await executeCommand(step.command, resolveParams(step.params ?? {}, results), ctx, db)
				);
			} catch (e) {
				if (!(e instanceof BackendError)) {
					throw e;
				}
				failed = true;
				error = wire(e.toJSON());
			}
			const expect = step.expect;
			if ('ok' in expect) {
				if (failed) {
					return [`${label}: expected success, got error ${JSON.stringify(error)}`];
				}
				const mismatches = expect.match === undefined ? [] : match(ok, expect.match, results);
				if (mismatches.length) {
					return mismatches.map((m) => `${label}: ${m}`);
				}
				if (step.name) results.set(step.name, ok);
			} else {
				if (!failed) {
					return [
						`${label}: expected error ${expect.error}, got success ${JSON.stringify(ok)?.slice(0, 300)}`
					];
				}
				const mismatches = match(error, { code: expect.error }, results).concat(
					expect.match === undefined ? [] : match(error, expect.match, results)
				);
				if (mismatches.length) {
					return mismatches.map((m) => `${label}: ${m}`);
				}
				if (step.name) results.set(step.name, error);
			}
		}
		return [];
	} finally {
		db.close();
	}
}
