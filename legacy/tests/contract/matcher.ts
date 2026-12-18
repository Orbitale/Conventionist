/**
 * Contract scenario engine, TypeScript side. The Rust side (`src-tauri/tests/contract.rs`)
 * implements exactly the same rules: keep both in sync (format documented in
 * `tests/contract/README.md`).
 *
 * Pattern rules (`expect.match`):
 * - object  → every key of the pattern must match the actual value (extra keys are ignored);
 * - array   → same length, element-wise match;
 * - `{ "$length": n }`            → array (or string) of length n;
 * - `{ "$keys": ["a", ...] }`     → object whose own keys are exactly these (any order): shape drift;
 * - `{ "$includes": [p, ...] }`   → array containing, for each pattern, at least one matching item (items may be shared);
 * - `{ "$excludes": [p, ...] }`   → array containing no item matching any pattern;
 * - `{ "$unordered": [p, ...] }`  → same length, each pattern matches a distinct item (any order);
 * - `"$any"`      → anything but absent;
 * - `"$absent"`   → key absent (or `undefined`);
 * - `"$null"`     → exactly `null`;
 * - `"$id"`       → a UUID string;
 * - `"$datetime"` → a `YYYY-MM-DDTHH:mm:ss` string;
 * - `"$ref:<step>.<path>"` → deep-equal to a value of an earlier step result (`$ref:copy.floors.0.id`);
 * - anything else → strict JSON equality.
 *
 * Parameter generators (`params`): `"$ref:..."` strings are replaced by the referenced value;
 * `{ "$dataUrl": { "mime": "image/png", "bytes": n } }` becomes a base64 data URL of `n` zero
 * bytes (prefixed by a valid PNG/GIF/JPEG signature when the size allows it; with `width` and
 * `height`, PNG gets an IHDR chunk and GIF its logical screen size);
 * `{ "$repeat": ["a", n] }` becomes the string repeated n times.
 */

export type Json = null | boolean | number | string | Json[] | { [key: string]: Json };

export interface ScenarioStep {
	name?: string;
	user?: string;
	command: string;
	params?: Record<string, Json>;
	expect: { ok: true; match?: Json } | { error: string; match?: Json };
	note?: string;
}

export interface Scenario {
	name: string;
	rules?: string[];
	fixtures?: 'demo' | 'users';
	user?: string;
	/** Restricts the scenario to some backends: `ts-web` (TS commands, web mode), `ts-local` (TS, tauri/demo mode), `rust`. Default: all applicable. */
	targets?: string[];
	note?: string;
	steps: ScenarioStep[];
}

export interface ScenarioFile {
	$comment?: string;
	scenarios: Scenario[];
}

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const DATETIME = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/;

export type Results = Map<string, unknown>;

export function resolveRef(ref: string, results: Results): unknown {
	const [stepName, ...path] = ref.split('.');
	if (!results.has(stepName)) {
		throw new Error(`Unknown step "${stepName}" in $ref:${ref}`);
	}
	let value: unknown = results.get(stepName);
	for (const key of path) {
		if (value === null || typeof value !== 'object') {
			throw new Error(`Cannot resolve $ref:${ref} (stopped at "${key}")`);
		}
		value = (value as Record<string, unknown>)[key];
	}
	if (value === undefined) {
		throw new Error(`$ref:${ref} is undefined`);
	}
	return value;
}

const SIGNATURES: Record<string, number[]> = {
	'image/png': [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a],
	'image/gif': [0x47, 0x49, 0x46, 0x38, 0x39, 0x61],
	'image/jpeg': [0xff, 0xd8, 0xff]
};

export function dataUrl(mime: string, bytes: number, width?: number, height?: number): string {
	const buffer = Buffer.alloc(bytes);
	(SIGNATURES[mime] ?? []).forEach((byte, i) => {
		if (i < bytes) buffer[i] = byte;
	});
	if (width !== undefined && height !== undefined) {
		if (mime === 'image/png' && bytes >= 24) {
			buffer.writeUInt32BE(13, 8);
			buffer.write('IHDR', 12, 'ascii');
			buffer.writeUInt32BE(width, 16);
			buffer.writeUInt32BE(height, 20);
		} else if (mime === 'image/gif' && bytes >= 10) {
			buffer.writeUInt16LE(width, 6);
			buffer.writeUInt16LE(height, 8);
		}
	}
	return `data:${mime};base64,${buffer.toString('base64')}`;
}

export function resolveParams(value: unknown, results: Results): unknown {
	if (typeof value === 'string' && value.startsWith('$ref:')) {
		return resolveRef(value.slice(5), results);
	}
	if (Array.isArray(value)) {
		return value.map((item) => resolveParams(item, results));
	}
	if (value !== null && typeof value === 'object') {
		const object = value as Record<string, unknown>;
		if (Object.keys(object).length === 1 && '$repeat' in object) {
			const [text, count] = object.$repeat as [string, number];
			return text.repeat(count);
		}
		if (Object.keys(object).length === 1 && '$dataUrl' in object) {
			const spec = object.$dataUrl as {
				mime: string;
				bytes: number;
				width?: number;
				height?: number;
			};
			return dataUrl(spec.mime, spec.bytes, spec.width, spec.height);
		}
		return Object.fromEntries(
			Object.entries(object).map(([key, item]) => [key, resolveParams(item, results)])
		);
	}
	return value;
}

