import { api } from '#lib/api/errors.ts';
import { acceptVolunteer } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
import { translate } from '#lib/i18n/index.ts';
import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
import { volunteerErrors } from './errors.ts';
import type { Person } from './types.ts';

/** Accepte une candidature ; rend vrai si c'est fait. */
export async function acceptPerson(person: Person): Promise<boolean> {
	try {
		await api(acceptVolunteer(person.id, { version: person.version }));
		notifySuccess(translate('volunteers.people.acceptDone', { name: person.name }));
		return true;
	} catch (error) {
		volunteerErrors.notify(error);
		return false;
	}
}
