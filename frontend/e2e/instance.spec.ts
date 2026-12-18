import { mkdir, rmdir, stat } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { Page } from '@playwright/test';
import {
	expect,
	expectNoHorizontalScroll,
	REAL_PASSWORD,
	setTheme,
	test,
	type BackendClient,
	type RealAccount
} from './fixtures/index.ts';
import { samplePlanPng } from '../src/lib/venues/testing/png.ts';
import { createEvent } from './fixtures/events.ts';

/**
 * Espace « Instance » (chantier F6, FS §4.2) devant le VRAI backend de test : chaque test crée ses
 * comptes (`loginAs(…, { real: true })`, `accounts.create`), ouvre de vraies sessions et vérifie
 * l'effet des actions par l'API. Deux réponses seulement sont fabriquées, parce que le serveur de
 * test ne peut pas les produire : l'expiration de la ré-authentification (10 minutes) et le
 * « dernier super-administrateur » (les tests parallèles en créent toujours plusieurs).
 */
const INSTANCE = '/fr/manage/instance';
const title = (page: Page) => page.getByTestId('page-title');
const denied = (page: Page) => page.getByTestId('access-denied');

type Member = Record<string, unknown>;
const members = (data: unknown) => (data as { member: Member[] }).member;
const unique = () => Math.random().toString(36).slice(2, 10);

/** Confirme la modale de confirmation ouverte, après avoir vérifié qu'elle nomme l'objet. */
async function confirmDialog(page: Page, mentions: string): Promise<void> {
	const dialog = page.getByRole('dialog').filter({ hasText: mentions });
	await expect(dialog).toBeVisible();
	await dialog.getByRole('button', { name: 'Confirmer' }).click();
	await expect(dialog).toBeHidden();
}

/**
 * Modifie ce qu'annonce `GET /api/instance` (réponse réelle du backend, champs remplacés) : pour
 * les états que le serveur de test ne peut pas prendre (logo présent, mode démonstration).
 */
async function patchInstance(page: Page, changes: Member): Promise<void> {
	await page.route(
		(url) => url.pathname === '/api/instance',
		async (route) => {
			try {
				const response = await route.fetch();
				const body = (await response.json()) as Member;
				await route.fulfill({ response, json: { ...body, ...changes } });
			} catch {
				// Requête encore en vol à la fin du test (sonde réseau) : rien à rendre.
			}
		}
	);
}

/**
 * Les réglages sont uniques pour toute l'instance : les tests qui les modifient (un par
 * navigateur, en parallèle) passent l'un après l'autre.
 */
async function withSettingsLock<T>(action: () => Promise<T>): Promise<T> {
	const lock = join(tmpdir(), `conventionist-e2e-settings-${process.env.API_PORT ?? 'main'}.lock`);
	for (;;) {
		try {
			await mkdir(lock);
			break;
		} catch {
			// Verrou abandonné par un test interrompu : repris après une minute.
			const age = await stat(lock).then(
				(info) => Date.now() - info.mtimeMs,
				() => 0
			);
			if (age > 60_000) await rmdir(lock).catch(() => undefined);
			await new Promise((resolve) => setTimeout(resolve, 200));
		}
	}
	try {
		return await action();
	} finally {
		await rmdir(lock).catch(() => undefined);
	}
}

type Settings = {
	version: number;
	contactEmail: string | null;
	registrationOpen: boolean;
} & Member;
const readSettings = async (client: BackendClient) =>
	(await client.expect(200, 'GET', '/api/instance/settings')) as Settings;

async function writeSettings(client: BackendClient, changes: Member): Promise<void> {
	const current = await readSettings(client);
	const { name, contactEmail, defaultLocale, legalNotice, privacyPolicy } = current;
	await client.expect(200, 'PUT', '/api/instance/settings', {
		name,
		contactEmail,
		defaultLocale,
		legalNotice,
		privacyPolicy,
		registrationOpen: current.registrationOpen,
		serviceWorkerEnabled: current.serviceWorkerEnabled,
		version: current.version,
		...changes
	});
}

