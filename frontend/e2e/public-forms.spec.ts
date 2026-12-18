/** Inscriptions et bénévolat publics, avec de vrais e-mails (FS INS-01 à INS-11, BEN-01 à BEN-09). */
import type { Page } from '@playwright/test';
import {
	BackendClient,
	createFestival,
	expect,
	expectNoHorizontalScroll,
	linkFromMail,
	readableStorage,
	test,
	testAddress
} from './public-support.ts';

const token = (link: string) => link.split('#token=')[1] ?? '';

/** SEC-17 : le jeton n'est ni dans l'adresse, ni dans un stockage, ni dans l'URL d'une requête. */
async function expectTokenHidden(page: Page, link: string, requests: string[]) {
	await expect.poll(() => new URL(page.url()).hash).toBe('');
	expect(JSON.stringify(await readableStorage(page))).not.toContain(token(link));
	expect(requests.filter((url) => url.includes(token(link)))).toEqual([]);
}

function recordUrls(page: Page): string[] {
	const urls: string[] = [];
	page.on('request', (request) => urls.push(request.url().split('#')[0] ?? ''));
	return urls;
}

test('inscription d’un groupe : e-mail, modification, annulation', async ({
	page,
	festival,
	a11y
}) => {
	// Parcours long : plusieurs pages, trois e-mails et cinq audits dans deux thèmes.
	test.slow();
	const email = testAddress();
	const requests = recordUrls(page);
	await page.goto(`/fr/e/${festival.slug}/sessions/${festival.sessions.open}`);
	await expect(page.getByTestId('session-facts')).toContainText('40 places restantes');
	const register = page.getByTestId('session-register');
	// Emplacements et plan arrivent ensuite et déplacent le formulaire : un clic à cet instant se perdrait.
	await page.waitForLoadState('networkidle');

	// Envoi vide : le récapitulatif prend le focus et nomme les champs.
	await register.getByTestId('form-submit').click();
	await expect(page.getByTestId('form-error-summary')).toBeFocused();
	await expect(page.getByTestId('form-error-summary')).toContainText(
		'Indiquez votre adresse e-mail.'
	);
	await a11y.check();

	await register.getByLabel(/Votre nom ou celui du groupe/).fill('Famille Martin');
	await register.getByRole('button', { name: 'Une personne de plus' }).click();
	await register.getByRole('button', { name: 'Une personne de plus' }).click();
	await expect(register.getByTestId('companions').getByRole('textbox')).toHaveCount(2);
	await register.getByLabel(/Personne 2/).fill('Zoé');
	await register.getByLabel(/Adresse e-mail/).fill(email);
	await expectNoHorizontalScroll(page);
	await a11y.check();
	for (const target of [
		register.getByTestId('form-submit'),
		register.getByLabel(/Adresse e-mail/),
		register.getByRole('button', { name: 'Une personne de plus' })
	]) {
		expect((await target.boundingBox())?.height ?? 0).toBeGreaterThanOrEqual(44);
	}
	await register.getByTestId('form-submit').click();
	await expect(page.getByTestId('register-sent')).toContainText(email);

	const confirmLink = await linkFromMail(email, 'registration-confirm');
	await page.goto(confirmLink);
	const summary = page.getByTestId('registration-summary');
	await expect(summary).toHaveAttribute('data-status', 'pending');
	await expect(summary).toContainText('Famille Martin, 3 personnes');
	await expectTokenHidden(page, confirmLink, requests);
	await a11y.check();
	await page.getByTestId('confirm').click();
	await expect(page.getByTestId('registration-confirmed')).toBeVisible();

	const manageLink = await linkFromMail(email, 'registration');
	await page.goto(manageLink);
	await expect(summary).toHaveAttribute('data-status', 'confirmed');
	await expectTokenHidden(page, manageLink, requests);
	await page.getByRole('button', { name: 'Une personne de moins' }).click();
	await page.getByTestId('form-submit').click();
	await expect(summary).toContainText('Famille Martin, 2 personnes');
	await a11y.check();

	await page.getByTestId('cancel-registration').click();
	await page.getByRole('dialog').getByRole('button', { name: 'Annuler mon inscription' }).click();
	await expect(summary).toHaveAttribute('data-status', 'cancelled');

	// Rechargée, la page n'a plus le jeton : elle le dit.
	await page.reload();
	await expect(page.getByTestId('link-failure')).toContainText('Ouvrez à nouveau le lien');
	await page.goto(`/fr/e/${festival.slug}/sessions/${festival.sessions.open}`);
	await expect(page.getByTestId('session-facts')).toContainText('40 places restantes');
});

