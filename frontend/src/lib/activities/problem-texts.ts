import { translate } from '#lib/i18n/index.ts';

/** Traduit les anomalies trouvées par `activityProblems()`. */
export function problemTexts(
	problems: Record<string, string | undefined>
): Record<string, string | undefined> {
	return Object.fromEntries(
		Object.entries(problems).map(([field, key]) => [
			field,
			key ? translate(`activities.violation.${key}`) : undefined
		])
	);
}
