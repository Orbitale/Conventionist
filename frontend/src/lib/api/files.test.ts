import { afterEach, describe, expect, it } from 'vitest';
import { safeFilename, saveFile, setFileSaver } from './files.ts';

afterEach(() => setFileSaver(undefined));

describe('enregistrement de fichier', () => {
	it('neutralise les noms de fichier dangereux', () => {
		expect(safeFilename('../../etc/passwd')).toBe('-..-etc-passwd');
		expect(safeFilename('badges\u202Egnp.exe')).toBe('badgesgnp.exe');
		expect(safeFilename('  ')).toBe('conventionist');
		expect(safeFilename('a'.repeat(300))).toHaveLength(120);
		expect(safeFilename('Badges STAFF 2027.pdf')).toBe('Badges STAFF 2027.pdf');
	});

	it("passe par le service d'enregistrement injecté (point d'extension Tauri)", async () => {
		const saved: Array<{ size: number; name: string }> = [];
		setFileSaver(async (blob, name) => {
			saved.push({ size: blob.size, name });
		});

		await saveFile(new Blob(['abc']), 'plan/étage:1.png');

		expect(saved).toEqual([{ size: 3, name: 'plan-étage-1.png' }]);
	});
});