test('retrouver ses inscriptions, et lien incorrect', async ({ page, festival, a11y }) => {
	const email = testAddress();
	const visitor = new BackendClient();
	await visitor.expect(
		201,
		'POST',
		`/api/public/sessions/${festival.sessions.open}/registrations`,
		{
			name: 'Alex',
			partySize: 1,
			email,
			locale: 'fr'
		}
	);
	await visitor.expect(200, 'POST', '/api/public/registration-links/confirm', {
		token: token(await linkFromMail(email, 'registration-confirm'))
	});
	const before = await linkFromMail(email, 'registration');
	await page.goto('/fr/registrations');
	await page.getByLabel(/Adresse e-mail/).fill(email);
	await a11y.check();
	await page.getByTestId('form-submit').click();
	await expect(page.getByTestId('recover-sent')).toContainText(email);
	// Un nouveau message arrive, avec un lien qui ouvre l'inscription.
	await expect.poll(() => linkFromMail(email, 'registration')).not.toBe(before);
	await page.goto(await linkFromMail(email, 'registration'));
	await expect(page.getByTestId('registration-summary')).toContainText('Alex, 1 personne');

	await page.goto('/fr/link/registration#token=jeton-inconnu');
	await expect(page.getByTestId('link-failure')).toContainText('Ce lien ne fonctionne pas');
	await expect(page.getByTestId('link-failure').getByRole('link')).toHaveText(
		'Retrouver mes inscriptions'
	);
	await a11y.check();
});

test('séances complète, annulée et trop peu de places', async ({ page, festival }) => {
	await page.goto(`/fr/e/${festival.slug}/sessions/${festival.sessions.full}`);
	await expect(page.getByTestId('session-full')).toContainText('Cette séance est complète');
	await expect(page.getByTestId('form-submit')).toBeHidden();

	await page.goto(`/fr/e/${festival.slug}/sessions/${festival.sessions.cancelled}`);
	await expect(page.getByTestId('session-register')).toContainText('Cette séance est annulée');
	await expect(page.getByTestId('session-register')).toContainText('Intervenante malade.');

	// La jauge se remplit pendant la saisie : le refus dit combien de places restent.
	await page.goto(`/fr/e/${festival.slug}/sessions/${festival.sessions.open}`);
	await page.getByLabel(/Votre nom ou celui du groupe/).fill('Trop tard');
	await page.getByRole('button', { name: 'Une personne de plus' }).click();
	await page.getByLabel(/Adresse e-mail/).fill(testAddress());
	await festival.client.expect(
		201,
		'POST',
		`/api/sessions/${festival.sessions.open}/registrations`,
		{ name: 'Classe entière', partySize: 39, overrideCapacity: true }
	);
	await page.getByTestId('form-submit').click();
	await expect(page.getByTestId('form-error-summary')).toContainText(
		'Il ne reste plus qu’une place.'
	);
	await expect(page.getByTestId('session-facts')).toContainText('1 place restante');
});

