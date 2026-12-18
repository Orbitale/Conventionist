/**
 * PNG minimal pour les simulations et les tests (jamais importé par une page) : encodeur sans
 * compression (blocs « stored » de zlib), lecture des dimensions, extraction d'un PNG d'un corps
 * `multipart/form-data`. Sans dépendance : utilisable dans Node (Playwright) comme dans le navigateur.
 */
const SIGNATURE = [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a];

const CRC_TABLE = (() => {
	const table = new Uint32Array(256);
	for (let n = 0; n < 256; n += 1) {
		let c = n;
		for (let k = 0; k < 8; k += 1) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
		table[n] = c >>> 0;
	}
	return table;
})();

function crc32(bytes: Uint8Array): number {
	let crc = 0xffffffff;
	for (const byte of bytes) crc = (CRC_TABLE[(crc ^ byte) & 0xff] as number) ^ (crc >>> 8);
	return (crc ^ 0xffffffff) >>> 0;
}

function adler32(bytes: Uint8Array): number {
	let a = 1;
	let b = 0;
	for (const byte of bytes) {
		a = (a + byte) % 65521;
		b = (b + a) % 65521;
	}
	return ((b << 16) | a) >>> 0;
}

function u32(value: number): number[] {
	return [(value >>> 24) & 0xff, (value >>> 16) & 0xff, (value >>> 8) & 0xff, value & 0xff];
}

function chunk(type: string, data: Uint8Array): Uint8Array {
	const body = new Uint8Array(4 + data.length);
	for (let i = 0; i < 4; i += 1) body[i] = type.charCodeAt(i);
	body.set(data, 4);
	const out = new Uint8Array(12 + data.length);
	out.set(u32(data.length), 0);
	out.set(body, 4);
	out.set(u32(crc32(body)), 8 + data.length);
	return out;
}

function zlibStored(raw: Uint8Array): Uint8Array {
	const blocks = Math.max(1, Math.ceil(raw.length / 65535));
	const out = new Uint8Array(2 + raw.length + blocks * 5 + 4);
	out[0] = 0x78;
	out[1] = 0x01;
	let offset = 2;
	for (let i = 0; i < blocks; i += 1) {
		const part = raw.subarray(i * 65535, Math.min(raw.length, (i + 1) * 65535));
		out[offset] = i === blocks - 1 ? 1 : 0;
		out[offset + 1] = part.length & 0xff;
		out[offset + 2] = (part.length >>> 8) & 0xff;
		out[offset + 3] = ~part.length & 0xff;
		out[offset + 4] = (~part.length >>> 8) & 0xff;
		out.set(part, offset + 5);
		offset += 5 + part.length;
	}
	out.set(u32(adler32(raw)), offset);
	return out;
}

/** Encode une image RVB 8 bits ; `pixel(x, y)` rend la couleur de chaque point. */
export function encodePng(
	width: number,
	height: number,
	pixel: (x: number, y: number) => readonly [number, number, number]
): Uint8Array {
	const stride = width * 3 + 1;
	const raw = new Uint8Array(stride * height);
	for (let y = 0; y < height; y += 1) {
		for (let x = 0; x < width; x += 1) {
			const [r, g, b] = pixel(x, y);
			const at = y * stride + 1 + x * 3;
			raw[at] = r;
			raw[at + 1] = g;
			raw[at + 2] = b;
		}
	}
	const header = new Uint8Array([...u32(width), ...u32(height), 8, 2, 0, 0, 0]);
	const parts = [
		new Uint8Array(SIGNATURE),
		chunk('IHDR', header),
		chunk('IDAT', zlibStored(raw)),
		chunk('IEND', new Uint8Array(0))
	];
	const out = new Uint8Array(parts.reduce((total, part) => total + part.length, 0));
	let offset = 0;
	for (const part of parts) {
		out.set(part, offset);
		offset += part.length;
	}
	return out;
}

/** Plan de démonstration : fond clair quadrillé, cadre sombre. */
export function samplePlanPng(width = 600, height = 400): Uint8Array {
	return encodePng(width, height, (x, y) => {
		if (x < 4 || y < 4 || x >= width - 4 || y >= height - 4) return [60, 60, 60];
		if (x % 100 < 2 || y % 100 < 2) return [190, 200, 215];
		return [240, 243, 247];
	});
}

function indexOfSignature(bytes: Uint8Array): number {
	outer: for (let i = 0; i + SIGNATURE.length <= bytes.length; i += 1) {
		for (let j = 0; j < SIGNATURE.length; j += 1) if (bytes[i + j] !== SIGNATURE[j]) continue outer;
		return i;
	}
	return -1;
}

/** Dimensions d'un PNG (lues dans IHDR), ou `undefined` si ce n'en est pas un. */
export function pngSize(bytes: Uint8Array): { width: number; height: number } | undefined {
	if (indexOfSignature(bytes) !== 0 || bytes.length < 24) return undefined;
	const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
	return { width: view.getUint32(16), height: view.getUint32(20) };
}

/** Extrait le premier PNG contenu dans un tampon (corps `multipart/form-data`). */
export function findPng(bytes: Uint8Array): Uint8Array | undefined {
	const start = indexOfSignature(bytes);
	if (start < 0) return undefined;
	const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
	let offset = start + 8;
	while (offset + 12 <= bytes.length) {
		const length = view.getUint32(offset);
		const type = String.fromCharCode(...bytes.subarray(offset + 4, offset + 8));
		offset += 12 + length;
		if (type === 'IEND') return bytes.slice(start, offset);
	}
	return undefined;
}
