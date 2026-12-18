/**
 * Appels de la page vitrine vers l'API SIMULÉE du socle (`/api/_kit/…`, voir
 * `src/lib/api/simulation.ts`). Écrits à la main parce que ces opérations n'existent pas dans le
 * contrat : une vraie page appelle TOUJOURS le client généré (`#lib/api/generated/…`).
 */
import { http, type HttpResponse } from '#lib/api/http.ts';
import type { KitItem } from '#lib/api/simulation.ts';
import type { HydraCollection } from '../list/hydra.ts';

const JSON_HEADERS = { 'Content-Type': 'application/json' };

function query(params: Record<string, string | number>): string {
	const search = new URLSearchParams(
		Object.entries(params).map(([name, value]) => [name, String(value)])
	).toString();
	return search === '' ? '' : `?${search}`;
}

export type KitInput = { name: string; kind: string; capacity: number | null; version: number };

export const listKitItems = (params: Record<string, string | number>) =>
	http<HttpResponse<HydraCollection<KitItem>>>(`/api/_kit/items${query(params)}`, {
		method: 'GET'
	});

export const getKitItem = (id: string) =>
	http<HttpResponse<KitItem>>(`/api/_kit/items/${id}`, { method: 'GET' });

export const createKitItem = (input: KitInput) =>
	http<HttpResponse<KitItem>>('/api/_kit/items', {
		method: 'POST',
		headers: JSON_HEADERS,
		body: JSON.stringify(input)
	});

export const updateKitItem = (id: string, input: KitInput) =>
	http<HttpResponse<KitItem>>(`/api/_kit/items/${id}`, {
		method: 'PUT',
		headers: JSON_HEADERS,
		body: JSON.stringify(input)
	});

export const deleteKitItem = (id: string) =>
	http<HttpResponse<undefined>>(`/api/_kit/items/${id}`, { method: 'DELETE' });

/** Simule la modification du même objet par une autre personne (version incrémentée). */
export const touchKitItem = (id: string) =>
	http<HttpResponse<KitItem>>(`/api/_kit/items/${id}/touch`, {
		method: 'POST',
		headers: JSON_HEADERS
	});

export const getKitContacts = () =>
	http<HttpResponse<HydraCollection<{ name: string; email: string }>>>('/api/_kit/contacts', {
		method: 'GET'
	});

export const getKitRichText = () =>
	http<HttpResponse<{ html: string }>>('/api/_kit/rich-text', { method: 'GET' });

export const kitSensitiveAction = () =>
	http<HttpResponse<{ done: boolean }>>('/api/_kit/sensitive-action', {
		method: 'POST',
		headers: JSON_HEADERS
	});