test('avec un compte : confirmée tout de suite, puis « déjà inscrit »', async ({
	page,
	festival,
	loginAs
}) => {
	const path = `/fr/e/${festival.slug}/sessions/${festival.sessions.open}`;
	await loginAs('participant', { real: true });
	await page.goto(path);
	const register = page.getByTestId('session-register');
	await expect(register.getByTestId('form-submit')).toBeVisible();
	await expect(register.getByLabel(/Adresse e-mail/)).toHaveCount(0);
	await register.getByTestId('form-submit').click();
	await expect(page.getByTestId('register-confirmed')).toBeVisible();
	await page.goto(path);
	await register.getByTestId('form-submit').click();
	await expect(page.getByTestId('form-error-summary')).toContainText('déjà inscrit');
	await register.getByTestId('own-link').click();
	await expect(page).toHaveURL(/\/account\/registrations\//);

	// Une candidature en cours remplace le formulaire (BEN-05).
	const volunteer = `/fr/e/${festival.slug}/volunteer`;
	await page.goto(volunteer);
	await page.getByTestId('form-submit').click();
	await expect(page.getByTestId('volunteer-sent')).toBeVisible();
	await page.goto(volunteer);
	await expect(page.getByTestId('volunteer-already')).toBeVisible();
	await expect(page.getByTestId('form-submit')).toHaveCount(0);
	await page.getByTestId('own-link').click();
	await expect(page).toHaveURL(/\/account\/volunteering\//);
});

test('compte exigé par l’évènement', async ({ page, organizer }) => {
	const event = await createFestival(organizer, { accountRequired: true });
	await page.goto(`/fr/e/${event.slug}/sessions/${event.sessions.open}`);
	const register = page.getByTestId('session-register');
	await expect(register).toContainText('Un compte est nécessaire');
	await expect(register.getByRole('link', { name: 'Se connecter' })).toHaveAttribute(
		'href',
		/returnTo=/
	);
});

test('candidature bénévole : créneau, plage libre, e-mail, suivi', async ({
	page,
	festival,
	a11y
}) => {
	// Parcours long : plusieurs pages, trois e-mails et cinq audits dans deux thèmes.
	test.slow();
	const email = testAddress();
	const requests = recordUrls(page);
	await page.goto(`/fr/e/${festival.slug}/volunteer`);
	await page.getByTestId('form-submit').click();
	// Ne rien choisir est permis (BEN-01) : seules les coordonnées manquent.
	await expect(page.getByTestId('form-error-summary')).toContainText('Remplissez ce champ');
	await expect(page.getByTestId('form-error-summary')).not.toContainText('Postes souhaités');

	await page.getByLabel(/Votre nom/).fill('Camille');
	await page.getByLabel(/Adresse e-mail/).fill(email);
	const post = page.getByTestId('volunteer-post').filter({ hasText: 'Accueil' });
	await post.getByText(/09:00–12:00/).click();
	await post.getByRole('button', { name: 'Proposer un autre horaire : Accueil' }).click();
	const free = post.getByTestId('range');
	await free.getByLabel('Jour').selectOption(festival.days[2]);
	await free.getByLabel('De', { exact: true }).fill('20:00');
	await free.getByLabel('À', { exact: true }).fill('01:30');
	await expect(free).toContainText('L’heure de fin est le lendemain.');
	await free.getByLabel(/Commentaire/).fill('Après mon train.');

	const availabilities = page.getByTestId('availabilities');
	await availabilities.getByRole('button', { name: 'Ajouter une disponibilité' }).click();
	await availabilities.getByLabel('De', { exact: true }).fill('09:00');
	await page.getByTestId('form-submit').click();
	await expect(page.getByTestId('form-error-summary')).toContainText('Complétez le jour');
	await availabilities.getByLabel('Jour').selectOption(festival.days[2]);
	await availabilities.getByLabel('À', { exact: true }).fill('23:00');
	await expectNoHorizontalScroll(page);
	await a11y.check();
	await page.getByTestId('form-submit').click();
	await expect(page.getByTestId('volunteer-check-email')).toContainText(email);

	const confirmLink = await linkFromMail(email, 'volunteering-confirm');
	await page.goto(confirmLink);
	const wishes = page.getByTestId('wish-list').getByRole('listitem');
	await expect(wishes).toHaveCount(2);
	await expect(wishes.nth(1)).toContainText('20:00–01:30');
	await expect(wishes.nth(1)).toContainText('Horaire que vous avez proposé');
	await expect(wishes.nth(1)).toContainText('Après mon train.');
	await expectTokenHidden(page, confirmLink, requests);
	await page.getByTestId('confirm').click();
	await expect(page.getByTestId('volunteering-confirmed')).toBeVisible();
	await a11y.check();

	const followLink = await linkFromMail(email, 'volunteering');
	await page.goto(followLink);
	const summary = page.getByTestId('volunteering-summary');
	await expect(summary).toHaveAttribute('data-status', 'pending');
	await expectTokenHidden(page, followLink, requests);
	await wishes.nth(1).getByRole('button').click();
	await page.getByRole('dialog').getByRole('button', { name: 'Retirer ce souhait' }).click();
	await expect(wishes.filter({ hasText: 'retiré' })).toHaveCount(1);

	const add = page.getByTestId('wish-add');
	await add.getByLabel('Jour').selectOption(festival.days[3]);
	await add.getByLabel('De', { exact: true }).fill('10:00');
	await add.getByLabel('À', { exact: true }).fill('12:00');
	await add.getByTestId('add-wish').click();
	await expect(wishes.filter({ hasText: '10:00–12:00' })).toHaveCount(1);
	await expectNoHorizontalScroll(page);
	await a11y.check();

	await page.getByTestId('withdraw-volunteering').click();
	await page.getByRole('dialog').getByRole('button', { name: 'Retirer ma candidature' }).click();
	await expect(summary).toHaveAttribute('data-status', 'withdrawn');
});

test('missions affectées visibles par le lien de suivi', async ({ page, festival }) => {
	const email = testAddress();
	await page.goto(`/fr/e/${festival.slug}/volunteer`);
	await page.getByLabel(/Votre nom/).fill('Dominique');
	await page.getByLabel(/Adresse e-mail/).fill(email);
	await page.getByTestId('form-submit').click();
	await expect(page.getByTestId('volunteer-check-email')).toBeVisible();
	await page.goto(await linkFromMail(email, 'volunteering-confirm'));
	await page.getByTestId('confirm').click();
	await expect(page.getByTestId('volunteering-confirmed')).toBeVisible();

	const { client, eventId } = festival;
	type List = { member: { id: string; version: number }[] };
	const volunteers = (await client.expect(200, 'GET', `/api/events/${eventId}/volunteers`)) as List;
	const volunteer = volunteers.member[0];
	if (!volunteer) throw new Error('Candidature absente de la liste des bénévoles.');
	await client.expect(200, 'POST', `/api/volunteers/${volunteer.id}/accept`, {
		version: volunteer.version,
		message: 'Bienvenue dans l’équipe !'
	});
	const shifts = (await client.expect(
		200,
		'GET',
		`/api/events/${eventId}/volunteer-shifts`
	)) as List;
	await client.expect(201, 'POST', `/api/volunteer-shifts/${shifts.member[0]?.id}/assignments`, {
		volunteerId: volunteer.id,
		forceAvailability: true
	});

	await page.goto(await linkFromMail(email, 'volunteering'));
	await expect(page.getByTestId('assignments')).toContainText('Accueil');
	await expect(page.getByTestId('assignments')).toContainText('09:00–12:00');
	await expect(page.getByTestId('decision-message')).toContainText('Bienvenue dans l’équipe !');
});

test('au clavier seul : du programme à l’inscription', async ({
	page,
	festival,
	isMobile,
	browserName
}) => {
	test.skip(isMobile || browserName === 'webkit', 'Clavier : navigateurs de bureau.');
	const email = testAddress();
	await page.goto(`/fr/e/${festival.slug}/schedule`);
	const reach = async (matches: () => Promise<boolean>) => {
		for (let press = 0; press < 60; press += 1) {
			if (await matches()) return;
			await page.keyboard.press('Tab');
		}
		throw new Error('Élément impossible à atteindre au clavier.');
	};
	const focused = (selector: string) => () =>
		page.evaluate((css) => document.activeElement?.matches(css) ?? false, selector);

	await expect(page.getByRole('tab')).toHaveCount(4);
	await reach(focused('[role="tab"]'));
	await page.keyboard.press('ArrowRight');
	await expect(page.getByTestId('schedule-day')).toHaveAttribute('data-day', festival.days[2]);
	await expect(page.getByRole('tab').nth(2)).toBeFocused();
	await expect(page.getByTestId('schedule-list')).toContainText('Table ouverte');
	await reach(focused(`a[href$="${festival.sessions.open}"]`));
	await page.keyboard.press('Enter');
	await expect(page.getByTestId('page-title')).toHaveText('Table ouverte');

	await reach(focused('input[name="name"]'));
	await page.keyboard.type('Sam');
	await page.keyboard.press('Tab');
	await page.keyboard.press('ArrowUp');
	await expect(page.getByTestId('companions')).toBeVisible();
	await reach(focused('input[name="email"]'));
	await page.keyboard.type(email);
	await page.keyboard.press('Enter');
	await expect(page.getByTestId('register-sent')).toContainText(email);
	await expect(page.getByTestId('register-sent').getByRole('heading')).toBeFocused();
});

test('ne plus recevoir d’e-mails', async ({ page, festival, a11y }) => {
	const email = testAddress();
	await page.goto(`/fr/e/${festival.slug}/sessions/${festival.sessions.open}`);
	await page.getByLabel(/Votre nom ou celui du groupe/).fill('Lou');
	await page.getByLabel(/Adresse e-mail/).fill(email);
	await page.getByTestId('form-submit').click();
	await expect(page.getByTestId('register-sent')).toBeVisible();
	await page.goto(await linkFromMail(email, 'unsubscribe'));
	await a11y.check();
	await page.getByTestId('unsubscribe').click();
	await expect(page.getByTestId('unsubscribed')).toBeVisible();
});
