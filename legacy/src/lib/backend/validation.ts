import type { Equipment, Violation } from '#lib/types.ts';
import type { Args } from './args.ts';
import { validationFailed } from './errors.ts';
import { apiToDbDateTime } from './sql.ts';

/**
 * Port of the Symfony constraints used by the entities. Every helper appends `Violation`s whose
 * `message` is an i18n key of `validators.*`; `collectViolations()` throws them all at once.
 */

export const MAX_STRING_LENGTH = 255;
export const MAX_MAP_IMAGE_BYTES = 5 * 1024 * 1024;
export const MAP_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif'] as const;

export function collectViolations(violations: Violation[]): void {
	if (violations.length) {
		throw validationFailed(violations);
	}
}

function checkLength(field: string, value: string, violations: Violation[]): void {
	if (value.length > MAX_STRING_LENGTH) {
		violations.push({
			field,
			message: 'validators.too_long',
			params: { max: MAX_STRING_LENGTH }
		});
	}
}

/** `Assert\NotBlank(message: 'Please enter a name')` + VARCHAR(255). Returns the trimmed value. */
export function requiredText(
	payload: Args,
	field: string,
	violations: Violation[],
	message = 'validators.name_blank'
): string {
	const value = payload.string(field, '').trim();
	if (value === '') {
		violations.push({ field, message });
	} else {
		checkLength(field, value, violations);
	}
	return value;
}

/** Optional VARCHAR(255): trimmed, blank → `null`. */
export function nullableText(payload: Args, field: string, violations: Violation[]): string | null {
	const value = payload.optionalString(field)?.trim() ?? '';
	if (value === '') {
		return null;
	}
	checkLength(field, value, violations);
	return value;
}

/**
 * BR-055 `Email(mode: strict)` (F-26), same rules in Rust (`validation.rs`), see COMMANDS.md §1.1:
 * ASCII dot-atom local part (≤ 64), `@`, at least two LDH labels (≤ 63 each), whole ≤ 254.
 * Quoted local parts, comments and IP literals (rare RFC forms) are refused.
 */
