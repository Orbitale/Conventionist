import { describe, expect, it } from 'vitest';
import { postValues } from './post-values.ts';
import type { Post } from './types.ts';

describe('formulaire d’un poste (BENO-R4, DEC-26)', () => {
	it('un nouveau poste est interne tant que personne ne choisit de le proposer au public', () => {
		expect(postValues(undefined, 'equipe')).toMatchObject({
			public: false,
			teamId: 'equipe',
			place: 'none'
		});
	});

	it('garde le choix et le lieu d’un poste existant', () => {
		const post = { name: 'Buvette', public: true, freeLocation: 'Cour' } as Post;
		expect(postValues(post, 'autre')).toMatchObject({ public: true, teamId: '', place: 'free' });
		expect(postValues({ ...post, public: false, locationId: 'l1' })).toMatchObject({
			public: false,
			place: 'location'
		});
	});
});
