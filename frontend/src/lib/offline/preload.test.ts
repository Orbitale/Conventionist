import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { reportNetworkFailure, resetNetworkForTests } from './network.svelte.ts';
import {
	preload,
	registerPreloadList,
	resetPreloadForTests,
	runPreload,
	runPreloadCalls
} from './preload.svelte.ts';

beforeEach(() => {
	resetNetworkForTests();
	resetPreloadForTests();
});
afterEach(() => resetNetworkForTests());

const call = (operationId: string, log: string[], value: unknown = { data: { ok: true } }) => ({
	operationId,
	run: async () => {
		log.push(operationId);
		return value;
	}
});

describe('préchargement (FS HL-05)', () => {
	it("n'émet que les lectures de la liste fermée d'operationId", async () => {
		const log: string[] = [];
		const report = await runPreloadCalls({ operations: ['getEvent', 'listSessions'] }, () => [
			call('getEvent', log),
			call('listUsers', log),
			call('listSessions', log)
		]);

		expect(log.sort()).toEqual(['getEvent', 'listSessions']);
		expect(report).toMatchObject({ requests: 2, skipped: 1, failed: 0 });
	});

	it('plafonne le nombre de requêtes', async () => {
		const log: string[] = [];
		const calls = Array.from({ length: 50 }, () => call('listSessions', log));

		const report = await runPreloadCalls({ operations: ['listSessions'] }, () => calls, {
			maxRequests: 12
		});

		expect(log).toHaveLength(12);
		expect(report).toMatchObject({ requests: 12, skipped: 38 });
	});

	it('plafonne le volume, images comprises', async () => {
		const log: string[] = [];
		const image = { data: new Blob([new Uint8Array(600)]) };
		const calls = Array.from({ length: 20 }, () => call('getMapImage', log, image));

		const report = await runPreloadCalls({ operations: ['getMapImage'] }, () => calls, {
			maxBytes: 2000
		});

		// 4 lectures en parallèle au plus : le plafond est franchi d'au plus une vague.
		expect(report.bytes).toBeGreaterThanOrEqual(2000);
		expect(log.length).toBeLessThanOrEqual(8);
		expect(report.skipped).toBe(20 - log.length);
	});

	it("s'arrête dès que l'appareil passe hors ligne, sans lever", async () => {
		const log: string[] = [];
		const calls = [
			{
				operationId: 'getEvent',
				run: async () => {
					log.push('getEvent');
					reportNetworkFailure();
					throw new Error('réseau');
				}
			},
			...Array.from({ length: 10 }, () => call('getEvent', log))
		];

		const report = await runPreloadCalls({ operations: ['getEvent'] }, () => calls);

		expect(report.failed).toBeGreaterThanOrEqual(1);
		expect(log.length).toBeLessThan(11);
	});

	it('une liste peut lire d’abord pour planifier, et signale sa fin', async () => {
		const log: string[] = [];
		registerPreloadList<{ slug: string }>({
			id: 'test-event',
			audience: 'visitor',
			operations: ['getEvent', 'listSessions'],
			plan: async ({ slug }, fetchNow) => {
				const event = await fetchNow({
					operationId: 'getEvent',
					run: async () => {
						log.push(`getEvent:${slug}`);
						return { days: ['2027-03-27', '2027-03-28'] };
					}
				});
				return event.days.map((day) => call('listSessions', log, { data: day }));
			}
		});

		expect(preload.status).toBe('idle');
		const report = await runPreload('test-event', { slug: 'salon' });

		expect(log).toEqual(['getEvent:salon', 'listSessions', 'listSessions']);
		expect(report.requests).toBe(3);
		expect(preload.status).toBe('done');
	});

	it('une liste inconnue ne fait rien', async () => {
		expect(await runPreload('inconnue', undefined)).toMatchObject({ requests: 0 });
	});
});