test.describe('accès selon le rôle (CPT-09)', () => {
	test.skip(({ isMobile }) => isMobile, 'Rôles vérifiés sur bureau');

	test('le super-administrateur voit le menu et l’accueil de l’instance', async ({
		page,
		loginAs
	}) => {
		await loginAs('superAdmin', { real: true });
		await page.goto(INSTANCE);

		await expect(title(page)).toHaveText('Instance');
		await expect(page.getByTestId('instance-summary')).toContainText('Conventionist');
		for (const route of ['settings', 'users', 'venues', 'events', 'audit']) {
			await expect(page.getByTestId(`menu-/manage/instance/${route}`)).toBeVisible();
		}

		await page.getByTestId('menu-/manage/instance/users').click();
		await expect(page).toHaveURL(/\/fr\/manage\/instance\/users$/);
		await expect(title(page)).toHaveText('Utilisateurs');
	});

	test('un administrateur n’a ni menu ni accès, et l’API refuse', async ({
		page,
		api,
		loginAs
	}) => {
		await loginAs('admin', { real: true });
		for (const path of ['', '/settings', '/users', '/users/invite', '/audit']) {
			await page.goto(INSTANCE + path);
			await expect(denied(page), path).toBeVisible();
			await expect(title(page)).toHaveCount(0);
		}
		// L'organisation lui reste ouverte, sans entrée « Instance ».
		await expect(page.getByTestId('manage-layout')).toBeVisible();
		await expect(page.locator('[data-testid^="menu-/manage/instance"]')).toHaveCount(0);

		const client = api.client();
		for (const path of [
			'/api/instance/users',
			'/api/instance/settings',
			'/api/instance/audit-logs'
		]) {
			expect((await client.call('GET', path)).status, path).toBe(403);
		}
		// Aucune requête d'instance n'est partie de l'interface.
		expect(api.requests.filter((request) => request.path.startsWith('/api/instance/'))).toEqual([]);
	});

	test('un participant voit « accès refusé »', async ({ page, loginAs }) => {
		await loginAs('participant', { real: true });
		await page.goto(`${INSTANCE}/users`);

		await expect(denied(page)).toBeVisible();
		await expect(page.getByTestId('manage-layout')).toHaveCount(0);
	});

	test('un visiteur anonyme est renvoyé à la connexion', async ({ page, api }) => {
		api.useRealBackend();
		await page.goto(`${INSTANCE}/audit`);

		await expect(page).toHaveURL(/\/fr\/account\/login\?returnTo=/);
		expect(new URL(page.url()).searchParams.get('returnTo')).toBe(`${INSTANCE}/audit`);
	});

	test('connexion réelle par le formulaire, second facteur compris', async ({ page, loginAs }) => {
		const sam = await loginAs('superAdmin', {
			real: true,
			personalDevice: true,
			returnTo: `${INSTANCE}/settings`
		});

		await expect(title(page)).toHaveText('Réglages de l’instance');
		await expect(page.getByRole('button', { name: 'Compte' })).toBeVisible();
		expect(sam.email).toContain('@e2e.invalid');
	});
});

