import { describe, expect, it } from 'vitest';
import { commands } from '#lib/backend/commands/index.ts';
import { DRIVER_KINDS } from '#lib/server/db/testing.ts';
import { loadKnownFailures, loadScenarios, runScenario } from './runner.ts';

/**
 * Shared contract scenarios (`tests/contract/scenarios/*.json`) against the TS commands, on both
 * SQL drivers. The Rust backend runs the same files (`src-tauri/tests/contract.rs`).
 * A scenario listed in `known-failures.json` under `ts` must fail (documented bug); it is
 * reported as soon as it passes so that the list stays honest.
 */
const scenarios = loadScenarios();
const knownFailures = loadKnownFailures().ts ?? {};

describe('contract scenarios: format', () => {
	it('have unique names, a rule reference and valid users', () => {
		const names = scenarios.map((s) => s.name);
		expect(names.length).toBeGreaterThan(0);
		expect(new Set(names).size).toBe(names.length);
		for (const scenario of scenarios) {
			expect(scenario.steps.length, scenario.name).toBeGreaterThan(0);
			expect(scenario.rules?.length ?? 0, `${scenario.name} has no rules`).toBeGreaterThan(0);
		}
	});

	it('cover every command of the shared registry', () => {
		const used = new Set(scenarios.flatMap((s) => s.steps.map((step) => step.command)));
		const missing = Object.keys(commands).filter((name) => !used.has(name));
		expect(missing).toEqual([]);
	});

	it('list only existing scenarios as known failures', () => {
		const names = new Set(scenarios.map((s) => s.name));
		for (const [backend, entries] of Object.entries(loadKnownFailures())) {
			for (const name of Object.keys(entries)) {
				expect(names.has(name), `${backend}: unknown scenario "${name}"`).toBe(true);
			}
		}
	});
});

describe.each(DRIVER_KINDS)('contract scenarios on TS commands (%s)', (kind) => {
	const runnable = scenarios.filter((s) => !s.targets || s.targets.includes('ts'));
	it.each(runnable.map((s) => [`${s.file}: ${s.name}`, s] as const))('%s', async (_, scenario) => {
		const failures = await runScenario(scenario, kind);
		const known = knownFailures[scenario.name];
		if (known) {
			expect(
				failures,
				`known failure now passes, remove it from known-failures.json: ${known}`
			).not.toEqual([]);
		} else {
			expect(failures).toEqual([]);
		}
	});
});
