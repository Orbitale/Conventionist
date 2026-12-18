import { beforeEach, describe, expect, it } from 'vitest';
import {
	ANONYMOUS,
	cacheSize,
	clearCache,
	deleteEntry,
	enforceCap,
	expireEntries,
	listEntries,
	MAX_AGE_MS,
	MAX_ENTRY_BYTES,
	purgeAccountPartitions,
	purgePartition,
	readEntry,
	writeEntry,
	type CachePartition
} from './cache.ts';

const INSTANCE = 'https://asso.test';
const anonymous: CachePartition = { instance: INSTANCE, account: ANONYMOUS };
const alice: CachePartition = { instance: INSTANCE, account: 'alice' };
const bob: CachePartition = { instance: INSTANCE, account: 'bob' };
const aliceElsewhere: CachePartition = { instance: 'https://autre.test', account: 'alice' };

const jsonBody = (value: unknown) => ({
	contentType: 'application/ld+json',
	body: JSON.stringify(value)
});

beforeEach(async () => {
	await clearCache();
});

describe('cache hors ligne IndexedDB (FS HL-01, HL-02, HL-07 ; SEC-15)', () => {
	it('range une lecture horodatée et la rend à l’identique', async () => {
		const now = Date.UTC(2027, 2, 27, 10, 0, 0);
		await writeEntry(anonymous, '/api/public/events?b=2&a=1', jsonBody({ member: [1, 2] }), now);

		const cached = await readEntry(anonymous, '/api/public/events?a=1&b=2', now + 1000);

		expect(cached).toEqual({
			storedAt: now,
			contentType: 'application/ld+json',
			body: '{"member":[1,2]}'
		});
	});

	it('une nouvelle réponse remplace l’entrée et son horodatage', async () => {
		await writeEntry(anonymous, '/api/instance', jsonBody({ v: 1 }), 1000);
		await writeEntry(anonymous, '/api/instance', jsonBody({ v: 2 }), 2000);

		expect(await readEntry(anonymous, '/api/instance', 2000)).toMatchObject({
			storedAt: 2000,
			body: '{"v":2}'
		});
		expect(await listEntries()).toHaveLength(1);
	});

	it('cloisonne par instance et par compte', async () => {
		const url = '/api/me/registrations';
		await writeEntry(alice, url, jsonBody({ owner: 'alice' }));
		await writeEntry(bob, url, jsonBody({ owner: 'bob' }));
		await writeEntry(aliceElsewhere, url, jsonBody({ owner: 'alice ailleurs' }));

		expect((await readEntry(alice, url))?.body).toBe('{"owner":"alice"}');
		expect((await readEntry(bob, url))?.body).toBe('{"owner":"bob"}');
		expect((await readEntry(aliceElsewhere, url))?.body).toBe('{"owner":"alice ailleurs"}');
		expect(await readEntry(anonymous, url)).toBeUndefined();
	});

	it('range les binaires dans la table binaire et les rend en Blob', async () => {
		const bytes = new Uint8Array([137, 80, 78, 71, 1, 2, 3]);
		await writeEntry(anonymous, '/api/public/maps/1/image', {
			contentType: 'image/png',
			body: new Blob([bytes], { type: 'image/png' })
		});

		const cached = await readEntry(anonymous, '/api/public/maps/1/image');
		expect(cached?.body).toBeInstanceOf(Blob);
		const blob = cached?.body as Blob;
		expect(blob.type).toBe('image/png');
		expect(new Uint8Array(await blob.arrayBuffer())).toEqual(bytes);

		const [entry] = await listEntries();
		expect(entry).toMatchObject({ kind: 'binary', size: 7, contentType: 'image/png' });
	});

	it('supprime une entrée (réponse 401, 403, 404 ou 410 sur la même URL)', async () => {
		await writeEntry(alice, '/api/events/1', jsonBody({ id: 1 }));
		await writeEntry(alice, '/api/events/2', jsonBody({ id: 2 }));

		await deleteEntry(alice, '/api/events/1');

		expect(await readEntry(alice, '/api/events/1')).toBeUndefined();
		expect(await readEntry(alice, '/api/events/2')).toBeDefined();
	});

	it('purge les partitions de compte et conserve la partition anonyme', async () => {
		await writeEntry(anonymous, '/api/instance', jsonBody({}));
		await writeEntry(alice, '/api/me', jsonBody({}));
		await writeEntry(alice, '/api/_kit/image', { contentType: 'image/png', body: new Blob(['x']) });
		await writeEntry(bob, '/api/me', jsonBody({}));

		const removed = await purgeAccountPartitions();

		expect(removed).toBe(3);
		expect((await listEntries()).map((entry) => entry.account)).toEqual([ANONYMOUS]);
	});

	it('purge une seule partition', async () => {
		await writeEntry(alice, '/api/me', jsonBody({}));
		await writeEntry(bob, '/api/me', jsonBody({}));

		await purgePartition(alice);

		expect((await listEntries()).map((entry) => entry.account)).toEqual(['bob']);
	});

	it('expire les entrées non rafraîchies depuis plus de 7 jours', async () => {
		const now = Date.UTC(2027, 2, 27);
		await writeEntry(anonymous, '/api/vieux', jsonBody({}), now - MAX_AGE_MS - 1);
		await writeEntry(anonymous, '/api/limite', jsonBody({}), now - MAX_AGE_MS);
		await writeEntry(anonymous, '/api/recent', jsonBody({}), now - 1000);

		// Même avant le ménage, une entrée expirée n'est plus servie.
		expect(await readEntry(anonymous, '/api/vieux', now)).toBeUndefined();

		expect(await expireEntries(now)).toBe(1);
		expect((await listEntries()).map((entry) => entry.url).sort()).toEqual([
			'/api/limite',
			'/api/recent'
		]);
	});

	it('applique le plafond en supprimant les entrées les plus anciennes', async () => {
		const chunk = 'x'.repeat(1000);
		for (let index = 0; index < 5; index += 1) {
			await writeEntry(anonymous, `/api/item/${index}`, jsonBody(chunk), 1000 + index);
		}
		const before = await cacheSize();

		const removed = await enforceCap(before - 1);

		expect(removed).toBe(1);
		expect((await listEntries()).map((entry) => entry.url).sort()).toEqual([
			'/api/item/1',
			'/api/item/2',
			'/api/item/3',
			'/api/item/4'
		]);
	});

	it("refuse une réponse plus grosse que le plafond par entrée, et retire l'ancienne", async () => {
		await writeEntry(anonymous, '/api/gros', jsonBody('petit'));

		const written = await writeEntry(anonymous, '/api/gros', {
			contentType: 'application/octet-stream',
			body: new Blob([new Uint8Array(MAX_ENTRY_BYTES + 1)])
		});

		expect(written).toBe(false);
		expect(await readEntry(anonymous, '/api/gros')).toBeUndefined();
	});
});