test.describe('réglages de l’instance (INST-02)', () => {
	test.skip(({ isMobile }) => isMobile, 'Parcours vérifiés sur bureau');

	test('modifier les réglages : validation, conflit de version, enregistrement', async ({
		page,
		api,
		loginAs
	}) => {
		await loginAs('superAdmin', { real: true });
		const client = api.client();

		await withSettingsLock(async () => {
			const before = await readSettings(client);
			try {
				await page.goto(`${INSTANCE}/settings`);
				const form = page.getByTestId('form');
				const name = form.locator('input[name="name"]');
				const email = form.locator('input[name="contactEmail"]');
				await expect(name).toHaveValue('Conventionist');

				// Validation : le nom est obligatoire, l'adresse doit être complète.
				await name.fill('');
				await email.fill('pas-une-adresse');
				await form.getByTestId('form-submit').click();
				const summary = form.getByTestId('form-error-summary');
				await expect(summary).toBeFocused();
				await expect(summary).toContainText('Saisissez le nom de l’instance.');
				await expect(summary).toContainText('adresse e-mail complète');
				await name.fill('Conventionist');

				// Quelqu'un d'autre enregistre entre-temps : la version lue est périmée (RT-04).
				await writeSettings(client, { contactEmail: 'autre@e2e.invalid' });
				const contact = `contact-${unique()}@e2e.invalid`;
				await email.fill(contact);
				await form.getByTestId('form-submit').click();
				await expect(form.getByTestId('form-stale')).toBeVisible();
				await expect(email).toHaveValue(contact);
				await form.getByRole('button', { name: 'Recharger' }).click();
				await expect(email).toHaveValue('autre@e2e.invalid');
				await expect(form.getByTestId('form-stale')).toHaveCount(0);

				// Fermer la création de comptes : l'interface prévient de la conséquence.
				await email.fill(contact);
				await form.locator('input[name="registrationOpen"]').uncheck({ force: true });
				await expect(page.getByTestId('registration-closed-warning')).toContainText(
					'exigera une invitation'
				);
				// Texte légal : mis en forme sans écrire de HTML ; des balises saisies restent du texte.
				const legal = form.getByTestId('rich-legalNotice');
				await legal.click();
				await page.keyboard.press('ControlOrMeta+a');
				await page.keyboard.press('Delete');
				await page.keyboard.type('Association ');
				await page.keyboard.press('ControlOrMeta+b');
				await page.keyboard.type('e2e');
				await page.keyboard.press('ControlOrMeta+b');
				await page.keyboard.type(' <script>');
				await expect(legal.locator('strong, b')).toHaveText('e2e');
				await expect(legal.locator('script')).toHaveCount(0);

				await form.getByTestId('form-submit').click();
				await expect(page.getByText('Les réglages de l’instance sont enregistrés.')).toBeVisible();
				await expect(form).toHaveAttribute('data-dirty', 'false');

				const saved = await readSettings(client);
				expect(saved.contactEmail).toBe(contact);
				expect(saved.registrationOpen).toBe(false);
				expect(saved.legalNotice).toMatch(/Association\s<(strong|b)>e2e<\/\1>.*&lt;script&gt;/);
				const publicInfo = (await client.expect(200, 'GET', '/api/instance')) as Member;
				expect(publicInfo.registrationOpen).toBe(false);
				expect(publicInfo.contactEmail).toBe(contact);

				// Après rechargement, la page relit ce qui est enregistré.
				await page.reload();
				await expect(page.getByTestId('form').locator('input[name="contactEmail"]')).toHaveValue(
					contact
				);
			} finally {
				await writeSettings(client, {
					name: before.name,
					contactEmail: before.contactEmail,
					registrationOpen: before.registrationOpen,
					legalNotice: before.legalNotice,
					privacyPolicy: before.privacyPolicy
				});
			}
		});
	});

	test('logo : fichier refusé, envoi, puis retrait', async ({ page, loginAs }) => {
		await loginAs('superAdmin', { real: true });
		await withSettingsLock(async () => {
			await page.goto(`${INSTANCE}/settings`);
			const logo = page.getByTestId('settings-logo');
			await expect(logo.getByTestId('logo-none')).toBeVisible();
			await expect(logo.getByTestId('logo-remove')).toHaveCount(0);

			const file = logo.locator('input[type="file"]');
			await file.setInputFiles({
				name: 'faux.png',
				mimeType: 'image/png',
				buffer: Buffer.from('pas une image')
			});
			await expect(page.getByText(/n’est pas accepté|n’est pas une image/)).toBeVisible();

			await file.setInputFiles({
				name: 'logo.png',
				mimeType: 'image/png',
				buffer: Buffer.from(samplePlanPng())
			});
			await expect(page.getByText('Le logo de l’instance est changé.')).toBeVisible();
			await expect(logo.getByRole('img', { name: 'Logo actuel de l’instance' })).toBeVisible();

			await logo.getByTestId('logo-remove').click();
			await confirmDialog(page, 'Retirer le logo de l’instance ?');
			await expect(page.getByText('Le logo de l’instance est retiré.')).toBeVisible();
			await expect(logo.getByTestId('logo-none')).toBeVisible();
		});
	});

	test('démonstration : bandeau, rappel et réglages en lecture seule (DEMO-02, DEMO-03)', async ({
		page,
		loginAs
	}) => {
		await loginAs('superAdmin', { real: true });
		// Le mode démonstration ne s'active que par l'environnement du serveur (DEMO-04) : les deux
		// lectures qui l'annoncent sont modifiées ici.
		await patchInstance(page, {
			demo: true,
			registrationOpen: false,
			logo: '/api/files/logo-de-test',
			demoResetAt: '2027-03-28T02:00:00+00:00'
		});
		await page.route(
			(url) => url.pathname === '/api/instance/settings',
			(route) =>
				route.fulfill({
					contentType: 'application/ld+json',
					json: {
						'@type': 'InstanceSettings',
						name: 'Conventionist démo',
						contactEmail: null,
						defaultLocale: 'fr',
						legalNotice: '<p>Mentions de démonstration</p>',
						privacyPolicy: '',
						registrationOpen: false,
						serviceWorkerEnabled: true,
						readOnly: true,
						version: 3
					}
				})
		);
		await page.goto(`${INSTANCE}/settings`);

		await expect(page.getByTestId('demo-banner')).toBeVisible();
		await expect(page.getByTestId('instance-demo-notice')).toContainText('lecture seule');
		// DEMO-02 : prochaine remise à zéro, à l'heure de l'appareil (Paris, heure d'été : 4 h).
		await expect(page.getByTestId('instance-demo-notice').getByTestId('demo-reset')).toContainText(
			/28 mars 2027.*04:00/
		);
		await expect(page.getByTestId('settings-read-only')).toBeVisible();
		await expect(page.getByTestId('settings-values')).toContainText('Conventionist démo');
		await expect(page.getByText('Mentions de démonstration')).toBeVisible();
		// Aucun contrôle d'écriture : ni formulaire, ni retrait du logo.
		await expect(page.getByTestId('form-submit')).toHaveCount(0);
		await expect(page.getByTestId('logo-remove')).toHaveCount(0);
		await expect(page.getByTestId('logo-upload')).toHaveCount(0);

		await page.goto(INSTANCE);
		await expect(page.getByTestId('instance-summary')).toContainText('fermée');
	});
});

