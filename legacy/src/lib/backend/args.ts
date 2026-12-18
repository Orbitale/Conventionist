import { invalidParams } from './errors.ts';

type Fields = Record<string, unknown>;

function isFields(value: unknown): value is Fields {
	return typeof value === 'object' && value !== null && !Array.isArray(value);
}

/**
 * Typed reader of command parameters (port of PoS `backend-browser/args.ts`). It rejects what the
 * Rust backend would fail to deserialise with an `invalid_params` error, so both backends accept
 * and refuse the same inputs. Business validation (blank names, e-mails...) is NOT done here: it
 * produces `validation_failed` violations in the commands.
 */
export class Args {
	constructor(
		private readonly fields: Fields,
		private readonly path = ''
	) {
		if (!isFields(fields)) {
			throw invalidParams('Invalid arguments: expected an object');
		}
	}

	has(key: string): boolean {
		return this.fields[key] !== undefined;
	}

	/** Raw value, for validators that report wrong values as violations rather than bad params. */
	value(key: string): unknown {
		return this.fields[key];
	}

	/** `null`/missing → `null`; otherwise a nested object. */
	optionalObject(key: string): Args | null {
		const value = this.fields[key];
		return value === undefined || value === null ? null : this.object(key);
	}

	/** Missing → `undefined` (field not sent); otherwise an array of objects. */
	optionalObjectList(key: string): Args[] | undefined {
		const value = this.fields[key];
		if (value === undefined) {
			return undefined;
		}
		if (!Array.isArray(value) || !value.every(isFields)) {
			throw invalidParams(`Invalid argument \`${this.path}${key}\`: expected an array of objects`);
		}
		return value.map((item, index) => new Args(item as Fields, `${this.path}${key}.${index}.`));
	}

	string(key: string, fallback?: string): string {
		return this.read(key, 'a string', (value) => typeof value === 'string', fallback);
	}

	/** `null`/missing → `null`; empty or blank strings are kept (commands normalise them). */
	optionalString(key: string): string | null {
		return this.read<string | null>(
			key,
			'a string or null',
			(value) => value === null || typeof value === 'string',
			null
		);
	}

	integer(key: string, fallback?: number): number {
		return this.read<number>(key, 'an integer', Number.isSafeInteger, fallback);
	}

	optionalInteger(key: string): number | null {
		return this.read<number | null>(
			key,
			'an integer or null',
			(value) => value === null || Number.isSafeInteger(value),
			null
		);
	}

	boolean(key: string, fallback?: boolean): boolean {
		return this.read(key, 'a boolean', (value) => typeof value === 'boolean', fallback);
	}

	oneOf<T extends string>(key: string, values: readonly T[], fallback?: T): T {
		return this.read(
			key,
			`one of ${values.join(', ')}`,
			(value) => values.includes(value as T),
			fallback
		);
	}

	stringList(key: string, fallback?: string[]): string[] {
		return this.read<string[]>(
			key,
			'an array of strings',
			(value) => Array.isArray(value) && value.every((item) => typeof item === 'string'),
			fallback
		);
	}

	/** `{ name: quantity }` map with non-negative integer quantities. */
	equipment(key: string): Record<string, number> {
		return this.read<Record<string, number>>(
			key,
			'an object of non-negative integers',
			(value) =>
				isFields(value) &&
				Object.values(value).every((v) => Number.isSafeInteger(v) && (v as number) >= 0),
			{}
		);
	}

	object(key: string): Args {
		return new Args(this.read(key, 'an object', isFields), `${this.path}${key}.`);
	}

	private read<T>(
		key: string,
		expected: string,
		isValid: (value: unknown) => boolean,
		fallback?: T
	): T {
		const value = this.fields[key];
		if (value === undefined && fallback !== undefined) {
			return fallback;
		}
		if (!isValid(value)) {
			throw invalidParams(`Invalid argument \`${this.path}${key}\`: expected ${expected}`);
		}
		return value as T;
	}
}
