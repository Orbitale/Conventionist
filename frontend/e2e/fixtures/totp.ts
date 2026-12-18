/**
 * Codes TOTP (RFC 6238 : SHA-1, 6 chiffres, pas de 30 s) pour les comptes de test au second
 * facteur actif. Le backend n'accepte un pas de temps qu'UNE fois par compte, avec une tolérance
 * d'un pas avant et après : `nextTotpCode` distribue donc des pas strictement croissants.
 */
import { createHmac } from 'node:crypto';

export const TOTP_PERIOD_SECONDS = 30;
const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

export function base32Decode(encoded: string): Buffer {
	let bits = '';
	for (const char of encoded.replace(/=+$/, '').toUpperCase()) {
		const value = ALPHABET.indexOf(char);
		if (value === -1) throw new Error(`Caractère base32 invalide : ${char}`);
		bits += value.toString(2).padStart(5, '0');
	}
	const bytes: number[] = [];
	for (let offset = 0; offset + 8 <= bits.length; offset += 8) {
		bytes.push(Number.parseInt(bits.slice(offset, offset + 8), 2));
	}
	return Buffer.from(bytes);
}

/** Code du pas de temps `step` (nombre de périodes de 30 s depuis l'époque Unix). */
export function totpAt(secret: string, step: number): string {
	const counter = Buffer.alloc(8);
	counter.writeBigUInt64BE(BigInt(step));
	const digest = createHmac('sha1', base32Decode(secret)).update(counter).digest();
	const offset = (digest[digest.length - 1] ?? 0) & 0x0f;
	const binary = digest.readUInt32BE(offset) & 0x7fffffff;
	return String(binary % 1_000_000).padStart(6, '0');
}

export function currentStep(now: number = Date.now()): number {
	return Math.floor(now / 1000 / TOTP_PERIOD_SECONDS);
}

/** Marge avant la fin du pas en cours : au-delà, un code du pas précédent pourrait expirer en route. */
const SAFETY_MARGIN_MS = 10_000;

/** Plus ancien pas que le serveur acceptera encore à coup sûr le temps que la requête arrive. */
function oldestSafeStep(now: number = Date.now()): number {
	return currentStep(now + SAFETY_MARGIN_MS) - 1;
}

const lastStep = new Map<string, number>();

/**
 * Prochain code acceptable pour ce secret. Le premier appel prend le pas PRÉCÉDENT (toléré), ce
 * qui laisse trois codes utilisables sans attendre (pas -1, 0, +1) ; au-delà, attend le pas suivant.
 */
export async function nextTotpCode(secret: string): Promise<string> {
	const previous = lastStep.get(secret);
	let step = Math.max((previous ?? 0) + 1, oldestSafeStep());
	// Le serveur refuse un pas à plus d'une période dans le futur.
	while (step > currentStep() + 1) {
		await new Promise((resolve) => setTimeout(resolve, 500));
	}
	step = Math.max(step, oldestSafeStep());
	lastStep.set(secret, step);
	return totpAt(secret, step);
}