test('supervision : un objet sans gestionnaire actif ressort et se réattribue par invitation (INST-06)', async ({
	page,
	api,
	accounts,
	loginAs,
	a11y
}, info) => {
	test.setTimeout(90_000);
	const [gone, active] = [await accounts.create('admin'), await accounts.create('admin')];
	const orphan = await createEvent(await accounts.session(gone), { published: true });
	const kept = await createEvent(await accounts.session(active), { published: true });
	await loginAs('superAdmin', { real: true });
	await api.client().expect(200, 'POST', `/api/instance/users/${gone.id}/disable`);

	for (const [path, lost, held, managers] of [
		['events', orphan.id, kept.id, `/fr/manage/events/${orphan.id}/settings/managers`],
		['venues', orphan.venue.id, kept.venue.id, `/fr/manage/venues/${orphan.venue.id}/managers`]
	] as const) {
		await page.goto(`${INSTANCE}/${path}`);
		const row = (id: string) => page.locator(`[data-testid="supervised"][data-id="${id}"]`);
		// En fin de suite, la base compte des centaines d'évènements, lus par pages de 100.
		await expect(row(lost)).toContainText('Aucun gestionnaire actif', { timeout: 20_000 });
		await expect(row(held)).toContainText('1 gestionnaire actif');
		await page.getByText('Seulement sans gestionnaire actif').click();
		await expect(page).toHaveURL(/orphans=1/);
		await expect(row(held)).toHaveCount(0);
		await expect(row(lost)).toBeVisible();
		await expectNoHorizontalScroll(page);
		await a11y.check();
		if (process.env.SHOTS_DIR) {
			await setTheme(page, 'g100');
			await page.screenshot({
				path: `${process.env.SHOTS_DIR}/${info.project.name}-supervision-${path}.png`
			});
		}
		await row(lost).getByTestId('supervised-invite').click();
		await expect(page).toHaveURL(new RegExp(`${managers}$`));
		await expect(title(page)).toBeVisible();
	}
});

