/** Alertes du tableau de bord (FS EVT-10) : où aller pour les traiter. Fonction pure. */
import type { EventAlertJsonld } from '#lib/api/generated/model/index.ts';

const PAGES: Record<string, string> = {
	shift: '/volunteers/shifts/',
	session: '/schedule/sessions/'
};

/** Un lien par créneau bénévole ou séance en cause ; `base` : `/manage/events/{id}`. */
export function alertLinks(
	alert: Pick<EventAlertJsonld, 'subjects'>,
	base: string
): Array<{ to: string; label: string }> {
	return alert.subjects.flatMap(({ type, id, label }) => {
		const path = PAGES[type];
		return path ? [{ to: `${base}${path}${id}`, label }] : [];
	});
}
