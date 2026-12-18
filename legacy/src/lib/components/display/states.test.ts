import { describe, expect, it } from 'vitest';
import { EMPTY_SLOT_COLOR, STATE_STYLES } from './states.ts';

// Port of tests/Enum/ScheduleActivityStateTest.php (BR-015). The legacy CSS classes were Bootstrap
// `bg-*` suffixes (`secondary`, `warning text-white`, `danger`, `success`); the rewrite uses the
// Bootstrap 5.3 `text-bg-*` helpers (readable contrast), same colour family.
describe('STATE_STYLES (BR-015, LEGACY ScheduleActivityStateTest)', () => {
	it.each([
		['created', '#343a40', 'text-bg-secondary'],
		['pending_review', '#ffc107', 'text-bg-warning'],
		['rejected', '#dc3545', 'text-bg-danger'],
		['accepted', '#198754', 'text-bg-success']
	] as const)('%s is %s with the %s badge', (state, color, badge) => {
		expect(STATE_STYLES[state].color).toBe(color);
		expect(STATE_STYLES[state].badge).toBe(badge);
	});

	it('paints empty slots in black (BR-045)', () => {
		expect(EMPTY_SLOT_COLOR).toBe('#000000');
	});
});