test.describe('utilisateurs (INST-03 à INST-05)', () => {
	test.skip(({ isMobile }) => isMobile, 'Parcours vérifiés sur bureau');

	test('liste : recherche et filtres dans l’URL, ouverture d’une fiche', async ({
		page,
		accounts,
		loginAs
	}) => {
		const name = `Zoé Recherchée ${unique()}`;
		const zoe = await accounts.create('participant', { displayName: name });
		await loginAs('superAdmin', { real: true });
		await page.goto(`${INSTANCE}/users`);

		const row = page.getByRole('row').filter({ hasText: name });
		await page.getByRole('searchbox').fill(name);
		await expect(page).toHaveURL(/[?&]q=Zo/);
		await expect(row).toBeVisible();
		await expect(page.getByTestId('list-total')).toHaveText('1 résultat');
		await expect(row).toContainText(zoe.email);
		await expect(row).toContainText('Actif');
		await expect(row).toContainText('Aucun');

		// Filtre par rôle : ce compte n'est pas administrateur.
		await page.getByTestId('users-filter-role').selectOption('ROLE_ADMIN');
		await expect(page).toHaveURL(/[?&]role=ROLE_ADMIN/);
		await expect(page.getByTestId('empty-state')).toContainText('Aucun résultat');
		await page.getByTestId('users-filter-role').selectOption('none');
		await expect(row).toBeVisible();
		await page.getByTestId('users-filter-disabled').selectOption('true');
		await expect(page).toHaveURL(/[?&]disabled=true/);
		await expect(page.getByTestId('empty-state')).toBeVisible();

		// L'URL est la source de vérité : elle se recharge et se partage.
		await page.goto(`${INSTANCE}/users?q=${encodeURIComponent(name)}&verified=true&role=none`);
		await expect(row).toBeVisible();
		await expect(page.getByTestId('users-filter-verified')).toHaveValue('true');
		await expect(page.getByTestId('users-filter-role')).toHaveValue('none');

		await page.getByTestId(`user-link-${zoe.id}`).click();
		await expect(page).toHaveURL(new RegExp(`/users/${zoe.id}$`));
		await expect(title(page)).toHaveText(name);
		await expect(page.getByTestId('user-identity')).toContainText(zoe.email);
		await expect(page.getByTestId('user-relations-empty')).toBeVisible();
	});

	test('liste : pagination dans l’URL', async ({ page, accounts, loginAs }) => {
		const tag = `Pagination ${unique()}`;
		for (const index of [1, 2, 3]) {
			await accounts.create('participant', { displayName: `${tag} ${index}` });
		}
		await loginAs('superAdmin', { real: true });
		await page.goto(`${INSTANCE}/users?q=${encodeURIComponent(tag)}&perPage=2`);

		await expect(page.getByTestId('list-total')).toHaveText('3 résultats');
		await expect(page.getByRole('row').filter({ hasText: tag })).toHaveCount(2);
		await page.getByRole('button', { name: 'Page suivante' }).click();
		await expect(page).toHaveURL(/[?&]page=2/);
		await expect(page.getByRole('row').filter({ hasText: tag })).toHaveCount(1);
		await page.goBack();
		await expect(page.getByRole('row').filter({ hasText: tag })).toHaveCount(2);
	});

	test('inviter une personne (INST-04)', async ({ page, api, loginAs }) => {
		const sam = await loginAs('superAdmin', { real: true });
		await page.goto(`${INSTANCE}/users`);
		await page.getByTestId('users-invite').click();
		await expect(title(page)).toHaveText('Inviter une personne');

		const form = page.getByTestId('form');
		await form.getByTestId('form-submit').click();
		const summary = form.getByTestId('form-error-summary');
		await expect(summary).toContainText('Saisissez l’adresse e-mail de la personne.');
		await expect(summary).toContainText('Saisissez le nom de la personne.');

		// Refus du serveur traduit et rattaché au champ : un nom ne contient pas d'adresse web.
		const email = `invitee-${unique()}@e2e.invalid`;
		await form.locator('input[name="email"]').fill(email);
		await form.locator('input[name="displayName"]').fill('Voir https://exemple.invalid/page');
		await form.getByTestId('form-submit').click();
		await expect(summary).toContainText('Un nom ne peut pas contenir d’adresse de site web.');

		await form.locator('input[name="displayName"]').fill('Inès Invitée');
		// Jamais super-administrateur : seuls « aucun » et « administrateur » sont proposés.
		await expect(form.locator('select[name="role"] option')).toHaveText([
			'Aucun rôle global',
			'Administrateur'
		]);
		await form.locator('select[name="role"]').selectOption('admin');
		await form.getByTestId('form-submit').click();

		const sent = page.getByTestId('invite-sent');
		await expect(sent).toContainText(email);
		await expect(sent).toContainText('déjà un compte');
		await expect(form.locator('input[name="email"]')).toHaveValue('');

		// L'invitation est journalisée ; aucun compte n'existe avant l'acceptation (SEC-22).
		const client = api.client();
		const logged = members(
			await client.expect(
				200,
				'GET',
				`/api/instance/audit-logs?action=account.invited&actor=${sam.id}`
			)
		);
		expect(logged).toHaveLength(1);
		expect(logged[0]?.data).toEqual({ role: 'admin' });
		const found = (await client.expect(
			200,
			'GET',
			`/api/instance/users?q=${encodeURIComponent(email)}`
		)) as { totalItems: number };
		expect(found.totalItems).toBe(0);
	});

	test('donner puis retirer un rôle, avec ré-authentification (ROL-05, SEC-24)', async ({
		page,
		api,
		accounts,
		loginAs
	}) => {
		const paule = await accounts.create('participant', { displayName: `Paule ${unique()}` });
		const sam = await loginAs('superAdmin', { real: true });
		const client = api.client();
		const roles = async () =>
			((await client.expect(200, 'GET', `/api/instance/users/${paule.id}`)) as { roles: string[] })
				.roles;

		// La connexion vaut ré-authentification pendant 10 minutes : son expiration est simulée UNE
		// fois ; la confirmation du mot de passe et du code, elle, est réelle.
		let expired = false;
		await page.route(
			(url) => url.pathname.endsWith(`/users/${paule.id}/grant-role`),
			(route) => {
				if (expired) return route.fallback();
				expired = true;
				return route.fulfill({
					status: 403,
					contentType: 'application/problem+json',
					json: { status: 403, title: 'Forbidden', code: 'reauthentication_required' }
				});
			}
		);

		await page.goto(`${INSTANCE}/users/${paule.id}`);
		await expect(page.getByTestId('role-state-ROLE_ADMIN')).toHaveText('Non attribué');
		// Super-administrateur impossible sans second facteur : expliqué, sans bouton.
		await expect(page.getByTestId('super-admin-blocked')).toContainText(
			'vérification en deux étapes'
		);
		await expect(page.getByTestId('role-grant-ROLE_SUPER_ADMIN')).toHaveCount(0);

		await page.getByTestId('role-grant-ROLE_ADMIN').click();
		await confirmDialog(page, paule.displayName);

		const modal = page.getByTestId('reauth-modal');
		await expect(modal.getByRole('dialog')).toBeVisible();
		await modal.locator('#reauth-password').fill('mauvais mot de passe');
		await modal.locator('#reauth-totp').fill('000000');
		await modal.getByRole('button', { name: 'Confirmer' }).click();
		await expect(modal).toContainText('refusé');
		expect(await roles()).toEqual([]);

		await modal.locator('#reauth-password').fill(REAL_PASSWORD);
		await modal.locator('#reauth-totp').fill(await sam.totp());
		await modal.getByRole('button', { name: 'Confirmer' }).click();

		await expect(
			page.getByText(`${paule.displayName} a maintenant le rôle Administrateur.`)
		).toBeVisible();
		await expect(page.getByTestId('role-state-ROLE_ADMIN')).toHaveText('Attribué');
		expect(await roles()).toEqual(['ROLE_ADMIN']);

		await page.getByTestId('role-revoke-ROLE_ADMIN').click();
		await confirmDialog(page, paule.displayName);
		await expect(
			page.getByText(`${paule.displayName} n’a plus le rôle Administrateur.`)
		).toBeVisible();
		await expect(page.getByTestId('role-state-ROLE_ADMIN')).toHaveText('Non attribué');
		expect(await roles()).toEqual([]);
	});

	test('dernier super-administrateur et propre compte : refus expliqués', async ({
		page,
		accounts,
		loginAs
	}) => {
		const other = await accounts.create('superAdmin', { displayName: `Sacha ${unique()}` });
		const sam = await loginAs('superAdmin', { real: true });

		// Sur son propre compte : aucune action proposée (CPT-09).
		await page.goto(`${INSTANCE}/users/${sam.id}`);
		await expect(page.getByTestId('user-self')).toContainText('votre compte');
		await expect(
			page.locator('[data-testid^="role-grant-"], [data-testid^="role-revoke-"]')
		).toHaveCount(0);
		await expect(page.getByTestId('user-disable')).toHaveCount(0);

		// Le serveur de test compte toujours plusieurs super-administrateurs : le refus 409 du
		// dernier est fabriqué, son affichage est vérifié.
		await page.route(
			(url) => /\/users\/[^/]+\/(revoke-role|disable)$/.test(url.pathname),
			(route) =>
				route.fulfill({
					status: 409,
					contentType: 'application/problem+json',
					json: { status: 409, title: 'Conflict', code: 'last_super_admin' }
				})
		);
		await page.goto(`${INSTANCE}/users/${other.id}`);
		await expect(page.getByTestId('role-state-ROLE_SUPER_ADMIN')).toHaveText('Attribué');
		await page.getByTestId('role-revoke-ROLE_SUPER_ADMIN').click();
		await confirmDialog(page, other.displayName);
		await expect(
			page.getByText(/dernier super-administrateur actif.*Donnez d’abord ce rôle/)
		).toBeVisible();
		await expect(page.getByTestId('role-state-ROLE_SUPER_ADMIN')).toHaveText('Attribué');

		await page.getByTestId('user-disable').click();
		await confirmDialog(page, other.displayName);
		await expect(page.getByTestId('user-status')).toHaveAttribute('data-status', 'active');
	});

	test('fermer les sessions, désactiver, réactiver, forcer une réinitialisation (ROL-07)', async ({
		page,
		accounts,
		loginAs
	}) => {
		const leo = await accounts.create('participant', { displayName: `Léo ${unique()}` });
		const leoSession = await accounts.session(leo);
		await loginAs('superAdmin', { real: true });
		await page.goto(`${INSTANCE}/users/${leo.id}`);

		// Fermer les sessions : la session ouverte de Léo ne vaut plus rien.
		await expect(page.getByTestId('user-sessions')).toHaveText('1');
		await page.getByTestId('user-revoke-sessions').click();
		await confirmDialog(page, leo.displayName);
		await expect(
			page.getByText(`Toutes les sessions de ${leo.displayName} sont fermées.`)
		).toBeVisible();
		await expect(page.getByTestId('user-sessions')).toHaveText('0');
		expect((await leoSession.call('GET', '/api/me')).status).toBe(401);

		// Désactiver : annuler ne change rien ; confirmer empêche toute connexion.
		await page.getByTestId('user-disable').click();
		const dialog = page.getByRole('dialog');
		await expect(dialog).toContainText(leo.displayName);
		await page.keyboard.press('Escape');
		await expect(dialog).toBeHidden();
		await expect(page.getByTestId('user-status')).toHaveAttribute('data-status', 'active');

		await page.getByTestId('user-disable').click();
		await confirmDialog(page, leo.displayName);
		await expect(page.getByText(`Le compte de ${leo.displayName} est désactivé.`)).toBeVisible();
		await expect(page.getByTestId('user-status')).toHaveText('Désactivé');
		await expect(page.getByTestId('user-force-reset')).toHaveCount(0);
		const refused = await (await accounts.session(leo).catch((error: Error) => error)).toString();
		expect(refused).toContain('account_disabled');

		// Réactiver : la connexion fonctionne de nouveau.
		await page.getByTestId('user-enable').click();
		await expect(page.getByText(`Le compte de ${leo.displayName} est réactivé.`)).toBeVisible();
		await expect(page.getByTestId('user-status')).toHaveText('Actif');
		expect((await (await accounts.session(leo)).call('GET', '/api/me')).status).toBe(200);

		// Forcer la réinitialisation : l'ancien mot de passe ne sert plus.
		await page.getByTestId('user-force-reset').click();
		await confirmDialog(page, leo.displayName);
		await expect(
			page.getByText(`Le mot de passe de ${leo.displayName} est invalidé`)
		).toBeVisible();
		const after = await (await accounts.session(leo).catch((error: Error) => error)).toString();
		expect(after).toContain('invalid_credentials');
	});
});

