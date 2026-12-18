import type { Page } from '@playwright/test';
import {
	Convention,
	linkFromMail,
	testAddress,
	at
} from '../src/lib/account/testing/convention.ts';
import {
	accountCacheEntries,
	expect as baseExpect,
	expectNoHorizontalScroll,
	REAL_PASSWORD,
	test,
	waitForServiceWorker,
	type BackendClient,
	type RealAccount
} from './fixtures/index.ts';
import { nextTotpCode } from './fixtures/totp.ts';

/**
 * « Mon espace » (chantier F2) devant le VRAI backend : comptes, évènements, inscriptions et
 * candidatures sont créés par l'API, les e-mails relevés dans Mailpit aux seules adresses `f2-…`.
 */
// Chaque test crée ses comptes et son évènement sur le vrai serveur, à côté d'autres suites.
test.describe.configure({ timeout: 90_000 });
const expect = baseExpect.configure({ timeout: 15_000 });

const title = (page: Page) => page.getByTestId('page-title');
const toasts = (page: Page) => page.getByTestId('notifications');
const field = (page: Page, name: string) => page.locator(`[name="${name}"]`);

/** Confirme la fenêtre ouverte, après avoir vérifié ce qu'elle annonce. */
async function confirmDialog(page: Page, mention: string, action: string): Promise<void> {
	const dialog = page.getByRole('dialog').filter({ hasText: mention });
	await expect(dialog).toBeVisible();
	await dialog.getByRole('button', { name: action, exact: true }).click();
	await expect(dialog).toBeHidden();
}

/**
 * La connexion vaut ré-authentification pendant 10 minutes : son expiration est simulée UNE fois
 * pour l'opération donnée ; la confirmation du mot de passe, elle, est réelle.
 */
async function expireReauthentication(page: Page, path: string): Promise<void> {
	await page.route(
		(url) => url.pathname === path,
		(route) =>
			route.fulfill({
				status: 403,
				contentType: 'application/problem+json',
				json: { status: 403, title: 'Forbidden', code: 'reauthentication_required' }
			}),
		{ times: 1 }
	);
}

async function reauthenticate(page: Page): Promise<void> {
	const modal = page.getByTestId('reauth-modal');
	await expect(modal).toBeVisible();
	await modal.locator('#reauth-password').fill(REAL_PASSWORD);
	await modal.getByRole('button', { name: 'Confirmer', exact: true }).click();
	await expect(modal).toBeHidden();
}

async function logIn(
	page: Page,
	account: Pick<RealAccount, 'email' | 'password'>,
	options: { personalDevice?: boolean; totp?: string } = {}
): Promise<void> {
	if (!page.url().includes('/account/login')) await page.goto('/fr/account/login');
	await field(page, 'email').fill(account.email);
	await field(page, 'password').fill(account.password);
	if (options.personalDevice) await field(page, 'personalDevice').check({ force: true });
	await page.getByTestId('form-submit').click();
	if (options.totp) {
		await field(page, 'totp').fill(options.totp);
		await page.getByTestId('form-submit').click();
	}
}

type Accounts = {
	create(role: 'admin'): Promise<RealAccount>;
	session(account: RealAccount): Promise<BackendClient>;
};
const newConvention = async (accounts: Accounts) =>
	Convention.create(await accounts.session(await accounts.create('admin')));

