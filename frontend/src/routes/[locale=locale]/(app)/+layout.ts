import { error } from '@sveltejs/kit';
import { isTauri } from '#lib/instances/platform.ts';

/** Écrans propres à l'application : le site web d'une instance ne les a pas (FS MOB-02). */
export const load = () => {
	if (!isTauri()) error(404, 'Not Found');
};