test.describe('journal d’audit (INST-07, SEC-12)', () => {
	test.skip(({ isMobile }) => isMobile, 'Parcours vérifiés sur bureau');

	test('consultation : filtres par action, auteur et période, pagination', async ({
		page,
		api,
		accounts,
		loginAs
	}) => {
		const lea = await accounts.create('participant', { displayName: `Léa ${unique()}` });
		const sam = await loginAs('superAdmin', { real: true });
		const client = api.client();
		await client.expect(200, 'POST', `/api/instance/users/${lea.id}/disable`);
		await client.expect(200, 'POST', `/api/instance/users/${lea.id}/enable`);

		// Depuis la fiche de Sam : ses actions seulement.
		await page.goto(`${INSTANCE}/users/${sam.id}`);
		await page.getByRole('link', { name: 'Voir ses actions dans le journal' }).click();
		await expect(page).toHaveURL(new RegExp(`/audit\\?actor=${sam.id}$`));
		await expect(title(page)).toHaveText('Journal d’audit');
		const actions = page.getByTestId('audit-action');
		await expect(actions.first()).toHaveText('Compte réactivé');
		await expect(actions.nth(1)).toHaveText('Compte désactivé');
		await expect(page.getByTestId('audit-actor-filter')).toContainText(sam.displayName);
		// La ligne nomme l'objet (lien vers la fiche) et l'adresse cliente (annexe B).
		const firstRow = page.getByRole('row').nth(1);
		await expect(firstRow.locator(`a[href$="/users/${lea.id}"]`)).toBeVisible();
		await expect(firstRow).toContainText('127.0.0.1');

		// Famille d'actions : les connexions de Sam.
		await page.getByTestId('audit-filter-action').selectOption('auth.');
		await expect(page).toHaveURL(/[?&]action=auth\./);
		await expect(actions.first()).toHaveText('Connexion');
		for (const action of await actions.evaluateAll((nodes) =>
			nodes.map((node) => node.getAttribute('data-action'))
		)) {
			expect(action).toMatch(/^auth\./);
		}

		// Période : rien demain, tout aujourd'hui (bornes comprises).
		const day = (offset: number) => {
			const date = new Date(Date.now() + offset * 86_400_000);
			const pad = (value: number) => String(value).padStart(2, '0');
			return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
		};
		await page.getByTestId('audit-filter-from').fill(day(1));
		await page.getByTestId('audit-filter-from').blur();
		await expect(page).toHaveURL(new RegExp(`[?&]from=${day(1)}`));
		await expect(page.getByTestId('empty-state')).toContainText('Aucun résultat');
		await page.getByRole('button', { name: 'Réinitialiser les filtres' }).click();
		await expect(page).not.toHaveURL(/from=/);

		// Sans filtre d'auteur : cliquer un auteur filtre sur lui ; le filtre se retire.
		await page.goto(`${INSTANCE}/audit?from=${day(0)}&to=${day(0)}&action=account.disabled`);
		await expect(actions.first()).toHaveText('Compte désactivé');
		await page.getByTestId('audit-actor').first().click();
		await expect(page).toHaveURL(/[?&]actor=/);
		await page.getByTestId('audit-actor-clear').click();
		await expect(page).not.toHaveURL(/actor=/);

		// Pagination dans l'URL, la plus récente d'abord.
		await page.goto(`${INSTANCE}/audit?actor=${sam.id}&perPage=2`);
		await expect(actions).toHaveCount(2);
		await page.getByRole('button', { name: 'Page suivante' }).click();
		await expect(page).toHaveURL(/[?&]page=2/);
		await expect(actions.first()).not.toHaveText('Compte réactivé');
	});
});

