import type { Page } from '@playwright/test';
import { Convention } from '../src/lib/account/testing/convention.ts';
import {
	expect as baseExpect,
	expectNoHorizontalScroll,
	test,
	type BackendClient,
	type RealAccount
} from './fixtures/index.ts';

/** « Mes activités » (chantier F2) devant le VRAI backend : proposer, suivre, animer. */
// Chaque test crée ses comptes et son évènement sur le vrai serveur, à côté d'autres suites.
test.describe.configure({ timeout: 90_000 });
const expect = baseExpect.configure({ timeout: 15_000 });

const title = (page: Page) => page.getByTestId('page-title');
const field = (page: Page, name: string) => page.locator(`[name="${name}"]`);

async function confirmDialog(page: Page, mention: string, action: string): Promise<void> {
	const dialog = page.getByRole('dialog').filter({ hasText: mention });
	await expect(dialog).toBeVisible();
	await dialog.getByRole('button', { name: action, exact: true }).click();
	await expect(dialog).toBeHidden();
}

type Accounts = {
	create(role: 'admin'): Promise<RealAccount>;
	session(account: RealAccount): Promise<BackendClient>;
};
const newConvention = async (accounts: Accounts) =>
	Convention.create(await accounts.session(await accounts.create('admin')));

/** Remplit l'horaire libre numéro `index`. */
async function fillRange(page: Page, day: string, from: string, to: string): Promise<void> {
	const range = page.getByTestId('free-suggestion').last();
	await range.locator('select').first().selectOption(day);
	await range.locator('input[type="time"]').first().fill(from);
	await range.locator('input[type="time"]').nth(1).fill(to);
}

test('créer une activité, la proposer avec des suggestions, modifier puis retirer', async ({
	page,
	loginAs,
	accounts
}) => {
	await loginAs('participant', { real: true });
	const convention = await newConvention(accounts);
	await convention.slot(convention.days[2], '10:00', '12:00', { proposable: true });

	await page.goto('/fr/account/activities');
	await expect(page.getByTestId('empty-state')).toBeVisible();
	await page.getByTestId('new-activity').click();
	await expect(title(page)).toHaveText('Nouvelle activité');
	await page.getByTestId('form-submit').click();
	await expect(page.getByTestId('form-error-summary')).toContainText('Donnez un nom');
	await field(page, 'name').fill('Donjon express');
	await field(page, 'type').selectOption('role_playing_game');
	await field(page, 'minParticipants').fill('5');
	await field(page, 'maxParticipants').fill('4');
	await page.getByTestId('form-submit').click();
	await expect(page.getByTestId('form-error-summary')).toContainText('au moins égal au minimum');
	await field(page, 'minParticipants').fill('2');
	await page.getByTestId('form-submit').click();
	await expect(title(page)).toHaveText('Donjon express');

	// Proposer : les horaires sont annoncés comme non garantis AVANT d'être saisis.
	await page.goto(`/fr/account/propose?event=${convention.slug}`);
	await expect(page.getByTestId('suggestions-notice')).toContainText('pas des réservations');
	const slot = page.getByTestId('slot-day').getByRole('checkbox');
	await expect(slot).toHaveCount(1);
	await slot.check({ force: true });
	await page.getByTestId('add-suggestion').click();
	await fillRange(page, convention.days[2], '14:00', '');
	await page.getByTestId('form-submit').click();
	await expect(page.getByTestId('form-error-summary')).toContainText('Complétez l’horaire');
	await fillRange(page, convention.days[2], '14:00', '16:00');
	await field(page, 'message').fill('Plutôt l’après-midi.');
	await page.getByTestId('form-submit').click();

	const state = page.getByTestId('proposal-state');
	await expect(state).toHaveAttribute('data-status', 'submitted');
	await expect(page.getByTestId('proposal-suggestions').getByRole('listitem')).toHaveCount(2);

	await page.getByTestId('edit-proposal').click();
	await field(page, 'desiredSessionCount').fill('2');
	await page.getByTestId('form-submit').click();
	await expect(page.getByTestId('proposal-request')).toContainText('2 séances souhaitées');

	// Présélectionnée : plus modifiable, toujours retirable.
	await convention.shortlist(page.url().split('/').pop() ?? '');
	await page.reload();
	await expect(state).toHaveAttribute('data-status', 'shortlisted');
	await expect(page.getByTestId('edit-proposal')).toHaveCount(0);
	await page.getByTestId('withdraw-proposal').click();
	await confirmDialog(page, 'Donjon express', 'Retirer la proposition');
	await expect(state).toHaveAttribute('data-status', 'withdrawn');
});

