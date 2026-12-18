import { beforeAll, describe, expect, it } from 'vitest';
import { StaleObjectError, ValidationError, errorFromResponse } from '#lib/api/errors.ts';
import { dictionaries, setupI18n } from '#lib/i18n/index.ts';
import {
	INSTANCE_ERROR_CODES,
	forForm,
	instanceErrorKey,
	instanceErrorText,
	violationKey
} from './errors.ts';

beforeAll(() => setupI18n('fr'));

describe('messages des refus de l’instance', () => {
	it('chaque code connu a un message dans les deux langues', () => {
		const { fr, en } = dictionaries();
		for (const locale of [fr, en]) {
			const errors = (locale.instance as { errors: Record<string, string> }).errors;
			for (const code of INSTANCE_ERROR_CODES) expect(errors[code], code).toBeTruthy();
		}
	});

	it('dernier super-administrateur : message clair plutôt que le conflit générique', () => {
		const error = errorFromResponse(409, { code: 'last_super_admin' });
		expect(instanceErrorKey(error)).toBe('instance.errors.last_super_admin');
		expect(instanceErrorText(error)).toContain('dernier super-administrateur');
	});

	it('un conflit inconnu garde le message générique du socle', () => {
		const error = errorFromResponse(409, { code: 'slot_overlap' });
		expect(instanceErrorKey(error)).toBeUndefined();
		expect(instanceErrorText(error)).toContain('impossible dans l’état actuel');
	});

	it('traduit les violations dont le code est celui d’une contrainte Symfony', () => {
		const error = errorFromResponse(422, {
			violations: [
				{
					propertyPath: 'name',
					code: 'c1051bb4-d103-4f74-8988-acbcafc7fdc3',
					message: 'This value should not be blank.'
				},
				{ propertyPath: 'contactEmail', code: 'email.invalid', message: 'email.invalid' },
				{ propertyPath: 'autre', code: 'inconnu', message: 'Message du serveur' }
			]
		});
		const prepared = forForm(error) as ValidationError;
		expect(prepared).toBeInstanceOf(ValidationError);
		expect(prepared.violations.map((violation) => violation.message)).toEqual([
			'Ce champ est obligatoire.',
			'Cette adresse e-mail n’est pas valide.',
			'Message du serveur'
		]);
		expect(violationKey('inconnu')).toBeUndefined();
	});

	it('un conflit est rendu tel quel au formulaire', () => {
		const stale = errorFromResponse(409, { code: 'stale_object' });
		expect(stale).toBeInstanceOf(StaleObjectError);
		expect(forForm(stale)).toBe(stale);
		const other = errorFromResponse(409, { code: 'own_account' });
		expect(forForm(other)).toBe(other);
	});
});
