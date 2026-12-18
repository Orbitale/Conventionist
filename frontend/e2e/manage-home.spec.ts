/**
 * Accueil de l'organisation contre le vrai backend : par où commencer, ce qui attend une action, et
 * les seules rubriques auxquelles le compte a droit.
 */
import { createEvent, createVenue, expect, test, title } from './fixtures/events.ts';
import { expectNoHorizontalScroll } from './fixtures/index.ts';

/** Captures pour la relecture visuelle, si `SHOTS_DIR` est donné. */
const DIR = process.env.SHOTS_DIR ?? '';

test('compte sans rien : créer un lieu, puis un évènement', async ({
	page,
	loginAs,
	a11y
}, info) => {
	await loginAs('admin', { real: true });
	await page.goto('/fr/manage');
	await expect(title(page)).toHaveText('Organisation');
	await expect(page.getByTestId('home-start')).toBeVisible();
	await expect(page.getByTestId('home-todo')).toHaveCount(0);
	await expect(page.getByTestId('home-instance')).toHaveCount(0);
	await expectNoHorizontalScroll(page);
	await a11y.check();
	if (DIR) await page.screenshot({ path: `${DIR}/${info.project.name}-vide.png`, fullPage: true });
	await page.getByTestId('home-create-venue').click();
	await expect(page).toHaveURL(/\/fr\/manage\/venues\/new$/);
});

test('ce qui attend une action mène à l’endroit où la faire', async ({
	page,
	loginAs,
	api,
	a11y
}, info) => {
	test.setTimeout(90_000);
	await loginAs('admin', { real: true });
	const client = api.client();
	const event = await createEvent(client);
	await createVenue(client, 'Salle des fêtes');
	await page.goto('/fr/manage');
	const todo = page.getByTestId('home-todo-item').filter({ hasText: event.name });
	await expect(todo).toBeVisible();
	await expect(page.getByTestId('home-events').getByTestId('event-card')).toHaveCount(1);
	await expect(page.getByTestId('home-venues').getByTestId('venue-card')).toHaveCount(2);
	await expect(page.getByTestId('home-teams')).toHaveCount(0);
	await expectNoHorizontalScroll(page);
	await a11y.check();
	if (DIR)
		await page.screenshot({ path: `${DIR}/${info.project.name}-gestion.png`, fullPage: true });
	await todo.getByRole('link', { name: 'Mettre la page de l’évènement en ligne' }).focus();
	await page.keyboard.press('Enter');
	await expect(page).toHaveURL(new RegExp(`/manage/events/${event.id}/settings/publication$`));
});
