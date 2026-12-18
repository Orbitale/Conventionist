/** Règles du mot de passe vérifiables sur l'appareil (SEC-04) ; la solidité est jugée par le serveur. */
import { LIMITS } from '#lib/ui/form/limits.ts';

export const PASSWORD_MIN = 12;
export const PASSWORD_MAX = LIMITS.password;

/** Clé du message sous `account`, ou `undefined` si le mot de passe peut être envoyé. */
export function passwordProblem(password: string): string | undefined {
	if (password === '') return 'violation.passwordRequired';
	const length = [...password].length;
	if (length < PASSWORD_MIN) return 'violation.passwordShort';
	if (length > PASSWORD_MAX) return 'violation.passwordLong';
	return undefined;
}

export const isEmail = (value: string): boolean => /^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(value.trim());
