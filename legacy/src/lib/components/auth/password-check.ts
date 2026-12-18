import { estimateStrength, validatePassword } from '#lib/backend/password-rules.ts';
import { PASSWORD_RULES, type Violation } from '#lib/types.ts';

/** State of each rule of the single password rule (Q-08), for the live checklist. */
export function passwordRuleStates(password: string): { length: boolean; strength: boolean } {
	return {
		length: password.length >= PASSWORD_RULES.min_length,
		strength: password !== '' && estimateStrength(password) >= PASSWORD_RULES.min_strength
	};
}

/**
 * Every violation of a new password at once (Q-08), checked in the browser with the backend's
 * own rules (`#lib/backend/password-rules.ts`, browser-safe), plus the confirmation mismatch.
 * The backend checks them again.
 */
export function passwordViolations(
	password: string,
	options: { repeat?: string; field?: string; repeatField?: string } = {}
): Violation[] {
	const violations: Violation[] = [];
	validatePassword(password, violations, options.field ?? 'password');
	if (options.repeat !== undefined && options.repeat !== password) {
		violations.push({
			field: options.repeatField ?? 'repeat',
			message: 'password_reset.form.mismatch'
		});
	}
	return violations;
}
