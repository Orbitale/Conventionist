/**
 * Images publiques (affiche, plans) avec repli hors ligne pour un visiteur SANS compte (HL-05).
 *
 * La politique de cache du socle ne garde pas `/api/files/{id}` pour les visiteurs : le même chemin
 * sert aussi des fichiers privés. Ici, l'identifiant vient toujours d'une réponse publique
 * (`/api/public/…`) : l'image est rangée dans la partition publique, et retirée si l'API la refuse.
 */
import { api, ApiError, OfflineError } from '#lib/api/errors.ts';
import { getFile } from '#lib/api/generated/endpoints/common/common.ts';
import { ANONYMOUS, deleteEntry, readEntry, writeEntry } from '#lib/offline/cache.ts';
import { cacheInstance } from '#lib/offline/policy.ts';

export async function loadPublicImage(id: string): Promise<Blob> {
	const path = `/api/files/${encodeURIComponent(id)}`;
	const partition = () => ({ instance: cacheInstance(), account: ANONYMOUS });
	try {
		const body = await api(getFile(id));
		if (!(body instanceof Blob)) throw new Error('Image attendue.');
		await writeEntry(partition(), path, {
			contentType: body.type || 'application/octet-stream',
			body
		});
		return body;
	} catch (error) {
		if (error instanceof OfflineError) {
			const cached = await readEntry(partition(), path);
			if (cached?.body instanceof Blob) return cached.body;
		} else if (error instanceof ApiError && [401, 403, 404, 410].includes(error.status)) {
			await deleteEntry(partition(), path);
		}
		throw error;
	}
}
