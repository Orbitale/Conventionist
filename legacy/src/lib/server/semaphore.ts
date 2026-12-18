/**
 * Minimal counting semaphore: at most `limit` tasks of `run` execute at the same time, the others
 * wait in FIFO order.
 */
export class Semaphore {
	#active = 0;
	readonly #queue: (() => void)[] = [];

	constructor(readonly limit: number) {
		if (!Number.isInteger(limit) || limit < 1) {
			throw new RangeError(`Semaphore limit must be a positive integer, got ${limit}`);
		}
	}

	/** Tasks running now. */
	get active(): number {
		return this.#active;
	}

	/** Tasks waiting for a slot. */
	get waiting(): number {
		return this.#queue.length;
	}

	async run<T>(task: () => Promise<T>): Promise<T> {
		if (this.#active >= this.limit) {
			await new Promise<void>((resolve) => this.#queue.push(resolve));
		} else {
			this.#active++;
		}
		try {
			return await task();
		} finally {
			const next = this.#queue.shift();
			if (next) {
				// The slot passes directly to the next task (`#active` unchanged).
				next();
			} else {
				this.#active--;
			}
		}
	}
}
