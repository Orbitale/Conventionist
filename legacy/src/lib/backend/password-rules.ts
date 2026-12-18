import { PASSWORD_RULES, type Violation } from '#lib/types.ts';

/**
 * The single password rule (BR-041 as changed by QUIRKS-1 Q-08, PO decision), used by
 * `register`, `reset_password`, `verify_email` (set-password mode) and `create_user`, and by the
 * UI to show the rule up front (`PASSWORD_RULES` in `#lib/types.ts`). Browser-safe (no Node API):
 * the forms may run it live. `NotCompromisedPassword` (HaveIBeenPwned) is not ported: no network
 * calls from the server. The "repeated" check is done by the form (UI).
 */
export const MAX_PASSWORD_LENGTH = PASSWORD_RULES.max_length;

/** Port of Symfony `PasswordStrengthValidator::estimateStrength()` (0 very weak .. 4 very strong). */
export function estimateStrength(password: string): number {
	const bytes = new TextEncoder().encode(password);
	if (!bytes.length) {
		return 0;
	}
	const counts = new Map<number, number>();
	for (const byte of bytes) {
		counts.set(byte, (counts.get(byte) ?? 0) + 1);
	}
	const chars = counts.size;
	let control = 0;
	let digit = 0;
	let upper = 0;
	let lower = 0;
	let symbol = 0;
	let other = 0;
	for (const chr of counts.keys()) {
		if (chr < 32 || chr === 127) control = 33;
		else if (chr >= 48 && chr <= 57) digit = 10;
		else if (chr >= 65 && chr <= 90) upper = 26;
		else if (chr >= 97 && chr <= 122) lower = 26;
		else if (chr >= 128) other = 128;
		else symbol = 33;
	}
	const pool = lower + upper + digit + symbol + control + other;
	const entropy = chars * Math.log2(pool) + (bytes.length - chars) * Math.log2(chars);
	if (entropy >= 120) return 4;
	if (entropy >= 100) return 3;
	if (entropy >= 80) return 2;
	if (entropy >= 60) return 1;
	return 0;
}

/**
 * Appends the violations of `password` on `field`, ALL at once (Q-08), in this order:
 * - `""` → only `validators.password_blank`;
 * - shorter than `PASSWORD_RULES.min_length` UTF-16 code units → `validators.password_min_length`
 *   `{limit: 12}`;
 * - longer than `PASSWORD_RULES.max_length` → `validators.password_max_length` `{limit: 4096}`;
 * - `estimateStrength() < PASSWORD_RULES.min_strength` → `validators.password_too_weak`.
 */
export function validatePassword(
	password: string,
	violations: Violation[],
	field = 'password'
): void {
	if (password === '') {
		violations.push({ field, message: 'validators.password_blank' });
		return;
	}
	if (password.length < PASSWORD_RULES.min_length) {
		violations.push({
			field,
			message: 'validators.password_min_length',
			params: { limit: PASSWORD_RULES.min_length }
		});
	}
	if (password.length > PASSWORD_RULES.max_length) {
		violations.push({
			field,
			message: 'validators.password_max_length',
			params: { limit: PASSWORD_RULES.max_length }
		});
	}
	if (estimateStrength(password) < PASSWORD_RULES.min_strength) {
		violations.push({ field, message: 'validators.password_too_weak' });
	}
}