test.describe('compte', () => {
	test('inscription, vérification par e-mail, connexion', async ({ page, api }) => {
		api.useRealBackend();
		const email = testAddress();
		await page.goto('/fr/account/login');
		await page.getByRole('link', { name: 'Créer un compte' }).click();
		await expect(title(page)).toHaveText('Créer un compte');

		await field(page, 'displayName').fill('Camille Test');
		await field(page, 'email').fill(email);
		await field(page, 'password').fill('trop court');
		await page.getByTestId('form-submit').click();
		await expect(page.getByText('12 caractères au moins').first()).toBeVisible();

		await field(page, 'password').fill(REAL_PASSWORD);
		await page.getByTestId('form-submit').click();
		await expect(page.getByTestId('register-sent')).toContainText(email);

		// Pas de connexion avant la vérification.
		await logIn(page, { email, password: REAL_PASSWORD });
		await expect(page.getByTestId('login-failed')).toBeVisible();

		const link = await linkFromMail(email, 'verify-email');
		await page.goto(link);
		// Le mot de passe de l'inscription est demandé ; une erreur n'use pas le lien.
		await field(page, 'password').fill('Pas-Le-Bon-Du-Tout-12');
		await page.getByTestId('form-submit').click();
		await expect(page.getByText('le lien reste valable').first()).toBeVisible();
		await field(page, 'password').fill(REAL_PASSWORD);
		await page.getByTestId('form-submit').click();
		await expect(page.getByTestId('link-done')).toBeVisible();
		expect(page.url()).not.toContain('token');

		await page.goto('/fr/account/login');
		await logIn(page, { email, password: REAL_PASSWORD });
		await expect(title(page)).toHaveText('Bonjour Camille Test');
		await expect(page.getByTestId('home-start')).toBeVisible();

		// Le lien ne sert qu'une fois.
		await page.goto(link);
		await field(page, 'password').fill(REAL_PASSWORD);
		await page.getByTestId('form-submit').click();
		await expect(page.getByTestId('link-failure')).toBeVisible();
	});

	test('mot de passe oublié', async ({ page, api, accounts }) => {
		const account = await accounts.create('participant');
		api.useRealBackend();
		await page.goto('/fr/account/login');
		await page.getByRole('link', { name: 'Mot de passe oublié ?' }).click();
		await expect(title(page)).toHaveText('Mot de passe oublié');
		await field(page, 'email').fill(account.email);
		await page.getByTestId('form-submit').click();
		await expect(page.getByTestId('email-sent')).toContainText('un message vient de partir');

		await page.goto(await linkFromMail(account.email, 'reset-password'));
		const password = `${REAL_PASSWORD} bis`;
		await field(page, 'password').fill(password);
		await page.getByTestId('form-submit').click();
		await expect(page.getByTestId('link-done')).toBeVisible();
		await page.goto('/fr/account/login');
		await logIn(page, { email: account.email, password });
		await expect(title(page)).toHaveText(`Bonjour ${account.displayName}`);
	});

	test('profil, langue et changement d’adresse', async ({ page, loginAs }) => {
		await loginAs('participant', { real: true });
		await page.goto('/fr/account/settings');
		const email = page.getByTestId('email-panel');
		const address = testAddress();
		await expireReauthentication(page, '/api/me/change-email');
		await email.locator('[name="email"]').fill(address);
		await email.getByRole('button', { name: 'Changer d’adresse' }).click();
		await reauthenticate(page);
		await expect(page.getByTestId('email-change-sent')).toContainText(address);

		const profile = page.getByTestId('profile-panel');
		await profile.locator('[name="displayName"]').fill('Paule Nouvelle');
		await profile.locator('[name="locale"]').selectOption('en');
		await profile.getByTestId('form-submit').click();
		await expect(page).toHaveURL(/\/en\/account\/settings/);
		await expect(title(page)).toHaveText('My account');
		await expect(profile.locator('[name="displayName"]')).toHaveValue('Paule Nouvelle');

		await page.goto(await linkFromMail(address, 'email-change'));
		await page.getByTestId('link-submit').click();
		await expect(page.getByTestId('link-done')).toBeVisible();
	});

	test('second facteur : activer, se connecter avec, désactiver', async ({
		page,
		api,
		accounts
	}) => {
		const account = await accounts.create('participant');
		api.useRealBackend();
		await page.goto('/fr/account/login?returnTo=%2Ffr%2Faccount%2Fsettings');
		await logIn(page, account);
		await expect(title(page)).toHaveText('Mon compte');
		await page.getByTestId('totp-setup').click();

		const panel = page.getByTestId('totp-panel');
		await expect(panel.getByRole('img', { name: /QR code/ })).toBeVisible();
		const secret = (await page.getByTestId('totp-secret').innerText()).replace(/\s/g, '');
		await panel.locator('[name="code"]').fill('000000');
		await panel.getByTestId('form-submit').click();
		await expect(panel.getByText('Ce code n’est pas le bon').first()).toBeVisible();
		await panel.locator('[name="code"]').fill(await nextTotpCode(secret));
		await panel.getByTestId('form-submit').click();
		await expect(page.getByTestId('recovery-codes').locator('code')).not.toHaveCount(0);
		await expect(page.getByTestId('totp-state')).toHaveText('Activée');
		const recovery = await page.getByTestId('recovery-codes').locator('code').first().innerText();
		await page.getByTestId('codes-kept').click();
		await expect(page.getByTestId('recovery-codes')).toHaveCount(0);

		await page.getByTestId('logout').click();
		await page.goto('/fr/account/login?returnTo=%2Ffr%2Faccount%2Fsettings');
		await logIn(page, account, { totp: recovery });
		await expect(title(page)).toHaveText('Mon compte');
		await page.getByTestId('totp-disable').click();
		await confirmDialog(page, 'Désactiver la double vérification', 'Désactiver');
		await expect(page.getByTestId('totp-state')).toHaveText('Désactivée');
	});

	test('déconnecter un appareil', async ({ page, loginAs, accounts }) => {
		const account = await loginAs('participant', { real: true });
		const other = await accounts.session(account);
		await page.goto('/fr/account/settings');
		const devices = page.getByTestId('auth-session');
		await expect(devices).toHaveCount(2);
		await expect(devices.first()).toContainText('Cet appareil');
		await expect(devices.first().getByTestId('revoke-session')).toHaveCount(0);
		await devices.nth(1).getByTestId('revoke-session').click();
		await expect(devices).toHaveCount(1);
		await other.expect(401, 'GET', '/api/me/registrations');
	});

	test('télécharger ses données', async ({ page, loginAs }) => {
		const account = await loginAs('participant', { real: true });
		await page.goto('/fr/account/settings');
		await expireReauthentication(page, '/api/me/data-export');
		await page.getByTestId('export-data').click();
		const download = page.waitForEvent('download');
		await reauthenticate(page);
		const file = await download;
		expect(file.suggestedFilename()).toMatch(/^mes-donnees-\d{4}-\d{2}-\d{2}\.json$/);
		const stream = await file.createReadStream();
		let content = '';
		for await (const chunk of stream) content += String(chunk);
		expect(content).toContain(account.email);
	});

	test('suppression bloquée, expliquée, puis réussie', async ({ page, api, loginAs, accounts }) => {
		const account = await loginAs('participant', { real: true });
		const convention = await newConvention(accounts);
		const { sessionId } = await convention.hosted(api.client(), 'Partie unique', [
			convention.days[2],
			'14:00',
			'16:00'
		]);
		await page.goto('/fr/account/settings');
		await expireReauthentication(page, '/api/me/delete');
		await page.getByTestId('delete-account').click();
		await confirmDialog(page, 'définitivement', 'Supprimer mon compte');
		await reauthenticate(page);
		const blocked = page.getByTestId('delete-blocked');
		await expect(blocked).toContainText('Partie unique');
		await expect(blocked.locator('[data-code="sole_host_of_upcoming_session"]')).toHaveCount(1);

		// L'organisation annule la séance : le blocage est levé.
		const session = (await convention.admin.expect(200, 'GET', `/api/sessions/${sessionId}`)) as {
			version: number;
		};
		await convention.admin.expect(200, 'POST', `/api/sessions/${sessionId}/cancel`, {
			version: session.version,
			reason: null
		});
		await page.getByTestId('delete-account').click();
		await confirmDialog(page, 'définitivement', 'Supprimer mon compte');
		await expect(page).toHaveURL(/\/fr\/?$/);
		await page.goto('/fr/account/login');
		await logIn(page, account);
		await expect(page.getByTestId('login-failed')).toBeVisible();
	});
});

