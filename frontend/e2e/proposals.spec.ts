/** Propositions (FS PROP-xx) contre le vrai backend : file, décisions, placement, demandes. */
import {
	at,
	createEvent,
	createSession,
	createSlot,
	DAY1,
	eventUrl,
	expect,
	expectPageFits,
	modalPrimary,
	submitProposal,
	test,
	title,
	toast
} from './fixtures/events.ts';

// Parcours complets contre le vrai backend : 30 s ne suffisent pas sur une machine chargée.
test.describe.configure({ timeout: 90_000 });

test('une proposition reçue est retenue, puis placée ; la suggestion occupée est signalée', async ({
	page,
	loginAs,
	accounts,
	api
}) => {
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client, { published: true, open: true });
	const taken = await createSlot(client, event, event.venue.a1, '10:00', '12:00');
	await createSession(client, taken, 'Déjà en place');
	const host = await accounts.session(
		await accounts.create('participant', { displayName: 'Dominique' })
	);
	await submitProposal(host, event, 'Initiation au go', [
		{ startsAt: at(DAY1, '11:00'), endsAt: at(DAY1, '13:00'), locationId: event.venue.a1 },
		{ startsAt: at(DAY1, '14:00'), endsAt: at(DAY1, '16:00'), locationId: event.venue.a2 }
	]);

	await page.goto(eventUrl(event));
	await page.getByRole('link', { name: 'Traiter 1 proposition reçue' }).click();
	// Tous les états sont montrés : une proposition retenue reste visible tant qu'elle n'est pas placée.
	await expect(page).not.toHaveURL(/status=/);
	await page.getByTestId('proposal-link').click();
	await expect(title(page)).toHaveText('Initiation au go');
	await expect(page.getByTestId('proposal-suggestions')).toContainText('elles ne réservent rien');
	const suggestions = page.getByTestId('suggestion');
	await expect(suggestions.first()).toHaveAttribute('data-conflict', 'true');
	await expect(suggestions.last()).toHaveAttribute('data-conflict', 'false');

	// À traiter : on peut préparer le placement, pas le valider.
	await expect(page.getByTestId('proposal-place')).toBeDisabled();
	await page.getByTestId('proposal-shortlist').click();
	await modalPrimary(page).click();
	await expect(page.getByTestId('proposal-status')).toHaveAttribute('data-status', 'shortlisted');

	// La suggestion occupée est refusée en nommant ce qui gêne ; l'autre est placée.
	await suggestions.first().getByTestId('suggestion-use').click();
	await expect(page.getByTestId('conflict-list')).toContainText('Déjà en place');
	await page.getByTestId('proposal-place').click();
	await expect(page.getByTestId('conflict-list')).toContainText('Refusé');
	await suggestions.last().getByTestId('suggestion-use').click();
	await page.getByTestId('proposal-place').click();
	await expect(toast(page, 'est au programme')).toBeVisible();
	await expect(page.getByTestId('session-summary')).toContainText('Stand A2');
	await page.getByRole('link', { name: 'Voir la proposition' }).click();
	await expect(page.getByTestId('proposal-status')).toHaveAttribute('data-status', 'placed');
	await expect(page.getByTestId('proposal-sessions')).toContainText('Stand A2');

	await page.goto(eventUrl(event, `/schedule?day=${DAY1}&view=list`));
	await expect(page.getByTestId('schedule-list')).toContainText('Initiation au go');
});

test('refuser avec un message, puis remettre en attente', async ({
	page,
	loginAs,
	accounts,
	api
}) => {
	await loginAs('admin', { real: true });
	const event = await createEvent(api.client(), { published: true, open: true });
	const host = await accounts.session(await accounts.create('participant'));
	const proposal = await submitProposal(host, event, 'Activité à revoir');
	await page.goto(eventUrl(event, `/proposals/${proposal.id}`));
	await page.getByTestId('proposal-decline').click();
	await page.getByLabel(/^Message/).fill('Plus de place cette année.');
	await modalPrimary(page).click();
	await expect(page.getByTestId('proposal-status')).toHaveAttribute('data-status', 'declined');
	await expect(page.getByText('Plus de place cette année.')).toBeVisible();
	await page.getByTestId('proposal-reopen').click();
	await expect(page.getByTestId('proposal-status')).toHaveAttribute('data-status', 'submitted');
});

test('demande d’annulation d’un animateur : refusée puis acceptée', async ({
	page,
	loginAs,
	accounts,
	api
}) => {
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client, { published: true, open: true });
	const host = await accounts.session(
		await accounts.create('participant', { displayName: 'Dominique' })
	);
	const proposal = await submitProposal(host, event, 'Partie incertaine');
	const slot = await createSlot(client, event, event.venue.a1, '10:00', '12:00');
	const kept = (await client.expect(200, 'POST', `/api/proposals/${proposal.id}/shortlist`, {
		version: proposal.version
	})) as { version: number };
	await client.expect(201, 'POST', `/api/proposals/${proposal.id}/place`, {
		version: kept.version,
		timeSlotId: slot.id
	});
	const sessions = (await client.expect(200, 'GET', `/api/events/${event.id}/sessions`)) as {
		member: { id: string }[];
	};
	const request = () =>
		host.expect(201, 'POST', `/api/sessions/${sessions.member[0]?.id}/cancellation-requests`, {
			reason: 'Je ne suis plus disponible.'
		});
	await request();
	await page.goto(eventUrl(event, '/proposals/requests'));
	const requests = page.getByTestId('cancellation-requests');
	await expect(requests).toContainText('Je ne suis plus disponible.');
	await page.getByTestId('cancellation-decline').click();
	await modalPrimary(page).click();
	await expect(requests).toContainText('Aucune demande d’annulation');

	await request();
	await page.reload();
	await page.getByTestId('cancellation-accept').click();
	await modalPrimary(page).click();
	await expect(requests).toContainText('Aucune demande d’annulation');
	const [session] = (
		(await client.expect(200, 'GET', `/api/events/${event.id}/sessions?status=cancelled`)) as {
			member: { status: string }[];
		}
	).member;
	expect(session?.status).toBe('cancelled');
});

test('accessibilité et largeur des écrans de propositions', async ({
	page,
	loginAs,
	accounts,
	api,
	a11y
}) => {
	test.setTimeout(240_000);
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client, { published: true, open: true });
	const slot = await createSlot(client, event, event.venue.a1, '10:00', '12:00');
	await createSession(client, slot, 'Occupe');
	const host = await accounts.session(await accounts.create('participant'));
	const proposal = await submitProposal(host, event, 'Jeu', [
		{ startsAt: at(DAY1, '10:00'), endsAt: at(DAY1, '12:00'), locationId: event.venue.a1 },
		{ startsAt: at(DAY1, '10:00'), endsAt: at(DAY1, '12:00'), locationId: event.venue.a2 }
	]);
	for (const path of ['/proposals', `/proposals/${proposal.id}`, '/proposals/requests']) {
		await page.goto(eventUrl(event, path));
		await expect(title(page)).toBeVisible();
		await page.waitForLoadState('networkidle');
		await expectPageFits(page);
		await a11y.check();
	}
});
