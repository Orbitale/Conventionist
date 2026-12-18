import { translate } from '#lib/i18n/index.ts';

/** Contrôle du besoin saisi : entiers positifs, maximum au moins égal au minimum. */
export function needErrors({
	minVolunteers,
	maxVolunteers
}: {
	minVolunteers: number | null;
	maxVolunteers: number | null;
}): Record<string, string | undefined> {
	const invalid = (value: number | null) =>
		value !== null && (!Number.isInteger(value) || value < 0 || value > 10_000);
	return {
		minVolunteers:
			minVolunteers === null || invalid(minVolunteers)
				? translate('volunteers.violation.count_invalid')
				: undefined,
		maxVolunteers: invalid(maxVolunteers)
			? translate('volunteers.violation.count_invalid')
			: maxVolunteers !== null && minVolunteers !== null && maxVolunteers < minVolunteers
				? translate('volunteers.violation.capacity_invalid')
				: undefined
	};
}