test.describe('invitations', () => {
	test('accepter et refuser depuis mon espace', async ({ page, loginAs, accounts }) => {
		const account = await loginAs('participant', { real: true });
		const admin = await accounts.create('admin');
		const client = await accounts.session(admin);
		await client.reauthenticate(admin);
		const first = await Convention.create(client);
		const second = await Convention.create(client);
		for (const { id } of [first, second]) {
			await client.expect(202, 'POST', '/api/invitations', {
				type: 'event_manager',
				targetId: id,
				email: account.email
			});
		}
		await page.goto('/fr/account');
		const invitation = (name: string) => page.getByTestId('invitation').filter({ hasText: name });
		await expect(page.getByTestId('to-manage')).toHaveCount(0);
		await invitation(first.name).getByTestId('invitation-decline').click();
		await confirmDialog(page, first.name, 'Refuser');
		await expect(invitation(first.name)).toHaveCount(0);
		await invitation(second.name).getByTestId('invitation-accept').click();
		await expect(page.getByTestId('home-invitations')).toHaveCount(0);
		await expect(page.getByTestId('to-manage')).toBeVisible();
	});

	test('par lien, sans être connecté : se connecter puis accepter', async ({
		page,
		api,
		accounts
	}) => {
		const account = await accounts.create('participant');
		const admin = await accounts.create('admin');
		const client = await accounts.session(admin);
		await client.reauthenticate(admin);
		const convention = await Convention.create(client);
		await client.expect(202, 'POST', '/api/invitations', {
			type: 'event_manager',
			targetId: convention.id,
			email: account.email
		});
		api.useRealBackend();
		await page.goto(await linkFromMail(account.email, 'invitation'));
		await expect(page.getByTestId('invitation-preview')).toContainText(convention.name);
		await page.getByTestId('to-login').click();
		await logIn(page, account);
		await expect(page.getByTestId('invitation-preview')).toContainText(account.displayName);
		await page.getByTestId('link-submit').click();
		await expect(page.getByTestId('link-done')).toContainText(convention.name);
	});
});

