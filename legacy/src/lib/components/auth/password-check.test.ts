import { describe, expect, it } from 'vitest';
import { passwordRuleStates, passwordViolations } from './password-check.ts';

describe('password checks (Q-08)', () => {
	it('reports every broken rule at once, with the mismatch', () => {
		expect(passwordViolations('abc', { repeat: 'abd' }).map((v) => [v.field, v.message])).toEqual([
			['password', 'validators.password_min_length'],
			['password', 'validators.password_too_weak'],
			['repeat', 'password_reset.form.mismatch']
		]);
		expect(passwordViolations('', { field: 'newPassword' })).toEqual([
			{ field: 'newPassword', message: 'validators.password_blank' }
		]);
		expect(
			passwordViolations('correct horse battery staple 42!', {
				repeat: 'correct horse battery staple 42!'
			})
		).toEqual([]);
	});

	it('tells which rules are met', () => {
		expect(passwordRuleStates('')).toEqual({ length: false, strength: false });
		expect(passwordRuleStates('aaaaaaaaaaaa')).toEqual({ length: true, strength: false });
		expect(passwordRuleStates('correct horse battery staple 42!')).toEqual({
			length: true,
			strength: true
		});
	});
});