test('activité au programme : la mise à jour attend la validation', async ({
	page,
	api,
	loginAs,
	accounts
}) => {
	await loginAs('participant', { real: true });
	const convention = await newConvention(accounts);
	const { activityId, sessionId } = await convention.hosted(api.client(), 'Ancien titre', [
		convention.days[2],
		'14:00',
		'16:00'
	]);
	await page.goto(`/fr/account/activities/${activityId}/edit`);
	await expect(page.getByTestId('review-notice')).toBeVisible();
	await field(page, 'name').fill('Nouveau titre');
	await page.getByTestId('form-submit').click();
	await expect(page.getByTestId('update-request')).toContainText('En attente');
	await expect(title(page)).toHaveText('Nouveau titre');

	const publicTitle = async () =>
		(
			(await convention.admin.expect(200, 'GET', `/api/public/sessions/${sessionId}`)) as {
				title: string;
			}
		).title;
	expect(await publicTitle()).toBe('Ancien titre');
	const requests = (await convention.admin.expect(
		200,
		'GET',
		`/api/events/${convention.id}/activity-update-requests`
	)) as { member: { id: string }[] };
	await convention.admin.expect(
		200,
		'POST',
		`/api/activity-update-requests/${requests.member[0]?.id}/accept`,
		{}
	);
	await page.reload();
	await expect(page.getByTestId('update-request')).toContainText('Validé');
	expect(await publicTitle()).toBe('Nouveau titre');

	// Proposée et programmée : la supprimer est refusé, et expliqué.
	await page.getByTestId('delete-activity').click();
	await confirmDialog(page, 'Nouveau titre', 'Supprimer');
	const blocked = page.getByTestId('blocked-notice');
	await expect(blocked).toContainText('ne peut pas être supprimée');
	await expect(blocked).toContainText('Proposition');
	await expect(blocked).toContainText('Séance');
});

test('proposer sans compte : la saisie attend la connexion', async ({ page, api, accounts }) => {
	const account = await accounts.create('participant');
	const convention = await newConvention(accounts);
	const [, , tomorrow] = convention.days;
	await convention.slot(tomorrow, '10:00', '12:00', { proposable: true });
	api.useRealBackend();
	// Depuis la page publique ; les créneaux proposables sont publics avec le programme (PROP-04).
	await page.goto(`/fr/e/${convention.slug}`);
	await page.getByTestId('event-propose').click();
	await expect(page).toHaveURL(new RegExp(`/fr/account/propose\\?event=${convention.slug}$`));
	await expect(page.getByTestId('slot-day')).toHaveCount(1);
	await field(page, 'name').fill('Quiz musical');
	await field(page, 'type').selectOption('other');
	await page.getByTestId('form-submit').click();
	await page.getByTestId('propose-gate').getByTestId('to-login').click();
	await field(page, 'email').fill(account.email);
	await field(page, 'password').fill(account.password);
	await page.getByTestId('form-submit').click();
	await expect(page.getByTestId('draft-restored')).toBeVisible();
	await expect(field(page, 'name')).toHaveValue('Quiz musical');
	await page.getByTestId('form-submit').click();
	await expect(page.getByTestId('proposal-state')).toHaveAttribute('data-status', 'submitted');
	await expect(title(page)).toHaveText('Quiz musical');
	// Le brouillon a servi : il ne revient pas.
	await page.goto(`/fr/account/propose?event=${convention.slug}`);
	await expect(page.getByTestId('suggestions')).toBeVisible();
	await expect(page.getByTestId('draft-restored')).toHaveCount(0);
});