test.describe('inscriptions et bénévolat', () => {
	test('programme : conflit signalé, effectif modifié, inscription annulée', async ({
		page,
		api,
		loginAs,
		accounts
	}) => {
		await loginAs('participant', { real: true });
		const convention = await newConvention(accounts);
		const tomorrow = convention.days[2];
		const me = api.client();
		await convention.hosted(me, 'Mon atelier', [tomorrow, '15:00', '17:00']);
		const session = await convention.session('Tournoi', [tomorrow, '14:00', '16:00']);
		await convention.register(me, session, 'Paule', 2);

		await page.goto('/fr/account');
		await expect(page.getByTestId('conflicts')).toContainText('Un chevauchement');
		await expect(page.getByTestId('agenda-item')).toHaveCount(2);
		await expect(page.getByTestId('agenda-conflict')).toHaveCount(2);

		await page.getByRole('link', { name: 'Tournoi' }).click();
		await expect(title(page)).toHaveText('Tournoi');
		await page.getByLabel('Nombre de personnes').fill('4');
		await page.getByTestId('form-submit').click();
		await expect(page.getByTestId('registration-party')).toContainText('4 personnes');
		// Au-delà de la taille permise : refusé avant l'envoi.
		await page.getByLabel('Nombre de personnes').fill('7');
		await page.getByTestId('form-submit').click();
		await expect(page.getByText('entre 1 et 6').first()).toBeVisible();
		await page.getByLabel('Nombre de personnes').fill('4');

		await page.getByTestId('cancel-registration').click();
		await confirmDialog(page, 'Tournoi', 'Annuler l’inscription');
		await expect(page.getByTestId('registration-state')).toHaveAttribute(
			'data-status',
			'cancelled'
		);
		await expect(page.getByTestId('cancel-registration')).toHaveCount(0);
		await page.goto('/fr/account');
		await expect(page.getByTestId('agenda-item')).toHaveCount(1);
		await expect(page.getByTestId('conflicts')).toHaveCount(0);
	});

	test('candidature suivie : acceptée, mission, souhait, libre-service, désistement', async ({
		page,
		api,
		loginAs,
		accounts
	}) => {
		await loginAs('participant', { real: true });
		const convention = await newConvention(accounts);
		const [, , tomorrow, after] = convention.days;
		const post = await convention.volunteerPost('Accueil');
		const shift = await convention.shift(post, [tomorrow, '09:00', '12:00']);
		await convention.shift(post, [after, '09:00', '12:00'], { selfService: true });
		const id = await convention.apply(api.client(), 'Paule', {
			wishes: [{ postId: post, startsAt: at(after, '14:00'), endsAt: at(after, '16:00') }]
		});

		await page.goto('/fr/account');
		await expect(page.getByTestId('home-waiting')).toContainText(convention.name);
		await page.getByTestId('waiting').getByRole('link').click();
		const state = page.getByTestId('volunteering-state');
		await expect(state).toHaveAttribute('data-status', 'pending');
		await page.getByTestId('withdraw-wish').click();
		await confirmDialog(page, 'Accueil', 'Retirer');
		await expect(page.getByTestId('wish')).toContainText('Retiré');

		await page.getByTestId('edit-volunteering').click();
		await field(page, 'skills').fill('Secourisme');
		await page.getByTestId('volunteering-details').getByTestId('form-submit').click();
		await expect(page.getByTestId('volunteering-details')).toContainText('Secourisme');

		await convention.decide(id, 'accept');
		await convention.assign(shift, id);
		await page.reload();
		await expect(state).toHaveAttribute('data-status', 'accepted');
		await expect(page.getByTestId('assignment')).toHaveCount(1);
		await expect(page.getByTestId('instructions')).toContainText('Badge à retirer');

		await page.getByTestId('take-shift').click();
		await expect(page.getByTestId('assignment')).toHaveCount(2);

		await page.getByTestId('resign').first().click();
		await confirmDialog(page, 'Accueil', 'Me désister');
		await expect(page.getByTestId('assignment')).toHaveCount(1);
	});

	test('candidature refusée : le motif est lisible', async ({ page, api, loginAs, accounts }) => {
		await loginAs('participant', { real: true });
		const convention = await newConvention(accounts);
		const id = await convention.apply(api.client(), 'Paule');
		await convention.decide(id, 'decline', { message: 'L’équipe est déjà au complet.' });
		await page.goto(`/fr/account/volunteering/${id}`);
		await expect(page.getByTestId('volunteering-state')).toHaveAttribute('data-status', 'declined');
		await expect(page.getByTestId('decision-message')).toContainText('déjà au complet');
		await expect(page.getByTestId('withdraw-volunteering')).toHaveCount(0);
	});

	test('une candidature faite sans compte, une fois confirmée, rejoint mon espace', async ({
		page,
		loginAs,
		accounts
	}) => {
		const account = await loginAs('participant', { real: true });
		const convention = await newConvention(accounts);
		const visitor = await accounts.session(await accounts.create('participant'));
		visitor.token = undefined;
		await visitor.expect(201, 'POST', `/api/public/events/${convention.slug}/volunteers`, {
			name: 'Sans compte',
			email: account.email,
			anywhere: true,
			wishes: [],
			availabilities: []
		});
		await page.goto(await linkFromMail(account.email, 'volunteering-confirm'));
		await page.getByTestId('confirm').click();
		await expect(page.getByTestId('volunteering-confirmed')).toBeVisible();
		await page.goto('/fr/account/volunteering');
		await expect(page.getByTestId('volunteering')).toContainText(convention.name);
	});

	test('rattacher une fiche créée par les organisateurs', async ({ page, loginAs, accounts }) => {
		const account = await loginAs('participant', { real: true });
		const convention = await newConvention(accounts);
		/** Fiche créée par l'organisation : le lien envoyé permet de la rattacher. */
		async function sheetLink(email: string): Promise<string> {
			await convention.post(`/api/events/${convention.id}/volunteers`, { name: 'Renfort', email });
			return linkFromMail(email, 'volunteering');
		}
		const mine = await sheetLink(account.email);
		const theirs = await sheetLink(testAddress());

		await page.goto('/fr/account/volunteering');
		const panel = page.getByTestId('attach-volunteering');
		const attach = async (link: string) => {
			await panel.locator('[name="link"]').fill(link);
			await panel.getByTestId('form-submit').click();
		};
		await attach('https://exemple.fr/sans-jeton');
		await expect(panel.getByText('Ce lien n’est pas complet').first()).toBeVisible();
		await attach(`https://exemple.fr${theirs}`);
		await expect(panel.getByText('envoyé à une autre adresse').first()).toBeVisible();
		await expect(page.getByTestId('volunteering')).toHaveCount(0);
		await attach(`https://exemple.fr${mine}`);
		await expect(page.getByTestId('volunteering')).toContainText(convention.name);
	});
});

