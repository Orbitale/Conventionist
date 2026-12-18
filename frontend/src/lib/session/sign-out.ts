import { translate } from '#lib/i18n/index.ts';
import { notifySuccess, notifyWarning } from '#lib/ui/feedback.svelte.ts';
import { logout } from './session.svelte.ts';

/** Déconnexion demandée par la personne : n'annonce une session fermée que si le serveur l'a dit. */
export async function signOut(): Promise<void> {
	if (await logout()) notifySuccess(translate('session.loggedOut'));
	else notifyWarning(translate('session.logoutPending.title'));
}