test('propositions fermées : dit clairement', async ({ page, loginAs, accounts }) => {
	await loginAs('participant', { real: true });
	const convention = await newConvention(accounts);
	await convention.settings({ proposalsOpen: false });
	await page.goto(`/fr/account/propose?event=${convention.slug}`);
	await expect(page.getByTestId('propose-closed')).toBeVisible();
	await expect(page.getByTestId('suggestions')).toHaveCount(0);
});

test('ma séance : inscriptions, pointage, ajout sur place, renfort, annulation', async ({
	page,
	api,
	loginAs,
	accounts
}) => {
	await loginAs('participant', { real: true });
	const convention = await newConvention(accounts);
	const { sessionId } = await convention.hosted(api.client(), 'Table découverte', [
		convention.days[2],
		'14:00',
		'16:00'
	]);
	const visitor = await accounts.session(await accounts.create('participant'));
	await convention.register(visitor, sessionId, 'Famille Martin', 3);

	await page.goto('/fr/account/activities');
	await page.getByTestId('hosted-session').getByRole('link').click();
	const summary = page.getByTestId('registration-summary');
	await expect(summary).toHaveText('3 sur 12 places prises · inscriptions ouvertes');
	await page.getByTestId('toggle-registrations').click();
	await expect(summary).toContainText('inscriptions fermées');
	await page.getByTestId('toggle-registrations').click();
	await expect(summary).toContainText('inscriptions ouvertes');

	const totals = page.getByTestId('attendance-totals');
	const attendee = (name: string) => page.getByTestId('attendee').filter({ hasText: name });
	const check = attendee('Famille Martin').getByTestId('check-in');
	expect((await check.boundingBox())?.height).toBeGreaterThanOrEqual(44);
	await check.click();
	await expect(check).toHaveAttribute('aria-pressed', 'true');
	await expect(totals).toContainText('3 arrivées');
	await check.click();
	await expect(totals).toContainText('aucune arrivée');

	const add = page.getByTestId('add-attendee');
	await add.locator('[name="name"]').fill('Personne de passage');
	await add.getByTestId('form-submit').click();
	await expect(attendee('Personne de passage')).toContainText('ajout sur place');
	await expect(summary).toContainText('4 sur 12');
	await attendee('Personne de passage').getByTestId('attendee-cancel').click();
	await attendee('Personne de passage').getByTestId('attendee-cancel-confirm').click();
	await expect(attendee('Personne de passage')).toHaveCount(0);

	await page.getByTestId('ask-volunteers').click();
	await field(page, 'count').fill('2');
	await field(page, 'instructions').fill('Installer les tables.');
	await page.getByTestId('session-volunteers').getByTestId('form-submit').click();
	await expect(page.getByTestId('volunteer-request')).toContainText('2 bénévoles demandés');

	await page.getByTestId('ask-cancellation').click();
	await field(page, 'reason').fill('Je suis malade.');
	await page.getByTestId('cancellation-panel').getByTestId('form-submit').click();
	await expect(page.getByTestId('cancellation-request')).toContainText('En attente');
	// La séance reste au programme : c'est une demande.
	await expect(page.getByTestId('ask-cancellation')).toHaveCount(0);
	await expect(page.getByTestId('session-cancelled')).toHaveCount(0);
});

test('liste imprimable : seuls les noms et les effectifs', async ({
	page,
	api,
	loginAs,
	accounts,
	isMobile
}) => {
	test.skip(isMobile, 'Impression vérifiée sur bureau');
	await loginAs('participant', { real: true });
	const convention = await newConvention(accounts);
	const { sessionId } = await convention.hosted(api.client(), 'Atelier', [
		convention.days[2],
		'14:00',
		'16:00'
	]);
	const visitor = await accounts.session(await accounts.create('participant'));
	await convention.register(visitor, sessionId, 'Famille Martin', 3);
	await page.goto(`/fr/account/sessions/${sessionId}`);
	await expect(page.getByTestId('attendee')).toHaveCount(1);
	await page.emulateMedia({ media: 'print' });
	await expect(page.getByTestId('attendee')).toBeVisible();
	await expect(page.getByTestId('check-in')).toBeHidden();
	await expect(page.getByTestId('add-attendee')).toBeHidden();
	await expect(page.getByTestId('session-volunteers')).toBeHidden();
	await expect(page.getByRole('banner')).toBeHidden();
});