function show(value: unknown): string {
	const text = JSON.stringify(value);
	return text === undefined ? 'undefined' : text.length > 300 ? `${text.slice(0, 300)}…` : text;
}

/** Returns the list of mismatches (empty = match). */
export function match(actual: unknown, pattern: unknown, results: Results, path = '$'): string[] {
	if (typeof pattern === 'string') {
		switch (pattern) {
			case '$any':
				return actual === undefined ? [`${path}: expected a value, got nothing`] : [];
			case '$absent':
				return actual === undefined ? [] : [`${path}: expected absent, got ${show(actual)}`];
			case '$null':
				return actual === null ? [] : [`${path}: expected null, got ${show(actual)}`];
			case '$id':
				return typeof actual === 'string' && UUID.test(actual)
					? []
					: [`${path}: expected a UUID, got ${show(actual)}`];
			case '$datetime':
				return typeof actual === 'string' && DATETIME.test(actual)
					? []
					: [`${path}: expected YYYY-MM-DDTHH:mm:ss, got ${show(actual)}`];
		}
		if (pattern.startsWith('$ref:')) {
			return match(actual, resolveRef(pattern.slice(5), results), results, path);
		}
	}
	if (Array.isArray(pattern)) {
		if (!Array.isArray(actual)) {
			return [`${path}: expected an array, got ${show(actual)}`];
		}
		if (actual.length !== pattern.length) {
			return [`${path}: expected ${pattern.length} items, got ${actual.length}: ${show(actual)}`];
		}
		return pattern.flatMap((item, i) => match(actual[i], item, results, `${path}[${i}]`));
	}
	if (pattern !== null && typeof pattern === 'object') {
		const object = pattern as Record<string, unknown>;
		const keys = Object.keys(object);
		if (keys.length === 1 && keys[0].startsWith('$')) {
			return matchOperator(actual, keys[0], object[keys[0]], results, path);
		}
		if (actual === null || typeof actual !== 'object' || Array.isArray(actual)) {
			return [`${path}: expected an object, got ${show(actual)}`];
		}
		return keys.flatMap((key) =>
			match((actual as Record<string, unknown>)[key], object[key], results, `${path}.${key}`)
		);
	}
	return actual === pattern ? [] : [`${path}: expected ${show(pattern)}, got ${show(actual)}`];
}

function matchOperator(
	actual: unknown,
	operator: string,
	argument: unknown,
	results: Results,
	path: string
): string[] {
	switch (operator) {
		case '$length': {
			const length =
				Array.isArray(actual) || typeof actual === 'string' ? actual.length : undefined;
			return length === argument
				? []
				: [`${path}: expected length ${argument}, got ${length} (${show(actual)})`];
		}
		case '$keys': {
			if (actual === null || typeof actual !== 'object' || Array.isArray(actual)) {
				return [`${path}: expected an object, got ${show(actual)}`];
			}
			const expected = [...(argument as string[])].sort();
			const keys = Object.keys(actual).sort();
			const missing = expected.filter((k) => !keys.includes(k));
			const extra = keys.filter((k) => !expected.includes(k));
			return missing.length || extra.length
				? [`${path}: keys differ, missing ${show(missing)}, unexpected ${show(extra)}`]
				: [];
		}
		case '$includes':
		case '$excludes':
		case '$unordered': {
			if (!Array.isArray(actual)) {
				return [`${path}: expected an array, got ${show(actual)}`];
			}
			const patterns = argument as unknown[];
			if (operator === '$excludes') {
				return patterns.flatMap((p) =>
					actual.some((item) => match(item, p, results).length === 0)
						? [`${path}: expected no item matching ${show(p)}, got ${show(actual)}`]
						: []
				);
			}
			if (operator === '$unordered' && actual.length !== patterns.length) {
				return [
					`${path}: expected ${patterns.length} items, got ${actual.length}: ${show(actual)}`
				];
			}
			// `$includes`: each pattern needs one matching item (items may be shared);
			// `$unordered`: a one-to-one assignment, items are consumed.
			const used = new Set<number>();
			const distinct = operator === '$unordered';
			return patterns.flatMap((p) => {
				const index = actual.findIndex(
					(item, i) => !(distinct && used.has(i)) && match(item, p, results).length === 0
				);
				if (index < 0) {
					return [`${path}: no item matches ${show(p)} in ${show(actual)}`];
				}
				used.add(index);
				return [];
			});
		}
	}
	throw new Error(`Unknown matcher operator ${operator} at ${path}`);
}
