import { describe, expect, it } from 'vitest';
import {
	passwordResetEmail,
	resetPasswordUrl,
	verificationEmail,
	verifyEmailUrl
} from './emails.ts';

describe('e-mail templates (AUTH-007, AUTH-010)', () => {
	it('renders the verification e-mail in the recipient locale', () => {
		const url = verifyEmailUrl('https://example.com', 'fr', 'abc&d');
		expect(url).toBe('https://example.com/verification-email?token=abc%26d');
		const mail = verificationEmail('jane@example.com', 'fr', url);
		expect(mail.subject).toBe('Bonjour, veuillez confirmer votre adresse e-mail');
		expect(mail.html).toContain('<h1>Conventionist</h1>');
		expect(mail.html).toContain(`href="${url}"`);
		expect(mail.html).toContain('1 heure');
		expect(mail.text).toContain(url);
	});

	it('renders the reset e-mail in English', () => {
		const url = resetPasswordUrl('http://localhost:3000', 'en', 'tok');
		const mail = passwordResetEmail('jane@example.com', 'en', url);
		expect(mail).toMatchObject({
			to: 'jane@example.com',
			subject: 'Hi! Please reset your password'
		});
		expect(mail.text).toContain('http://localhost:3000/password/reset/tok');
		expect(mail.text).toContain('1 hour');
	});
});
