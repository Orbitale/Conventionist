import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
	network,
	onNetworkChange,
	PROBE_INTERVAL_MS,
	reportNetworkFailure,
	reportNetworkSuccess,
	resetNetworkForTests,
	startNetworkMonitor
} from './network.svelte.ts';

beforeEach(() => {
	vi.useFakeTimers();
	resetNetworkForTests();
});

afterEach(() => {
	resetNetworkForTests();
	vi.useRealTimers();
});

describe('état réseau (définition observable de FS §4.13)', () => {
	it('une requête sans réponse passe hors ligne ; une réponse HTTP ramène en ligne', () => {
		const changes: boolean[] = [];
		onNetworkChange((online) => changes.push(online));

		reportNetworkFailure();
		reportNetworkFailure();
		expect(network.online).toBe(false);

		reportNetworkSuccess();
		expect(network.online).toBe(true);
		expect(changes).toEqual([false, true]);
	});

	it('chaque retour en ligne incrémente le compteur qui réémet les lectures', () => {
		expect(network.epoch).toBe(0);
		reportNetworkFailure();
		reportNetworkSuccess();
		reportNetworkFailure();
		reportNetworkSuccess();
		expect(network.epoch).toBe(2);
	});

	it('suit les évènements online / offline du navigateur', () => {
		const target = new EventTarget();
		const stop = startNetworkMonitor(async () => false, target);

		target.dispatchEvent(new Event('offline'));
		expect(network.online).toBe(false);
		target.dispatchEvent(new Event('online'));
		expect(network.online).toBe(true);

		stop();
		target.dispatchEvent(new Event('offline'));
		expect(network.online).toBe(true);
	});

	it('sonde toutes les 30 s tant que hors ligne, et s’arrête au retour', async () => {
		let reachable = false;
		const probe = vi.fn(async () => reachable);
		const stop = startNetworkMonitor(probe, new EventTarget());

		await vi.advanceTimersByTimeAsync(PROBE_INTERVAL_MS * 2);
		expect(probe).not.toHaveBeenCalled();

		reportNetworkFailure();
		await vi.advanceTimersByTimeAsync(PROBE_INTERVAL_MS - 1);
		expect(probe).not.toHaveBeenCalled();
		await vi.advanceTimersByTimeAsync(1);
		expect(probe).toHaveBeenCalledTimes(1);
		expect(network.online).toBe(false);

		reachable = true;
		await vi.advanceTimersByTimeAsync(PROBE_INTERVAL_MS);
		expect(probe).toHaveBeenCalledTimes(2);
		expect(network.online).toBe(true);

		await vi.advanceTimersByTimeAsync(PROBE_INTERVAL_MS * 3);
		expect(probe).toHaveBeenCalledTimes(2);
		stop();
	});

	it('une sonde qui échoue laisse hors ligne', async () => {
		const stop = startNetworkMonitor(async () => {
			throw new Error('injoignable');
		}, new EventTarget());
		reportNetworkFailure();

		await vi.advanceTimersByTimeAsync(PROBE_INTERVAL_MS);

		expect(network.online).toBe(false);
		stop();
	});
});