test('droits : l’inscription ou la candidature d’autrui est introuvable', async ({
	page,
	loginAs,
	accounts
}) => {
	const other = await accounts.session(await accounts.create('participant'));
	const convention = await newConvention(accounts);
	const session = await convention.session('Privé', [convention.days[2], '14:00', '16:00']);
	await convention.register(other, session, 'Quelqu’un');
	const theirs = (await other.expect(200, 'GET', '/api/me/registrations')) as {
		member: { id: string }[];
	};
	const volunteering = await convention.apply(other, 'Quelqu’un');
	await loginAs('participant', { real: true });
	for (const path of [`registrations/${theirs.member[0]?.id}`, `volunteering/${volunteering}`]) {
		await page.goto(`/fr/account/${path}`);
		await expect(page.getByTestId('error-state')).toContainText('introuvable');
		await expect(page.getByText('Quelqu’un')).toHaveCount(0);
	}
});

test('clavier seul : se connecter, ouvrir une inscription, l’annuler', async ({
	page,
	api,
	accounts,
	isMobile
}) => {
	test.skip(isMobile, 'Clavier vérifié sur bureau');
	const account = await accounts.create('participant');
	const convention = await newConvention(accounts);
	const session = await convention.session('Contes', [convention.days[2], '14:00', '16:00']);
	await convention.register(await accounts.session(account), session, 'Paule');
	api.useRealBackend();

	/** Avance de tabulation en tabulation jusqu'à la cible. */
	async function tabTo(target: ReturnType<Page['locator']>): Promise<void> {
		await expect(target).toBeVisible();
		for (let step = 0; step < 60; step += 1) {
			if (await target.evaluate((element) => element === document.activeElement)) return;
			await page.keyboard.press('Tab');
		}
		throw new Error('Cible jamais atteinte au clavier');
	}

	await page.goto('/fr/account/login');
	await tabTo(field(page, 'email'));
	await page.keyboard.type(account.email);
	await tabTo(field(page, 'password'));
	await page.keyboard.type(account.password);
	await page.keyboard.press('Enter');
	await expect(title(page)).toHaveText(`Bonjour ${account.displayName}`);
	await tabTo(page.getByRole('link', { name: 'Contes' }));
	await page.keyboard.press('Enter');
	await expect(title(page)).toHaveText('Contes');
	await tabTo(page.getByTestId('cancel-registration'));
	await page.keyboard.press('Enter');
	const dialog = page.getByRole('dialog').filter({ hasText: 'Contes' });
	await tabTo(dialog.getByRole('button', { name: 'Annuler l’inscription', exact: true }));
	await page.keyboard.press('Enter');
	await expect(page.getByTestId('registration-state')).toHaveAttribute('data-status', 'cancelled');
});

