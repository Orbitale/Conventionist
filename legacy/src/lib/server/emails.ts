import { paths } from '#lib/components/public/paths.ts';
import { translator } from '#lib/i18n/index.ts';
import type { MailMessage } from './mailer.ts';

/**
 * E-mail templates, ports of `templates/registration/confirmation_email.html.twig` and
 * `templates/reset_password/email.html.twig` (`<h1>Conventionist</h1>`, `<h2>` subject, then the
 * translated body with `{signedUrl}` and `{expiration}`), in the recipient's locale (en/fr).
 * Unlike legacy (OQ-024), subject and body use the same locale.
 */
export const TOKEN_LIFETIME_MS = 3600 * 1000;

/**
 * Links of the e-mails: the legacy localised routes (docs/COMMANDS.md §9, SPEC D-5): AUTH-008
 * `/verify-email?token=` | `/verification-email?token=`, AUTH-011 `/password/reset/{token}` |
 * `/mot-de-passe/reinitialiser/{token}` (exchanged by the server for a reset session).
 */
export const verifyEmailUrl = (origin: string, locale: string, token: string) =>
	`${origin}${paths.verifyEmail(locale)}?token=${encodeURIComponent(token)}`;
export const resetPasswordUrl = (origin: string, locale: string, token: string) =>
	`${origin}${paths.passwordResetLink(locale, token)}`;

function htmlToText(html: string): string {
	return html
		.replace(/<br\s*\/?>/gi, '\n')
		.replace(/<\/(p|h1|h2)>/gi, '\n\n')
		.replace(/<a [^>]*href="([^"]*)"[^>]*>([^<]*)<\/a>/gi, (_m, href, label) =>
			label === href ? href : `${label} (${href})`
		)
		.replace(/<[^>]+>/g, '')
		.replace(/&amp;/g, '&')
		.replace(/\n{3,}/g, '\n\n')
		.trim();
}

function render(
	to: string,
	locale: string,
	titleKey: string,
	bodyKey: string,
	signedUrl: string
): MailMessage {
	const t = translator(locale);
	const subject = t(titleKey);
	const body = t(bodyKey, {
		signedUrl: signedUrl.replace(/&/g, '&amp;').replace(/"/g, '&quot;'),
		expiration: t('mail.expiration_one_hour')
	});
	const html = `<h1>Conventionist</h1>\n\n<h2>${subject}</h2>\n\n${body}\n`;
	return { to, subject, html, text: htmlToText(html) };
}

/** AUTH-007. */
export function verificationEmail(to: string, locale: string, url: string): MailMessage {
	return render(to, locale, 'registration.email.title', 'registration.email.body', url);
}

/** QUIRKS-1 Q-07: account without password (public forms): confirm the e-mail + choose a password. */
export function setPasswordEmail(to: string, locale: string, url: string): MailMessage {
	return render(
		to,
		locale,
		'registration.set_password_email.title',
		'registration.set_password_email.body',
		url
	);
}

/** AUTH-010. */
export function passwordResetEmail(to: string, locale: string, url: string): MailMessage {
	return render(to, locale, 'password_reset.email.title', 'password_reset.email.body', url);
}
