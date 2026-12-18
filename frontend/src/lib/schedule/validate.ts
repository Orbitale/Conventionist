import { periodErrors } from '#lib/events/dates.ts';
import { translate } from '#lib/i18n/index.ts';
import type { SlotValues } from './slots.ts';

export function slotErrors(values: Pick<SlotValues, 'locationId' | 'startsAt' | 'endsAt'>) {
	return {
		locationId: values.locationId === '' ? translate('schedule.form.locationRequired') : undefined,
		...periodErrors(values.startsAt, values.endsAt)
	};
}
