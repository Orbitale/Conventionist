import { describe, expect, it } from 'vitest';
import { Semaphore } from './semaphore.ts';

function deferred() {
	let resolve: () => void = () => {};
	const promise = new Promise<void>((r) => (resolve = r));
	return { promise, resolve };
}

describe('Semaphore', () => {
	it('runs at most `limit` tasks at once, in FIFO order', async () => {
		const semaphore = new Semaphore(2);
		const gates = [deferred(), deferred(), deferred(), deferred()];
		const started: number[] = [];
		const results = gates.map((gate, i) =>
			semaphore.run(async () => {
				started.push(i);
				await gate.promise;
				return i;
			})
		);
		await Promise.resolve();
		expect(started).toEqual([0, 1]);
		expect([semaphore.active, semaphore.waiting]).toEqual([2, 2]);

		gates[1].resolve();
		await results[1];
		await Promise.resolve();
		expect(started).toEqual([0, 1, 2]);

		gates[0].resolve();
		gates[2].resolve();
		gates[3].resolve();
		expect(await Promise.all(results)).toEqual([0, 1, 2, 3]);
		expect([semaphore.active, semaphore.waiting]).toEqual([0, 0]);
	});

	it('releases the slot when a task fails', async () => {
		const semaphore = new Semaphore(1);
		await expect(semaphore.run(() => Promise.reject(new Error('boom')))).rejects.toThrow('boom');
		expect(await semaphore.run(() => Promise.resolve('ok'))).toBe('ok');
		expect(semaphore.active).toBe(0);
	});

	it('refuses a limit below 1', () => {
		expect(() => new Semaphore(0)).toThrow(RangeError);
	});
});
