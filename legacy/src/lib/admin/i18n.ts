import en from '#translations/en.json';
import fr from '#translations/fr.json';

/** A flat `key → message` dictionary, as SvelteAdmin's `localeDictionaries` expects. */
export type FlatDictionary = Record<string, string>;

/**
 * Flattens the nested Conventionist messages (`{ admin: { venue: { list_title } } }`) into
 * `admin.venue.list_title` keys. SvelteAdmin translates every label it receives (crud labels,
 * field labels, menu entries) with svelte-i18n: the cruds of `dashboard.ts` pass Conventionist
 * keys, registered here for both locales (docs/SVELTEADMIN.md §2.8).
 */
export function flattenMessages(messages: Record<string, unknown>, prefix = ''): FlatDictionary {
	const flat: FlatDictionary = {};
	for (const [key, value] of Object.entries(messages)) {
		const path = prefix ? `${prefix}.${key}` : key;
		if (typeof value === 'string') {
			flat[path] = value;
		} else if (value && typeof value === 'object') {
			Object.assign(flat, flattenMessages(value as Record<string, unknown>, path));
		}
	}
	return flat;
}

/** Conventionist dictionaries for SvelteAdmin (`DashboardDefinition.localeDictionaries`). */
export const ADMIN_DICTIONARIES: Record<string, FlatDictionary> = {
	en: flattenMessages(en),
	fr: flattenMessages(fr)
};
