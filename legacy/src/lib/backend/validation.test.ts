import { describe, expect, it } from 'vitest';
import type { Violation } from '#lib/types.ts';
import { truncateUtf16 } from './commands/public.ts';
import { hasImageMagic, imageSize, isValidEmail, validateMapImage } from './validation.ts';

const toDataUrl = (mime: string, bytes: number[]) =>
	`data:${mime};base64,${btoa(String.fromCharCode(...bytes))}`;

// 1x1 PNG.
const PNG =
	'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
// GIF header, 300x200 (little-endian).
const GIF = [...'GIF89a'].map((c) => c.charCodeAt(0)).concat([0x2c, 0x01, 0xc8, 0x00, 0, 0, 0]);
// JPEG: SOI, APP0 (length 4), SOF0 with height 480 and width 640.
const JPEG = [
	0xff, 0xd8, 0xff, 0xe0, 0x00, 0x04, 0x00, 0x00, 0xff, 0xc0, 0x00, 0x11, 0x08, 0x01, 0xe0, 0x02,
	0x80, 0x03
];

describe('isValidEmail (BR-055 strict, F-26)', () => {
	it.each([
		'a@b.co',
		'first.last+tag@example.com',
		"o'hara@sub.example.org",
		'local-admin@conventionist.localhost',
		'x@a-b.c'
	])('accepts %s', (email) => {
		expect(isValidEmail(email)).toBe(true);
	});

	it.each([
		'a"b@x.y',
		'a b@x.y',
		'a@b',
		'.a@x.y',
		'a.@x.y',
		'a..b@x.y',
		'a@-x.y',
		'a@x-.y',
		'a@x..y',
		'a@@x.y',
		'é@x.y',
		'\uFEFFa@x.y',
		'a@[127.0.0.1]',
		`${'a'.repeat(65)}@x.y`,
		`a@${'b'.repeat(64)}.y`,
		`a@${Array.from({ length: 5 }, () => 'b'.repeat(60)).join('.')}.fr`
	])('refuses %s', (email) => {
		expect(isValidEmail(email)).toBe(false);
	});
});

describe('map image headers (F-29)', () => {
	it('checks the magic number against the declared type', () => {
		const bytes = (values: number[]) => new Uint8Array(values);
		expect(hasImageMagic('image/gif', bytes(GIF))).toBe(true);
		expect(hasImageMagic('image/jpeg', bytes(JPEG))).toBe(true);
		expect(hasImageMagic('image/png', bytes(GIF))).toBe(false);
		expect(hasImageMagic('image/jpeg', bytes(GIF))).toBe(false);
	});

	it('reads the dimensions of PNG, GIF and JPEG headers', () => {
		expect(imageSize('image/gif', new Uint8Array(GIF))).toEqual({ width: 300, height: 200 });
		expect(imageSize('image/jpeg', new Uint8Array(JPEG))).toEqual({ width: 640, height: 480 });
		expect(imageSize('image/jpeg', new Uint8Array(JPEG.slice(0, 12)))).toBeNull();
	});

	it('stores the real dimensions instead of the client ones', () => {
		const violations: Violation[] = [];
		expect(validateMapImage(PNG, 800, 600, violations)).toMatchObject({ width: 1, height: 1 });
		expect(validateMapImage(toDataUrl('image/gif', GIF), null, null, violations)).toMatchObject({
			width: 300,
			height: 200,
			mime_type: 'image/gif'
		});
		expect(violations).toEqual([]);
	});

	it('falls back to the client dimensions when the header is truncated', () => {
		const violations: Violation[] = [];
		const truncated = toDataUrl('image/jpeg', [0xff, 0xd8, 0xff]);
		expect(validateMapImage(truncated, 10, 20, violations)).toMatchObject({
			width: 10,
			height: 20
		});
		expect(validateMapImage(truncated, null, null, violations)).toBeNull();
		expect(violations).toEqual([
			{ field: 'map_image', message: 'validators.map_dimensions_invalid' }
		]);
	});

	it('refuses malformed base64 instead of failing (atob semantics)', () => {
		const violations: Violation[] = [];
		expect(validateMapImage('data:image/png;base64,QQ=', 1, 1, violations)).toBeNull();
		expect(validateMapImage('data:image/png;base64,QUJDR', 1, 1, violations)).toBeNull();
		expect(violations).toEqual([
			{ field: 'map_image', message: 'validators.image_invalid' },
			{ field: 'map_image', message: 'validators.image_invalid' }
		]);
	});

	it('refuses an image whose bytes do not match its type', () => {
		const violations: Violation[] = [];
		expect(validateMapImage(toDataUrl('image/png', GIF), 1, 1, violations)).toBeNull();
		expect(violations).toEqual([{ field: 'map_image', message: 'validators.image_invalid' }]);
	});
});

describe('truncateUtf16 (F-20d)', () => {
	it('never splits a surrogate pair', () => {
		expect(truncateUtf16('abc', 5)).toBe('abc');
		expect(truncateUtf16('abcdef', 3)).toBe('abc');
		expect(truncateUtf16('ab\u{1F600}', 3)).toBe('ab');
		expect(truncateUtf16('ab\u{1F600}', 4)).toBe('ab\u{1F600}');
	});
});
