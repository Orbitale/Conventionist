/**
 * Messages des refus d'un domaine : un conflit 409 a sa traduction sous `<domaine>.conflict.<code>`,
 * une violation 422 sous `<domaine>.violation.<code>` ; à défaut, les messages de l'évènement puis
 * ceux du socle. Les personnes et créneaux en cause sont nommés (BENO-07 : « chacun expliqué »).
 */
import { ConflictError, StaleObjectError, ValidationError } from '#lib/api/errors.ts';
import { violationText } from '#lib/events/errors.ts';
import { translate, translateOr } from '#lib/i18n/index.ts';
import { errorText, notify } from '#lib/ui/feedback.svelte.ts';

const toKey = (code: string) => code.replaceAll('.', '_');
const isStable = (text: string) => /^[a-z_]+(\.[a-z_]+)*$/.test(text);

type Clash = { volunteerName: string; postName: string; startsAt: string; endsAt: string };

/** Affectations en cause d'un `assignment_overlap` ou d'un `confirmation_required`. */
export function clashesOf(error: unknown): Clash[] {
	if (!(error instanceof ConflictError)) return [];
	const list = error.problem.conflicts ?? error.problem.assignments;
	if (!Array.isArray(list)) return [];
	return list.filter(
		(item): item is Clash =>
			typeof item === 'object' && item !== null && 'postName' in item && 'startsAt' in item
	);
}

/** Ce qui bloque une suppression (RT-03). */
export function blockersOf(error: unknown): { labels: string[]; hidden: number } {
	if (!(error instanceof ConflictError)) return { labels: [], hidden: 0 };
	const { blockers, hiddenCount } = error.problem;
	return {
		labels: (Array.isArray(blockers) ? blockers : [])
			.map((item) => (item as { label?: unknown }).label)
			.filter((label): label is string => typeof label === 'string'),
		hidden: typeof hiddenCount === 'number' ? hiddenCount : 0
	};
}

/** Heure telle qu'écrite par l'API : elle porte déjà le décalage de l'évènement. */
const clock = (iso: string) => iso.slice(11, 16);

export function domainErrors(domain: string) {
	const violation = (code: string, message: string): string | undefined => {
		for (const candidate of [message, code]) {
			if (!isStable(candidate)) continue;
			const text = translateOr(`${domain}.violation.${toKey(candidate)}`, '');
			if (text !== '') return text;
		}
		return violationText(code, message);
	};

	const text = (error: unknown): string => {
		const fallback = errorText(error);
		if (error instanceof ValidationError) {
			const known = error.violations.map((item) => violation(item.code, item.message));
			return known.filter(Boolean).join(' ') || fallback;
		}
		if (!(error instanceof ConflictError) || error instanceof StaleObjectError) return fallback;
		const values: Record<string, string | number> = {};
		for (const [key, value] of Object.entries(error.problem)) {
			if (typeof value === 'number' || typeof value === 'string') values[key] = value;
		}
		const { labels, hidden } = blockersOf(error);
		return [
			translateOr(`${domain}.conflict.${error.code}`, fallback, values),
			clashesOf(error)
				.map((clash) =>
					[clash.volunteerName, `${clash.postName} ${clock(clash.startsAt)}–${clock(clash.endsAt)}`]
						.filter(Boolean)
						.join(' : ')
				)
				.join(' ; '),
			labels.join(' ; '),
			hidden > 0 ? translate('volunteers.blocked.more', { count: hidden }) : ''
		]
			.filter(Boolean)
			.join(' ');
	};

	/** Prépare une erreur pour `createForm` : violations traduites, conflit en erreur générale. */
	const forForm = (error: unknown): unknown => {
		if (error instanceof ValidationError) {
			const violations = error.violations.map((item) => {
				const message = violation(item.code, item.message);
				return message ? { ...item, code: '', message } : item;
			});
			return new ValidationError(error.status, { ...error.problem, violations });
		}
		if (error instanceof ConflictError && !(error instanceof StaleObjectError)) {
			return new ValidationError(422, {
				violations: [{ propertyPath: '', code: '', message: text(error) }]
			});
		}
		return error;
	};

	return {
		violation,
		text,
		notify: (error: unknown) => notify('error', text(error)),
		/** Exécute l'envoi d'un formulaire et prépare ses erreurs. */
		async submitting<T>(send: () => Promise<T>): Promise<T> {
			try {
				return await send();
			} catch (error) {
				throw forForm(error);
			}
		}
	};
}

export const volunteerErrors = domainErrors('volunteers');

export const conflictCode = (error: unknown): string | undefined =>
	error instanceof ConflictError ? error.code : undefined;