test('page de lien : le menu n’apparaît pas sous le doigt quand la session arrive', async ({
	page,
	loginAs
}) => {
	await loginAs('participant', { real: true });
	let release = () => {};
	const held = new Promise<void>((resolve) => (release = resolve));
	await page.route(
		(url) => url.pathname === '/api/me',
		async (route) => {
			await held;
			await route.fallback();
		}
	);
	await page.goto('/fr/link/email-change#token=jeton-de-test');
	const button = page.getByTestId('link-submit');
	await expect(button).toBeVisible();
	const before = await button.boundingBox();
	release();
	await expect(page.getByRole('button', { name: 'Se déconnecter' })).toBeAttached();
	expect(await button.boundingBox()).toEqual(before);
});

test('le menu latéral reste ouvert sur grand écran', async ({ page, loginAs, isMobile }) => {
	test.skip(isMobile, 'Menu repliable sur téléphone');
	await loginAs('participant', { real: true });
	await page.goto('/fr/account');
	const nav = page.getByRole('navigation', { name: 'Navigation de « Mon espace »' });
	for (const name of ['Mes inscriptions', 'Mon compte', 'Mes activités']) {
		await nav.getByRole('link', { name }).click();
		await expect(title(page)).toHaveText(name);
	}
	// Le contenu ne passe pas sous le menu.
	const [menu, heading] = [await nav.boundingBox(), await title(page).boundingBox()];
	expect(heading?.x).toBeGreaterThanOrEqual((menu?.x ?? 0) + (menu?.width ?? 0));
	expect(heading?.y).toBeGreaterThanOrEqual(48);
});

