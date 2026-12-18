import { ACTIVITY_TYPES } from '#lib/site/schedule.ts';
import { translate } from '#lib/i18n/index.ts';

export type ActivityType = (typeof ACTIVITY_TYPES)[number];

/** Types d'activité (FS PROP-02), dans l'ordre du contrat. */
export const activityTypeOptions = (): Array<{ value: ActivityType; label: string }> =>
	ACTIVITY_TYPES.map((type) => ({ value: type, label: translate(`site.types.${type}`) }));
