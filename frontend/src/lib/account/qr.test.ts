import { describe, expect, it } from 'vitest';
import { correctionBytes, qrMatrix } from './qr.ts';

/**
 * L'encodeur a été confronté à un décodeur tiers (112 textes, versions 1 à 20) ; ces tests fixent
 * sa structure et un calcul de correction connu de la norme ISO 18004.
 */
describe('QR code dessiné sur l’appareil', () => {
	it('calcule la correction de « HELLO WORLD » en 1-M', () => {
		const data = [32, 91, 11, 120, 209, 114, 220, 77, 67, 64, 236, 17, 236, 17, 236, 17];
		expect([...correctionBytes(data, 10)]).toEqual([196, 35, 39, 119, 235, 215, 231, 226, 93, 23]);
	});

	it('dessine un carré de taille normalisée avec ses trois repères', () => {
		const matrix = qrMatrix(
			'otpauth://totp/Conventionist:a%40b.fr?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP&issuer=X'
		);
		const size = matrix.length;
		expect((size - 17) % 4).toBe(0);
		expect(matrix.every((row) => row.length === size)).toBe(true);
		const eye = (y: number, x: number) =>
			[0, 1, 2, 3, 4, 5, 6].map((offset) => Boolean(matrix[y + offset]?.[x + offset]));
		const pattern = [true, false, true, true, true, false, true];
		expect(eye(0, 0)).toEqual(pattern);
		expect(eye(0, size - 7)).toEqual(pattern);
		expect(eye(size - 7, 0)).toEqual(pattern);
	});

	it('refuse un texte trop long plutôt que de dessiner un code faux', () => {
		expect(() => qrMatrix('x'.repeat(5000))).toThrow();
	});
});
