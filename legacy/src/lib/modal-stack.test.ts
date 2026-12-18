// @vitest-environment jsdom
import { afterEach, describe, expect, it } from 'vitest';
import { openModalCount, pushModal } from './modal-stack.ts';

const open: (() => void)[] = [];

function push() {
	const registration = pushModal({
		element: document.createElement('div'),
		onEscape: () => {},
		returnFocus: null
	});
	open.push(registration.release);
	return registration;
}

describe('modal stack levels (N-08)', () => {
	afterEach(() => {
		open.splice(0).forEach((release) => release());
	});

	it('stacks a new modal above the topmost one after a lower modal closed', () => {
		const lower = push();
		const upper = push();
		expect([lower.level, upper.level]).toEqual([0, 1]);

		lower.release();
		const next = push();
		expect(next.level).toBeGreaterThan(upper.level);
		expect(openModalCount()).toBe(2);
	});

	it('starts again at level 0 once every modal is closed', () => {
		push();
		push();
		open.splice(0).forEach((release) => release());
		expect(openModalCount()).toBe(0);
		expect(push().level).toBe(0);
	});
});