test.describe('hors ligne (HL-04)', () => {
	test.skip(
		({ browserName, isMobile }) => browserName === 'webkit' || isMobile,
		'Hors ligne vérifié sur Chromium et Firefox'
	);

	test('les écritures de l’instance sont désactivées et expliquées', async ({
		page,
		api,
		network,
		accounts,
		loginAs
	}) => {
		const lou = await accounts.create('participant', { displayName: `Lou ${unique()}` });
		await loginAs('superAdmin', { real: true });

		await page.goto(`${INSTANCE}/settings`);
		await expect(page.getByTestId('form').locator('input[name="name"]')).toHaveValue(
			'Conventionist'
		);
		await network.goOffline();
		await expect(page.getByTestId('offline-banner')).toBeVisible();
		const submit = page.getByTestId('form-submit');
		await expect(submit).toBeDisabled();
		await expect(submit).toHaveAttribute('aria-describedby', 'offline-write-hint');
		await expect(page.getByTestId('form-offline-help')).toBeVisible();

		await network.goOnline();
		await expect(submit).toBeEnabled();
		await page.goto(`${INSTANCE}/users/${lou.id}`);
		await expect(page.getByTestId('user-disable')).toBeEnabled();
		await network.goOffline();
		for (const testid of [
			'role-grant-ROLE_ADMIN',
			'user-force-reset',
			'user-revoke-sessions',
			'user-disable'
		]) {
			const control = page.getByTestId(testid);
			await expect(control, testid).toBeDisabled();
			await expect(control, testid).toHaveAttribute('aria-describedby', 'offline-write-hint');
		}
		expect(api.offlineWrites()).toEqual([]);
	});
});

