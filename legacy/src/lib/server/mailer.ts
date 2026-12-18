import nodemailer, { type Transporter } from 'nodemailer';

/**
 * Outgoing e-mails (web target). Configuration (environment variables):
 * - `MAILER_DSN`: `console://` (default: the e-mail is printed on the server console, handy in
 *   development), `null://` (discarded), or any nodemailer transport URL
 *   (`smtp://user:pass@host:587`, `smtps://...`);
 * - `MAILER_SENDER`: sender address (legacy `EMAIL_SENDER`), default `no-reply@conventionist.localhost`.
 * The sender name is always "Conventionist" (legacy mailers).
 *
 * Legacy sent e-mails asynchronously through Messenger; here they are sent inline, and a sending
 * failure is logged without failing the command (the user can ask again).
 */
export interface MailMessage {
	to: string;
	subject: string;
	html: string;
	text: string;
}

type Sink = (message: MailMessage) => void | Promise<void>;

let sink: Sink | null = null;
let transporter: Transporter | null = null;

/**
 * Tests: captures the e-mails instead of sending them. Returns the captured list. `transport`
 * simulates the time the transport takes (the message is captured first).
 */
export function captureMails(transport?: () => Promise<void>): MailMessage[] {
	const mails: MailMessage[] = [];
	sink = async (message) => {
		mails.push(message);
		await transport?.();
	};
	return mails;
}

export function stopCapturingMails(): void {
	sink = null;
}

export function mailSender(): string {
	return `"Conventionist" <${process.env.MAILER_SENDER || 'no-reply@conventionist.localhost'}>`;
}

export async function sendMail(message: MailMessage): Promise<void> {
	if (sink) {
		await sink(message);
		return;
	}
	const dsn = process.env.MAILER_DSN || 'console://';
	if (dsn.startsWith('null:')) {
		return;
	}
	if (dsn.startsWith('console:')) {
		console.info(
			`[mailer] To: ${message.to}\n[mailer] Subject: ${message.subject}\n${message.text}\n`
		);
		return;
	}
	try {
		transporter ??= nodemailer.createTransport(dsn);
		await transporter.sendMail({ from: mailSender(), ...message });
	} catch (error) {
		console.error('[mailer] sending failed', error);
	}
}
