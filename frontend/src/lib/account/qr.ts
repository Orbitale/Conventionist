/**
 * QR code (ISO/IEC 18004), calculé SUR L'APPAREIL : le secret du second facteur ne part vers aucun
 * service d'images (SEC-26). Mode octet, correction M, versions 1 à 20 (666 octets) : assez pour une
 * adresse `otpauth://`. Fonctions pures ; `QrCode.svelte` dessine la matrice en SVG.
 */

/** Correction M : octets de correction par bloc, puis nombre de blocs, par version (1 à 20). */
const ECC_PER_BLOCK = [
	10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26
];
const BLOCKS = [1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16];
const MAX_VERSION = BLOCKS.length;
/** Bits de format du niveau de correction M. */
const LEVEL_M = 0;

const at = (values: readonly number[], index: number): number => values[index] ?? 0;
const bit = (value: number, index: number): boolean => ((value >>> index) & 1) !== 0;

/** Modules disponibles pour les données et la correction, hors motifs fixes. */
function rawModules(version: number): number {
	let count = (16 * version + 128) * version + 64;
	if (version >= 2) {
		const alignments = Math.floor(version / 7) + 2;
		count -= (25 * alignments - 10) * alignments - 55;
		if (version >= 7) count -= 36;
	}
	return count;
}

function dataCodewords(version: number): number {
	return (
		Math.floor(rawModules(version) / 8) - at(ECC_PER_BLOCK, version - 1) * at(BLOCKS, version - 1)
	);
}

/** Produit dans GF(2^8), polynôme 0x11D. */
function multiply(x: number, y: number): number {
	let product = 0;
	for (let index = 7; index >= 0; index -= 1) {
		product = (product << 1) ^ ((product >>> 7) * 0x11d);
		product ^= ((y >>> index) & 1) * x;
	}
	return product;
}

/** Reste de Reed-Solomon : les `degree` octets de correction de `data`. */
export function correctionBytes(data: readonly number[], degree: number): number[] {
	const divisor = new Array<number>(degree).fill(0);
	divisor[degree - 1] = 1;
	let root = 1;
	for (let step = 0; step < degree; step += 1) {
		for (let index = 0; index < degree; index += 1) {
			divisor[index] = multiply(at(divisor, index), root) ^ at(divisor, index + 1);
		}
		root = multiply(root, 2);
	}
	const remainder = new Array<number>(degree).fill(0);
	for (const value of data) {
		const factor = value ^ (remainder.shift() ?? 0);
		remainder.push(0);
		for (let index = 0; index < degree; index += 1) {
			remainder[index] = at(remainder, index) ^ multiply(at(divisor, index), factor);
		}
	}
	return remainder;
}

function encode(bytes: Uint8Array, version: number): number[] {
	const capacity = dataCodewords(version);
	const bits: boolean[] = [];
	const push = (value: number, length: number) => {
		for (let index = length - 1; index >= 0; index -= 1) bits.push(bit(value, index));
	};
	push(4, 4);
	push(bytes.length, version < 10 ? 8 : 16);
	for (const value of bytes) push(value, 8);
	push(0, Math.min(4, capacity * 8 - bits.length));
	push(0, (8 - (bits.length % 8)) % 8);
	const data: number[] = [];
	for (let index = 0; index < bits.length; index += 8) {
		data.push(bits.slice(index, index + 8).reduce((byte, on) => (byte << 1) | (on ? 1 : 0), 0));
	}
	for (let pad = 0xec; data.length < capacity; pad ^= 0xec ^ 0x11) data.push(pad);
	return interleave(data, version);
}

function interleave(data: readonly number[], version: number): number[] {
	const blockCount = at(BLOCKS, version - 1);
	const eccLength = at(ECC_PER_BLOCK, version - 1);
	const total = Math.floor(rawModules(version) / 8);
	const shortBlocks = blockCount - (total % blockCount);
	const shortLength = Math.floor(total / blockCount) - eccLength;
	const blocks: number[][] = [];
	const corrections: number[][] = [];
	let offset = 0;
	for (let index = 0; index < blockCount; index += 1) {
		const length = shortLength + (index < shortBlocks ? 0 : 1);
		const block = data.slice(offset, offset + length);
		offset += length;
		blocks.push(block);
		corrections.push(correctionBytes(block, eccLength));
	}
	const result: number[] = [];
	for (let index = 0; index <= shortLength; index += 1) {
		for (const block of blocks) if (index < block.length) result.push(at(block, index));
	}
	for (let index = 0; index < eccLength; index += 1) {
		for (const correction of corrections) result.push(at(correction, index));
	}
	return result;
}

