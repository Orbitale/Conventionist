import { expect, setTheme, test, type BackendClient } from './fixtures/index.ts';
import { at, Convention } from '../src/lib/account/testing/convention.ts';

/** Prises de vues pour la relecture visuelle (dossier donné par `SHOTS_DIR`) ; ignorées sinon. */
const DIR = process.env.SHOTS_DIR ?? '';
test.skip(DIR === '', 'SHOTS_DIR absent');

test('captures', async ({ page, api, accounts, loginAs }, info) => {
	test.setTimeout(240_000);
	const admin: BackendClient = await accounts.session(await accounts.create('admin'));
	const convention = await Convention.create(admin);
	const paule = await loginAs('participant', { real: true });
	const me = api.client();
	const [, , tomorrow, after] = convention.days;
	const hosted = await convention.hosted(me, 'Le donjon oublié', [tomorrow, '14:00', '17:00']);
	const pending = await convention.propose(me, 'Initiation au Go');
	await convention.shortlist(pending.proposalId);
	const game = await convention.session('Tournoi de belote', [tomorrow, '16:00', '18:00']);
	const late = await convention.session('Contes du soir', [after, '18:00', '19:30']);
	await convention.register(me, game, 'Paule', 3);
	await convention.register(me, late, 'Paule', 1);
	await convention.register(admin, hosted.sessionId, 'Famille Martin', 4);
	const other = await accounts.session(await accounts.create('participant'));
	await convention.register(other, hosted.sessionId, 'Camille', 1);
	const post = await convention.volunteerPost('Accueil');
	const shift = await convention.shift(post, [tomorrow, '09:00', '12:00'], {
		sessionId: null
	});
	await convention.shift(post, [after, '09:00', '12:00'], { selfService: true });
	const volunteering = await convention.apply(me, 'Paule', {
		wishes: [
			{ postId: post, shiftId: shift },
			{ postId: post, startsAt: at(after, '14:00'), endsAt: at(after, '16:00') }
		]
	});
	await convention.decide(volunteering, 'accept');
	await convention.assign(shift, volunteering);
	await convention.slot(after, '10:00', '12:00', { proposable: true });
	await convention.slot(after, '14:00', '16:00', { proposable: true });
	const second = await Convention.create(admin);
	await admin.expect(202, 'POST', '/api/invitations', {
		type: 'event_manager',
		targetId: second.id,
		email: paule.email
	});

	const registrations = (await me.expect(200, 'GET', '/api/me/registrations')) as {
		member: { id: string }[];
	};
	const pages: Record<string, string> = {
		home: '',
		activities: '/activities',
		activity: `/activities/${hosted.activityId}`,
		'activity-new': '/activities/new',
		propose: `/propose?event=${convention.slug}`,
		proposal: `/proposals/${pending.proposalId}`,
		session: `/sessions/${hosted.sessionId}`,
		registrations: '/registrations',
		registration: `/registrations/${registrations.member[0]?.id}`,
		volunteering: '/volunteering',
		'volunteering-one': `/volunteering/${volunteering}`,
		invitations: '/invitations',
		settings: '/settings'
	};
	if (!info.project.use.isMobile) {
		await page.goto('/fr/account');
		await page.getByRole('link', { name: 'Mes inscriptions' }).first().click();
		await expect(page.getByTestId('page-title')).toHaveText('Mes inscriptions');
		await page.waitForTimeout(500);
		await page.screenshot({ path: `${DIR}/${info.project.name}-apres-clic.png` });
	}
	for (const theme of ['white', 'g100'] as const) {
		for (const [name, path] of Object.entries(pages)) {
			await page.goto(`/fr/account${path}`);
			await expect(page.getByTestId('page-title')).toBeVisible();
			await page.waitForLoadState('networkidle');
			await setTheme(page, theme);
			if (name === 'propose') await page.getByTestId('add-suggestion').click();
			if (name === 'settings') {
				await page.getByTestId('totp-setup').click();
				await expect(page.getByTestId('totp-secret')).toBeVisible();
			}
			await page.screenshot({
				path: `${DIR}/${info.project.name}-${theme}-${name}.png`,
				fullPage: true
			});
		}
	}
});
