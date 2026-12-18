/** Fuseaux proposés à la création et au déplacement ; la valeur courante reste toujours présente. */
export function timeZoneOptions(current: string): Array<{ value: string; label: string }> {
	const zones = new Set(Intl.supportedValuesOf('timeZone'));
	if (current) zones.add(current);
	return [...zones]
		.sort((a, b) => a.localeCompare(b))
		.map((zone) => ({ value: zone, label: zone.replaceAll('_', ' ') }));
}