function alignmentPositions(version: number): number[] {
	if (version === 1) return [];
	const count = Math.floor(version / 7) + 2;
	const step = Math.floor((version * 8 + count * 3 + 5) / (count * 4 - 4)) * 2;
	const positions = [6];
	for (let index = count - 2; index >= 0; index -= 1) {
		positions.push(version * 4 + 10 - index * step);
	}
	return positions;
}

const MASKS: ((x: number, y: number) => boolean)[] = [
	(x, y) => (x + y) % 2 === 0,
	(_x, y) => y % 2 === 0,
	(x) => x % 3 === 0,
	(x, y) => (x + y) % 3 === 0,
	(x, y) => (Math.floor(x / 3) + Math.floor(y / 2)) % 2 === 0,
	(x, y) => ((x * y) % 2) + ((x * y) % 3) === 0,
	(x, y) => (((x * y) % 2) + ((x * y) % 3)) % 2 === 0,
	(x, y) => (((x + y) % 2) + ((x * y) % 3)) % 2 === 0
];

class Matrix {
	readonly version: number;
	readonly size: number;
	readonly dark: boolean[][];
	/** Modules de motifs fixes : ni données ni masque. */
	readonly fixed: boolean[][];

	constructor(version: number) {
		this.version = version;
		this.size = version * 4 + 17;
		const grid = () => Array.from({ length: this.size }, () => new Array(this.size).fill(false));
		this.dark = grid() as boolean[][];
		this.fixed = grid() as boolean[][];
	}

	get(x: number, y: number): boolean {
		return this.dark[y]?.[x] ?? false;
	}

	set(x: number, y: number, dark: boolean): void {
		const row = this.dark[y];
		if (row) row[x] = dark;
	}

	private pattern(x: number, y: number, dark: boolean): void {
		if (x < 0 || y < 0 || x >= this.size || y >= this.size) return;
		this.set(x, y, dark);
		const row = this.fixed[y];
		if (row) row[x] = true;
	}

	drawPatterns(): void {
		const { size, version } = this;
		for (let index = 0; index < size; index += 1) {
			this.pattern(6, index, index % 2 === 0);
			this.pattern(index, 6, index % 2 === 0);
		}
		for (const [cx, cy] of [
			[3, 3],
			[size - 4, 3],
			[3, size - 4]
		] as const) {
			for (let dy = -4; dy <= 4; dy += 1) {
				for (let dx = -4; dx <= 4; dx += 1) {
					const distance = Math.max(Math.abs(dx), Math.abs(dy));
					this.pattern(cx + dx, cy + dy, distance !== 2 && distance !== 4);
				}
			}
		}
		const positions = alignmentPositions(version);
		const last = positions.length - 1;
		positions.forEach((cx, i) =>
			positions.forEach((cy, j) => {
				// Les trois coins sont occupés par les repères de position.
				if ((i === 0 && j === 0) || (i === 0 && j === last) || (i === last && j === 0)) return;
				for (let dy = -2; dy <= 2; dy += 1) {
					for (let dx = -2; dx <= 2; dx += 1) {
						this.pattern(cx + dx, cy + dy, Math.max(Math.abs(dx), Math.abs(dy)) !== 1);
					}
				}
			})
		);
		this.drawFormat(0);
		this.drawVersion();
	}

	drawFormat(mask: number): void {
		const { size } = this;
		const data = (LEVEL_M << 3) | mask;
		let remainder = data;
		for (let index = 0; index < 10; index += 1) {
			remainder = (remainder << 1) ^ ((remainder >>> 9) * 0x537);
		}
		const bits = ((data << 10) | remainder) ^ 0x5412;
		for (let index = 0; index <= 5; index += 1) this.pattern(8, index, bit(bits, index));
		this.pattern(8, 7, bit(bits, 6));
		this.pattern(8, 8, bit(bits, 7));
		this.pattern(7, 8, bit(bits, 8));
		for (let index = 9; index < 15; index += 1) this.pattern(14 - index, 8, bit(bits, index));
		for (let index = 0; index < 8; index += 1) this.pattern(size - 1 - index, 8, bit(bits, index));
		for (let index = 8; index < 15; index += 1)
			this.pattern(8, size - 15 + index, bit(bits, index));
		this.pattern(8, size - 8, true);
	}