test('hors ligne : lecture en cache, écritures désactivées et expliquées', async ({
	page,
	api,
	accounts,
	network,
	browserName
}) => {
	test.skip(browserName === 'webkit', 'Service workers bloqués par Playwright sur WebKit');
	const account = await accounts.create('participant');
	const convention = await newConvention(accounts);
	const session = await convention.session('Contes', [convention.days[2], '14:00', '16:00']);
	const client = await accounts.session(account);
	await convention.register(client, session, 'Paule', 2);
	await convention.apply(client, 'Paule');
	const mine = (await client.expect(200, 'GET', '/api/me/registrations')) as {
		member: { id: string }[];
	};
	const id = mine.member[0]?.id ?? '';
	api.useRealBackend();
	await page.goto('/fr/account/login');
	await logIn(page, account, { personalDevice: true });
	await expect(title(page)).toHaveText(`Bonjour ${account.displayName}`);
	await waitForServiceWorker(page);
	// Préchargement (HL-05 b) : l'inscription et le programme public, sans avoir ouvert leurs pages.
	await expect
		.poll(async () => (await accountCacheEntries(page)).map(({ url }) => url).join('\n'), {
			timeout: 20_000
		})
		.toContain(`/api/me/registrations/${id}`);
	// Une réponse encore en route au moment de la coupure ferait croire au retour du réseau.
	await expect(page.locator('html')).toHaveAttribute('data-preload', 'done', { timeout: 30_000 });

	await network.goOffline();
	await page.getByRole('link', { name: 'Contes' }).click();
	await expect(title(page)).toHaveText('Contes');
	await expect(page.getByTestId('offline-banner')).toBeVisible();
	await expect(page.getByTestId('cancel-registration')).toBeDisabled();
	await expect(page.getByTestId('form-submit')).toBeDisabled();
	await expect(page.getByTestId('form-offline-help')).toBeVisible();
	expect(api.offlineWrites()).toEqual([]);
	await network.goOnline();
	await expect(page.getByTestId('cancel-registration')).toBeEnabled({ timeout: 20_000 });
});

test('accessibilité et largeur : toutes les pages, thèmes clair et sombre', async ({
	page,
	api,
	loginAs,
	accounts,
	a11y
}) => {
	test.setTimeout(180_000);
	await loginAs('participant', { real: true });
	const convention = await newConvention(accounts);
	const [, , tomorrow, after] = convention.days;
	const me = api.client();
	const session = await convention.session('Contes', [tomorrow, '14:00', '16:00']);
	await convention.register(me, session, 'Paule', 3);
	const post = await convention.volunteerPost('Accueil');
	const shift = await convention.shift(post, [tomorrow, '15:00', '17:00']);
	await convention.shift(post, [after, '09:00', '12:00'], { selfService: true });
	const volunteering = await convention.apply(me, 'Paule', {
		wishes: [{ postId: post, shiftId: shift }]
	});
	await convention.decide(volunteering, 'accept');
	await convention.assign(shift, volunteering);
	const mine = (await me.expect(200, 'GET', '/api/me/registrations')) as {
		member: { id: string }[];
	};
	for (const path of [
		'',
		'/registrations',
		`/registrations/${mine.member[0]?.id}`,
		'/volunteering',
		`/volunteering/${volunteering}`,
		'/invitations',
		'/settings'
	]) {
		await page.goto(`/fr/account${path}`);
		await expect(title(page)).toBeVisible();
		await expect(page.getByTestId('loading-state')).toHaveCount(0);
		await expectNoHorizontalScroll(page);
		await a11y.check();
	}
	// Fenêtre d'activation du second facteur et formulaire de disponibilités ouverts.
	await page.goto(`/fr/account/volunteering/${volunteering}`);
	await page.getByTestId('edit-volunteering').click();
	await expectNoHorizontalScroll(page);
	await a11y.check();
	await page.goto('/fr/account/settings');
	await page.getByTestId('totp-setup').click();
	await expect(page.getByTestId('totp-secret')).toBeVisible();
	await expectNoHorizontalScroll(page);
	await a11y.check();
	await expect(toasts(page)).not.toContainText('erreur');
});

test('accessibilité des pages ouvertes aux visiteurs', async ({ page, api, a11y }) => {
	api.useRealBackend();
	for (const path of [
		'account/login',
		'account/register',
		'account/forgot-password',
		'account/resend-verification',
		'link/verify-email',
		`link/verify-email#token=${'A'.repeat(43)}`,
		'link/invitation',
		`link/reset-password#token=${'A'.repeat(43)}`
	]) {
		await page.goto(`/fr/${path}`);
		await expect(title(page)).toBeVisible();
		await expectNoHorizontalScroll(page);
		await a11y.check();
	}
});
