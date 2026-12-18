import { translate } from '#lib/i18n/index.ts';

/** Contrôle d'une période saisie : champs remplis, fin après le début. */
export function periodErrors(startsAt: string, endsAt: string): Record<string, string | undefined> {
	const missing = translate('events.form.dateRequired');
	return {
		startsAt: startsAt === '' ? missing : undefined,
		endsAt:
			endsAt === ''
				? missing
				: startsAt !== '' && Date.parse(endsAt) <= Date.parse(startsAt)
					? translate('events.form.endBeforeStart')
					: undefined
	};
}