	private drawVersion(): void {
		if (this.version < 7) return;
		let remainder = this.version;
		for (let index = 0; index < 12; index += 1) {
			remainder = (remainder << 1) ^ ((remainder >>> 11) * 0x1f25);
		}
		const bits = (this.version << 12) | remainder;
		for (let index = 0; index < 18; index += 1) {
			const a = this.size - 11 + (index % 3);
			const b = Math.floor(index / 3);
			this.pattern(a, b, bit(bits, index));
			this.pattern(b, a, bit(bits, index));
		}
	}

	/** Pose les octets en zigzag, de droite à gauche, par colonnes de deux. */
	drawData(codewords: readonly number[]): void {
		let index = 0;
		for (let right = this.size - 1; right >= 1; right -= 2) {
			if (right === 6) right = 5;
			for (let step = 0; step < this.size; step += 1) {
				for (let side = 0; side < 2; side += 1) {
					const x = right - side;
					const upward = ((right + 1) & 2) === 0;
					const y = upward ? this.size - 1 - step : step;
					if (this.fixed[y]?.[x] || index >= codewords.length * 8) continue;
					this.set(x, y, bit(at(codewords, index >>> 3), 7 - (index & 7)));
					index += 1;
				}
			}
		}
	}

	applyMask(mask: number): void {
		const masked = MASKS[mask];
		if (!masked) return;
		for (let y = 0; y < this.size; y += 1) {
			for (let x = 0; x < this.size; x += 1) {
				if (!this.fixed[y]?.[x] && masked(x, y)) this.set(x, y, !this.get(x, y));
			}
		}
	}

	/** Pénalité de lisibilité (séries, pavés, faux repères, équilibre clair / sombre). */
	penalty(): number {
		const { size } = this;
		let score = 0;
		let dark = 0;
		const finder = /(?=10111010000|00001011101)/g;
		for (let a = 0; a < size; a += 1) {
			for (const horizontal of [true, false]) {
				let line = '';
				for (let b = 0; b < size; b += 1) {
					line += (horizontal ? this.get(b, a) : this.get(a, b)) ? '1' : '0';
				}
				for (const run of line.match(/0{5,}|1{5,}/g) ?? []) score += run.length - 2;
				score += [...line.matchAll(finder)].length * 40;
				if (horizontal) dark += line.replaceAll('0', '').length;
			}
		}
		for (let y = 0; y < size - 1; y += 1) {
			for (let x = 0; x < size - 1; x += 1) {
				const color = this.get(x, y);
				if (
					color === this.get(x + 1, y) &&
					color === this.get(x, y + 1) &&
					color === this.get(x + 1, y + 1)
				)
					score += 3;
			}
		}
		const total = size * size;
		return score + Math.max(0, Math.ceil(Math.abs(dark * 20 - total * 10) / total) - 1) * 10;
	}
}

/** Matrice du QR code : `true` = module sombre. Lève si le texte est trop long. */
export function qrMatrix(text: string): boolean[][] {
	const bytes = new TextEncoder().encode(text);
	let version = 1;
	while (
		version <= MAX_VERSION &&
		4 + (version < 10 ? 8 : 16) + bytes.length * 8 > dataCodewords(version) * 8
	) {
		version += 1;
	}
	if (version > MAX_VERSION) throw new RangeError('Texte trop long pour un QR code.');

	const matrix = new Matrix(version);
	matrix.drawPatterns();
	matrix.drawData(encode(bytes, version));
	let best = 0;
	let lowest = Number.POSITIVE_INFINITY;
	for (let mask = 0; mask < MASKS.length; mask += 1) {
		matrix.applyMask(mask);
		matrix.drawFormat(mask);
		const score = matrix.penalty();
		if (score < lowest) {
			best = mask;
			lowest = score;
		}
		matrix.applyMask(mask); // Masque involutif : on revient aux données brutes.
	}
	matrix.applyMask(best);
	matrix.drawFormat(best);
	return matrix.dark;
}

/** Tracé SVG des modules sombres (`d` d'un `<path>`), une unité par module. */
export function qrPath(matrix: readonly (readonly boolean[])[]): string {
	return matrix
		.flatMap((row, y) => row.map((dark, x) => (dark ? `M${x},${y}h1v1h-1z` : '')))
		.join('');
}