test('co-animer : inviter, accepter, puis se retirer', async ({ page, api, loginAs, accounts }) => {
	await loginAs('participant', { real: true });
	const friend = await accounts.create('participant');
	const convention = await newConvention(accounts);
	const { activityId } = await convention.propose(api.client(), 'À plusieurs');
	await page.goto(`/fr/account/activities/${activityId}`);
	await expect(page.getByTestId('member-remove')).toHaveCount(0);
	const panel = page.getByTestId('hosts-panel');
	await panel.locator('[name="email"]').fill(friend.email);
	await panel.getByTestId('form-submit').click();
	await expect(page.getByTestId('invitation')).toContainText(friend.email);

	const client = await accounts.session(friend);
	const received = (await client.expect(200, 'GET', '/api/me/invitations')) as {
		member: { id: string }[];
	};
	await client.expect(204, 'POST', `/api/me/invitations/${received.member[0]?.id}/accept`, {});
	await page.reload();
	await expect(page.getByTestId('member')).toHaveCount(2);
	await panel.getByRole('button', { name: /Me retirer/ }).click();
	await confirmDialog(page, 'À plusieurs', 'Me retirer');
	await expect(title(page)).toHaveText('Mes activités');
	await expect(page.getByTestId('activity')).toHaveCount(0);
});

test('droits : l’activité, la proposition et la séance d’autrui sont introuvables', async ({
	page,
	loginAs,
	accounts
}) => {
	const other = await accounts.session(await accounts.create('participant'));
	const convention = await newConvention(accounts);
	const ids = await convention.hosted(other, 'Secret', [convention.days[2], '14:00', '16:00']);
	await loginAs('participant', { real: true });
	for (const path of [
		`activities/${ids.activityId}`,
		`activities/${ids.activityId}/edit`,
		`proposals/${ids.proposalId}`,
		`sessions/${ids.sessionId}`
	]) {
		await page.goto(`/fr/account/${path}`);
		await expect(page.getByTestId('error-state').first()).toContainText('introuvable');
		await expect(page.getByText('Secret')).toHaveCount(0);
	}
});

test('accessibilité et largeur, thèmes clair et sombre', async ({
	page,
	api,
	loginAs,
	accounts,
	a11y
}) => {
	test.setTimeout(180_000);
	await loginAs('participant', { real: true });
	const convention = await newConvention(accounts);
	const me = api.client();
	const [, , tomorrow, after] = convention.days;
	const hosted = await convention.hosted(me, 'Donjon', [tomorrow, '14:00', '16:00']);
	const pending = await convention.propose(me, 'Go');
	await convention.slot(after, '10:00', '12:00', { proposable: true });
	const visitor = await accounts.session(await accounts.create('participant'));
	await convention.register(visitor, hosted.sessionId, 'Famille Martin', 3);
	for (const path of [
		'activities',
		'activities/new',
		`activities/${hosted.activityId}`,
		`activities/${hosted.activityId}/edit`,
		`proposals/${pending.proposalId}`,
		`sessions/${hosted.sessionId}`,
		'propose'
	]) {
		await page.goto(`/fr/account/${path}`);
		await expect(title(page)).toBeVisible();
		await expect(page.getByTestId('loading-state')).toHaveCount(0);
		await expectNoHorizontalScroll(page);
		await a11y.check();
	}
	await page.goto(`/fr/account/propose?event=${convention.slug}`);
	await page.getByTestId('add-suggestion').click();
	await expectNoHorizontalScroll(page);
	await a11y.check();
});