test.describe('accessibilité (axe, thèmes clair et sombre)', () => {
	test.skip(({ isMobile }) => isMobile, 'Axe vérifié sur bureau');

	test('accueil, réglages et invitation', async ({ page, a11y, loginAs }) => {
		await loginAs('superAdmin', { real: true });

		await page.goto(INSTANCE);
		await expect(page.getByTestId('instance-summary')).toBeVisible();
		await a11y.check();

		await page.goto(`${INSTANCE}/settings`);
		const form = page.getByTestId('form');
		await expect(form.locator('input[name="name"]')).toHaveValue('Conventionist');
		await form.locator('input[name="name"]').fill('');
		await form.locator('input[name="registrationOpen"]').uncheck({ force: true });
		await form.getByTestId('form-submit').click();
		await expect(form.getByTestId('form-error-summary')).toBeVisible();
		await a11y.check();
		// Rien n'a été enregistré : la page se quitte sans confirmation après remise à l'état lu.
		await page.reload();

		await page.goto(`${INSTANCE}/users/invite`);
		await page.getByTestId('form-submit').click();
		await expect(page.getByTestId('form-error-summary')).toBeVisible();
		await a11y.check();
	});

	test('utilisateurs, fiche de compte et journal', async ({ page, a11y, accounts, loginAs }) => {
		const ana = await accounts.create('admin', { displayName: `Ana ${unique()}` });
		const sam = await loginAs('superAdmin', { real: true });

		await page.goto(`${INSTANCE}/users?q=${encodeURIComponent(ana.displayName)}`);
		await expect(page.getByTestId(`user-link-${ana.id}`)).toBeVisible();
		await a11y.check();

		await page.goto(`${INSTANCE}/users/${ana.id}`);
		await expect(page.getByTestId('user-disable')).toBeVisible();
		await a11y.check();

		await page.goto(`${INSTANCE}/audit?actor=${sam.id}`);
		await expect(page.getByTestId('audit-action').first()).toBeVisible();
		await a11y.check();
	});
});

test.describe('téléphone (P-7)', () => {
	test.skip(({ isMobile }) => !isMobile, 'Projets téléphone seulement');

	test('aucune page d’instance ne défile horizontalement', async ({ page, accounts, loginAs }) => {
		const account: RealAccount = await accounts.create('admin', {
			displayName: `Maximilienne de la Très-Longue-Dénomination ${unique()}`
		});
		const sam = await loginAs('superAdmin', { real: true });

		await page.goto(INSTANCE);
		await expect(page.getByTestId('instance-summary')).toBeVisible();
		await expectNoHorizontalScroll(page);

		await page.goto(`${INSTANCE}/settings`);
		await expect(page.getByTestId('form').locator('input[name="name"]')).toHaveValue(
			'Conventionist'
		);
		await expectNoHorizontalScroll(page);

		// Recherche : avec d'autres suites, le compte peut être au-delà de la première page.
		await page.goto(`${INSTANCE}/users?q=${encodeURIComponent(account.displayName)}`);
		await expect(page.getByTestId(`user-link-${account.id}`)).toBeVisible();
		await expectNoHorizontalScroll(page);

		await page.goto(`${INSTANCE}/users/invite`);
		await expect(page.getByTestId('form-submit')).toBeVisible();
		await expectNoHorizontalScroll(page);

		await page.goto(`${INSTANCE}/users/${account.id}`);
		await expect(page.getByTestId('user-disable')).toBeVisible();
		await expectNoHorizontalScroll(page);

		await page.goto(`${INSTANCE}/audit?actor=${sam.id}`);
		await expect(page.getByTestId('audit-action').first()).toBeVisible();
		await expectNoHorizontalScroll(page);
	});
});