const EMAIL =
	/^[A-Za-z0-9!#$%&'*+/=?^_`{|}~-]+(\.[A-Za-z0-9!#$%&'*+/=?^_`{|}~-]+)*@[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?)+$/;

export function isValidEmail(value: string): boolean {
	if (value.length > 254 || !EMAIL.test(value)) {
		return false;
	}
	return value.indexOf('@') <= 64;
}

/** `Assert\Email(mode: 'strict')` on a nullable field. */
export function validateEmail(field: string, value: string | null, violations: Violation[]): void {
	if (value !== null && !isValidEmail(value)) {
		violations.push({ field, message: 'validators.email_invalid' });
	}
}

const DATA_URL = /^data:(image\/[a-z]+);base64,([A-Za-z0-9+/]+={0,2})$/;

/**
 * Port of `MapImageField` (`Image(maxSize: 5M, mimeTypes: jpeg/png/gif)`) + the dimensions the
 * legacy `MapImagePersistListener` read with `getimagesize()`. The image is a data URL whose bytes
 * must match the declared type; its dimensions are read from the header when possible (F-29),
 * else the `map_width` / `map_height` measured by the client are used.
 */
export function validateMapImage(
	image: string | null,
	width: number | null,
	height: number | null,
	violations: Violation[]
): { image: string; width: number; height: number; mime_type: string } | null {
	if (image === null || image === '') {
		return null;
	}
	const match = DATA_URL.exec(image);
	if (!match || !(MAP_IMAGE_TYPES as readonly string[]).includes(match[1])) {
		violations.push({ field: 'map_image', message: 'validators.image_invalid' });
		return null;
	}
	const bytes = Math.floor((match[2].length * 3) / 4) - (match[2].match(/=+$/)?.[0].length ?? 0);
	if (bytes > MAX_MAP_IMAGE_BYTES) {
		violations.push({
			field: 'map_image',
			message: 'validators.image_too_large',
			params: { max: '5 MB' }
		});
		return null;
	}
	const header = decodeBase64Prefix(match[2], 64 * 1024);
	if (!header || !hasImageMagic(match[1], header)) {
		violations.push({ field: 'map_image', message: 'validators.image_invalid' });
		return null;
	}
	// F-29: the image's own dimensions win over the ones measured by the client.
	const size = imageSize(match[1], header);
	if (size) {
		width = size.width;
		height = size.height;
	}
	if (!width || !height || width < 1 || height < 1) {
		violations.push({ field: 'map_image', message: 'validators.map_dimensions_invalid' });
		return null;
	}
	return { image, width, height, mime_type: match[1] };
}

/**
 * Decodes the first `maxBytes` bytes of a base64 string (enough for the image headers), or `null`
 * where `atob` throws (bad length or padding of that prefix: `validators.image_invalid`). Rust
 * mirrors these `atob` semantics (`validation.rs` `decode_base64_prefix`).
 */
function decodeBase64Prefix(base64: string, maxBytes: number): Uint8Array | null {
	const chunk = base64.slice(0, Math.ceil(maxBytes / 3) * 4);
	let binary: string;
	try {
		binary = atob(chunk);
	} catch {
		return null;
	}
	const bytes = new Uint8Array(binary.length);
	for (let i = 0; i < binary.length; i++) {
		bytes[i] = binary.charCodeAt(i);
	}
	return bytes;
}

const startsWith = (bytes: Uint8Array, prefix: readonly number[]) =>
	prefix.every((byte, index) => bytes[index] === byte);

const PNG_MAGIC = [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a] as const;
const ascii = (text: string) => [...text].map((c) => c.charCodeAt(0));

/** The decoded bytes start with the magic number of the declared MIME type (F-29). */
export function hasImageMagic(mime: string, bytes: Uint8Array): boolean {
	switch (mime) {
		case 'image/png':
			return startsWith(bytes, PNG_MAGIC);
		case 'image/gif':
			return startsWith(bytes, ascii('GIF87a')) || startsWith(bytes, ascii('GIF89a'));
		case 'image/jpeg':
			return startsWith(bytes, [0xff, 0xd8, 0xff]);
		default:
			return false;
	}
}

/**
 * Width and height read from the image header (PNG IHDR, GIF logical screen, JPEG SOFn), or
 * `null` when the header is truncated. Same algorithm in Rust (COMMANDS.md §3.1).
 */
export function imageSize(
	mime: string,
	bytes: Uint8Array
): { width: number; height: number } | null {
	const u16be = (i: number) => (bytes[i] << 8) | bytes[i + 1];
	const u16le = (i: number) => bytes[i] | (bytes[i + 1] << 8);
	const u32be = (i: number) =>
		((bytes[i] << 24) >>> 0) + (bytes[i + 1] << 16) + (bytes[i + 2] << 8) + bytes[i + 3];
	if (mime === 'image/png') {
		// Signature (8) + IHDR length (4) + "IHDR" (4) + width (4) + height (4).
		if (bytes.length < 24 || !startsWith(bytes.subarray(12), ascii('IHDR'))) {
			return null;
		}
		return { width: u32be(16), height: u32be(20) };
	}
	if (mime === 'image/gif') {
		return bytes.length < 10 ? null : { width: u16le(6), height: u16le(8) };
	}
	if (mime === 'image/jpeg') {
		let offset = 2;
		while (offset + 4 <= bytes.length) {
			if (bytes[offset] !== 0xff) {
				return null;
			}
			const marker = bytes[offset + 1];
			if (marker === 0xff) {
				offset++; // fill byte
				continue;
			}
			if (marker === 0xd8 || marker === 0x01 || (marker >= 0xd0 && marker <= 0xd7)) {
				offset += 2; // markers without a length
				continue;
			}
			const length = u16be(offset + 2);
			const isSof =
				marker >= 0xc0 && marker <= 0xcf && marker !== 0xc4 && marker !== 0xc8 && marker !== 0xcc;
			if (isSof) {
				return offset + 9 <= bytes.length
					? { width: u16be(offset + 7), height: u16be(offset + 5) }
					: null;
			}
			if (marker === 0xd9 || marker === 0xda || length < 2) {
				return null;
			}
			offset += 2 + length;
		}
	}
	return null;
}

/** Runs `validate` and prefixes the `field` of the violations it adds (nested payloads). */
export function withPrefix<T>(
	prefix: string,
	violations: Violation[],
	validate: (v: Violation[]) => T
): T {
	const local: Violation[] = [];
	const result = validate(local);
	violations.push(...local.map((v) => ({ ...v, field: `${prefix}${v.field}` })));
	return result;
}

/**
 * Optional non-negative integer (`maxNumberOfParticipants`, `Type(int)` + HTML `min=0`).
 * `null`/missing → `null`; numbers that are not integers ≥ 0 → `validators.integer_invalid`;
 * other JSON types → `invalid_params` (like a failed Rust deserialisation).
 */
export function optionalPositiveInteger(
	payload: Args,
	field: string,
	violations: Violation[]
): number | null {
	const value = payload.value(field);
	if (value === undefined || value === null) {
		return null;
	}
	if (typeof value !== 'number') {
		return payload.optionalInteger(field); // throws invalid_params
	}
	if (!Number.isSafeInteger(value) || value < 0) {
		violations.push({ field, message: 'validators.integer_invalid' });
		return null;
	}
	return value;
}

/** Integer ≥ `min` (`number_of_attendees` ≥ 1, OQ-017): `validators.integer_min` with `{min}`. */
export function integerAtLeast(
	payload: Args,
	field: string,
	min: number,
	violations: Violation[],
	fallback?: number
): number {
	const value = payload.value(field) === undefined ? fallback : payload.value(field);
	if (typeof value !== 'number') {
		return payload.integer(field); // throws invalid_params
	}
	if (!Number.isSafeInteger(value) || value < min) {
		violations.push({ field, message: 'validators.integer_min', params: { min } });
	}
	return value;
}

/**
 * Equipment map (BR-037): `{ name: quantity }`, names trimmed and non-blank, quantities integers
 * ≥ 0, otherwise `validators.equipment_invalid`. Missing/null → `{}`. A non-object → `invalid_params`.
 */
export function equipment(payload: Args, field: string, violations: Violation[]): Equipment {
	const value = payload.value(field);
	if (value === undefined || value === null) {
		return {};
	}
	if (typeof value !== 'object' || Array.isArray(value)) {
		payload.object(field); // throws invalid_params
	}
	const result: Equipment = {};
	let valid = true;
	for (const [name, quantity] of Object.entries(value as Record<string, unknown>)) {
		const key = name.trim();
		if (
			key === '' ||
			key.length > MAX_STRING_LENGTH ||
			typeof quantity !== 'number' ||
			!Number.isSafeInteger(quantity) ||
			quantity < 0
		) {
			valid = false;
			continue;
		}
		result[key] = quantity;
	}
	if (!valid) {
		violations.push({ field, message: 'validators.equipment_invalid' });
	}
	return result;
}

/**
 * Required datetime `YYYY-MM-DDTHH:mm[:ss]` (local wall clock). Returns the DB form
 * `YYYY-MM-DD HH:MM:SS`, or `null` after adding a violation: missing, `null`, `""` or blank →
 * `validators.datetime_blank` (QUIRKS-1 Q-21), unparsable → `validators.datetime_invalid`.
 */
export function requiredDateTime(
	payload: Args,
	field: string,
	violations: Violation[]
): string | null {
	const value = payload.value(field);
	if (value !== undefined && value !== null && typeof value !== 'string') {
		payload.string(field); // throws invalid_params
	}
	const text = typeof value === 'string' ? value.trim() : '';
	if (text === '') {
		violations.push({ field, message: 'validators.datetime_blank' });
		return null;
	}
	const parsed = apiToDbDateTime(text);
	if (!parsed) {
		violations.push({ field, message: 'validators.datetime_invalid' });
	}
	return parsed;
}

/**
 * BR-006 (`LessThan(propertyPath: endsAt)` / `GreaterThan(propertyPath: startsAt)`): both sides
 * get a violation when `starts_at >= ends_at`. Values are DB datetimes (comparable as strings).
 */
export function validateDateRange(
	startsAt: string | null,
	endsAt: string | null,
	violations: Violation[]
): void {
	if (startsAt && endsAt && startsAt >= endsAt) {
		violations.push({ field: 'starts_at', message: 'validators.starts_before_ends' });
		violations.push({ field: 'ends_at', message: 'validators.ends_after_starts' });
	}
}

/** Optional id reference: missing, `null` or `""` → `null`. */
export function optionalId(payload: Args, field: string): string | null {
	const value = payload.optionalString(field)?.trim() ?? '';
	return value === '' ? null : value;
}

/** Required id reference: missing/blank → `validators.required` violation. */
export function requiredId(payload: Args, field: string, violations: Violation[]): string {
	const value = optionalId(payload, field);
	if (value === null) {
		violations.push({ field, message: 'validators.required' });
		return '';
	}
	return value;
}
