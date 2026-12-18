import { describe, expect, it } from 'vitest';
import { PASSWORD_RULES, type Violation } from '#lib/types.ts';
import { estimateStrength, validatePassword } from './password-rules.ts';

const check = (password: string) => {
	const violations: Violation[] = [];
	validatePassword(password, violations);
	return violations;
};

describe('password rule (BR-041, QUIRKS-1 Q-08: one rule everywhere)', () => {
	it('exposes the rule for the UI', () => {
		expect(PASSWORD_RULES).toEqual({ min_length: 12, max_length: 4096, min_strength: 2 });
	});

	it('estimates strength like Symfony PasswordStrengthValidator', () => {
		expect(estimateStrength('')).toBe(0);
		expect(estimateStrength('aaaaaaaaaaaa')).toBe(0);
		expect(estimateStrength('Tr0ub4dor&3xyz!')).toBeGreaterThanOrEqual(2);
	});

	it('blank: only the blank violation', () => {
		expect(check('')).toEqual([{ field: 'password', message: 'validators.password_blank' }]);
	});

	it('reports every broken rule at once', () => {
		expect(check('secret123')).toEqual([
			{ field: 'password', message: 'validators.password_min_length', params: { limit: 12 } },
			{ field: 'password', message: 'validators.password_too_weak' }
		]);
		expect(check('a'.repeat(4097))).toEqual([
			{ field: 'password', message: 'validators.password_max_length', params: { limit: 4096 } },
			{ field: 'password', message: 'validators.password_too_weak' }
		]);
	});

	it('length alone or strength alone', () => {
		expect(check('aaaaaaaaaaaaaaaa')).toEqual([
			{ field: 'password', message: 'validators.password_too_weak' }
		]);
		expect(check('Xy9#kQ2!éàü')).toEqual([
			{ field: 'password', message: 'validators.password_min_length', params: { limit: 12 } }
		]);
		expect(check('Correct-Horse-Battery-9')).toEqual([]);
	});

	it('uses the given field', () => {
		expect(check('')[0].field).toBe('password');
		const violations: Violation[] = [];
		validatePassword('', violations, 'newPassword');
		expect(violations[0].field).toBe('newPassword');
	});
});
