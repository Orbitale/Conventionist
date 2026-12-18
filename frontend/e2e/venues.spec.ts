/**
 * Lieux et plans (FS LIEU-xx, PLAN-xx) : parcours complet d'un gestionnaire, droits, hors ligne,
 * accessibilité. Les opérations Venue sont simulées (`fixtures/venues.ts`) tant que l'API répond 501.
 */
import { readFile } from 'node:fs/promises';
import type { Locator, Page } from '@playwright/test';
import {
	expect,
	expectNoHorizontalScroll,
	pngSize,
	samplePlanPng,
	SIM_IDS,
	test,
	waitForServiceWorker
} from './fixtures/venues.ts';

const VENUES = '/fr/manage/venues';
const VENUE_A = `${VENUES}/${SIM_IDS.venueA}`;
const GENERAL_MAP = `${VENUE_A}/maps/${SIM_IDS.generalMap}`;
const PASSWORD = 'Simulation-mot-de-passe-1';

/** Notifications : SvelteAdmin dans l'organisation, `FeedbackHost` ailleurs. */
const toast = (page: Page, text: string) =>
	page
		.locator('.bx--toast-notification, [data-testid="notifications"]')
		.filter({ hasText: text })
		.first();
const title = (page: Page) => page.getByTestId('page-title');
const treeItem = (page: Page, name: string) =>
	page.locator(`[data-testid="location-item"][data-name="${name}"]`);
const treeNames = (page: Page) =>
	page
		.getByTestId('location-item')
		.evaluateAll((items) => items.map((item) => item.getAttribute('data-name')));
const pin = (page: Page, number: number) =>
	page.getByTestId('map-editor').locator(`[data-testid="map-pin"][data-number="${number}"]`);
const editorRow = (page: Page, name: string) =>
	page.getByTestId('map-location').filter({ hasText: name }).first();
const saved = (page: Page) =>
	expect(page.getByTestId('map-editor')).toHaveAttribute('data-saving', 'false');
const position = async (locator: Locator) => ({
	x: Number(await locator.getAttribute('data-x')),
	y: Number(await locator.getAttribute('data-y'))
});
const modalPrimary = (page: Page) =>
	page.locator('.bx--modal.is-visible .bx--modal-footer .bx--btn:not(.bx--btn--secondary)');

/** Clic sur le plan, en coordonnées relatives (0..1). */
async function clickPlan(page: Page, x: number, y: number) {
	const canvas = page.getByTestId('map-canvas');
	await canvas.scrollIntoViewIfNeeded();
	const box = await canvas.boundingBox();
	if (!box) throw new Error('Plan non affiché.');
	await canvas.click({ position: { x: box.width * x, y: box.height * y } });
}

async function press(page: Page, key: string, times: number) {
	for (let index = 0; index < times; index += 1) await page.keyboard.press(key);
}

async function addChild(page: Page, parent: string, name: string) {
	await treeItem(page, parent).click();
	await expect(page.getByTestId('location-panel').locator('h2')).toHaveText(parent);
	await page.getByTestId('location-new-child').fill(name);
	await page.getByTestId('location-add-child').click();
	await expect(treeItem(page, name)).toBeVisible();
}

async function downloadPng(page: Page, trigger: Locator) {
	const [download] = await Promise.all([page.waitForEvent('download'), trigger.click()]);
	const path = await download.path();
	const bytes = new Uint8Array(await readFile(path));
	return { name: download.suggestedFilename(), bytes, size: pngSize(bytes) };
}

/** Export A4 à 300 points par pouce, ou 150 si l'appareil ne peut pas (PLAN-11). */
function expectA4(size: { width: number; height: number } | undefined) {
	expect(size).toBeDefined();
	if (!size) return;
	expect([2480, 1240]).toContain(size.height);
	expect(size.width).toBeGreaterThanOrEqual(Math.round(size.height * 1.414));
}

test.describe('parcours du gestionnaire', () => {
	test('création du lieu → agencement → plan → éléments à la souris et au clavier → numéros → publication → export', async ({
		page,
		loginAs,
		api,
		venues,
		a11y,
		isMobile
	}) => {
		test.slow();
		await loginAs('admin');
		await page.goto(VENUES);
		await expect(title(page)).toHaveText('Mes lieux');
		await expect(page.getByTestId('empty-state')).toBeVisible();

		// --- Création (LIEU-02) ---
		await page.getByTestId('venue-create').click();
		await expect(title(page)).toHaveText('Créer un lieu');
		await a11y.check();
		await page.getByTestId('form-submit').click();
		await expect(page.getByTestId('form-error-summary')).toBeVisible();
		await page.locator('input[name="name"]').fill('Salle des fêtes');
		await page.locator('textarea[name="address"]').fill('1 place de la Mairie');
		await page.locator('input[name="city"]').fill('Villeneuve');
		await page.getByTestId('form-submit').click();
		await expect(page.locator('#venue-step-2')).toBeFocused();
		await expect(page.getByTestId('member')).toHaveCount(1);
		await page.getByTestId('venue-open-layout').click();

		// --- Agencement (LIEU-04 à LIEU-06) ---
		await expect(page.getByTestId('location-tree-empty')).toBeVisible();
		await page.getByTestId('location-new-floor').fill('Niveau zéro');
		await page.getByTestId('location-add-floor').click();
		await expect(treeItem(page, 'Niveau zéro')).toBeFocused();
		await addChild(page, 'Niveau zéro', 'Grand hall');
		await addChild(page, 'Grand hall', 'Stand Alpha');
		await addChild(page, 'Grand hall', 'Stand Bêta');
		await addChild(page, 'Niveau zéro', 'Atelier');
		expect(await treeNames(page)).toEqual([
			'Niveau zéro',
			'Grand hall',
			'Stand Alpha',
			'Stand Bêta',
			'Atelier'
		]);

		// Arbre ARIA : niveaux, rangs, élément unique dans l'ordre de tabulation.
		const tree = page.getByTestId('location-tree');
		await expect(tree).toHaveAttribute('role', 'tree');
		await expect(treeItem(page, 'Stand Bêta')).toHaveAttribute('aria-level', '3');
		await expect(treeItem(page, 'Stand Bêta')).toHaveAttribute('aria-posinset', '2');
		await expect(treeItem(page, 'Stand Bêta')).toHaveAttribute('aria-setsize', '2');
		await expect(tree.locator('[role="treeitem"][tabindex="0"]')).toHaveCount(1);

		// Réordonnancement au clavier : Alt + flèche haut.
		await expect(treeItem(page, 'Atelier')).toBeFocused();
		await page.keyboard.press('Alt+ArrowUp');
		await expect(page.getByTestId('location-status')).toContainText('position 1');
		expect(await treeNames(page)).toEqual([
			'Niveau zéro',
			'Atelier',
			'Grand hall',
			'Stand Alpha',
			'Stand Bêta'
		]);
		await expect(treeItem(page, 'Atelier')).toBeFocused();
		// Parcours au clavier : flèches, repli et dépli.
		await page.keyboard.press('ArrowDown');
		await expect(treeItem(page, 'Grand hall')).toBeFocused();
		await page.keyboard.press('ArrowLeft');
		await expect(treeItem(page, 'Grand hall')).toHaveAttribute('aria-expanded', 'false');
		await expect(treeItem(page, 'Stand Alpha')).toHaveCount(0);
		await page.keyboard.press('ArrowRight');
		await expect(treeItem(page, 'Stand Alpha')).toBeVisible();

		// Réordonnancement à la souris : boutons partout, glisser-déposer sur un bureau.
		if (isMobile) {
			await treeItem(page, 'Stand Bêta').click();
			await page.getByTestId('location-up').click();
		} else {
			await treeItem(page, 'Stand Bêta').dragTo(treeItem(page, 'Stand Alpha'), {
				targetPosition: { x: 60, y: 4 }
			});
		}
		await expect
			.poll(() => treeNames(page))
			.toEqual(['Niveau zéro', 'Atelier', 'Grand hall', 'Stand Bêta', 'Stand Alpha']);

		// Capacité, renommage.
		await treeItem(page, 'Grand hall').click();
		const panel = page.getByTestId('location-panel');
		await panel.locator('input[name="capacity"]').fill('120');
		await panel.locator('input[name="name"]').fill('Grande halle');
		await panel.getByTestId('form-submit').click();
		await expect(treeItem(page, 'Grande halle')).toContainText('120 places');
		await expectNoHorizontalScroll(page);
		await a11y.check();

		// --- Plan (PLAN-01 à PLAN-03) ---
		await page.getByTestId('venue-nav').getByRole('link', { name: 'Plans' }).click();
		await expect(page.getByTestId('empty-state')).toBeVisible();
		await page.getByTestId('map-create').click();
		const form = page.getByTestId('map-form');
		await form.locator('input[name="name"]').fill('Plan de la fête');
		await page.getByTestId('map-form-file').setInputFiles({
			name: 'plan.png',
			mimeType: 'image/png',
			buffer: Buffer.from(samplePlanPng(800, 500))
		});
		await modalPrimary(page).click();
		await expect(title(page)).toHaveText('Plan de la fête');
		await expect(page.getByTestId('map-editor')).toBeVisible();
		await expect(page.getByTestId('map-canvas').locator('img')).toBeVisible();
		await expect(page.getByTestId('map-state')).toContainText('Brouillon');

		// Marqueur à la souris (PLAN-04).
		await editorRow(page, 'Grande halle').getByTestId('map-place-marker').click();
		await expect(page.getByTestId('map-tool')).toBeVisible();
		await clickPlan(page, 0.3, 0.4);
		await expect(pin(page, 1)).toBeVisible();
		const first = await position(pin(page, 1));
		expect(first.x).toBeCloseTo(0.3, 1);
		expect(first.y).toBeCloseTo(0.4, 1);

		// Marqueur au clavier (PLAN-06) : flèches = 1 % de l'image, Entrée pose.
		await editorRow(page, 'Stand Alpha').getByTestId('map-place-marker').focus();
		await page.keyboard.press('Enter');
		await expect(page.getByTestId('map-canvas')).toBeFocused();
		await expect(page.getByTestId('map-cursor')).toBeVisible();
		await press(page, 'ArrowRight', 20);
		await press(page, 'ArrowDown', 10);
		await page.keyboard.press('Enter');
		await expect(pin(page, 2)).toBeFocused();
		const second = await position(pin(page, 2));
		expect(second.x - first.x).toBeCloseTo(0.2, 2);
		expect(second.y - first.y).toBeCloseTo(0.1, 2);

		// Polygone à la souris : un clic par sommet, fermeture sur le premier sommet.
		await editorRow(page, 'Stand Bêta').getByTestId('map-place-polygon').click();
		await clickPlan(page, 0.6, 0.1);
		await clickPlan(page, 0.9, 0.1);
		await clickPlan(page, 0.9, 0.3);
		await clickPlan(page, 0.6, 0.1);
		await expect(pin(page, 3)).toBeVisible();
		await expect(page.getByTestId('map-polygon')).toHaveCount(1);

		// Polygone au clavier : Entrée par sommet, retour arrière, puis « Terminer ».
		await editorRow(page, 'Atelier').getByTestId('map-place-polygon').focus();
		await page.keyboard.press('Enter');
		await expect(page.getByTestId('map-canvas')).toBeFocused();
		await press(page, 'ArrowDown', 50);
		await page.keyboard.press('Enter');
		await press(page, 'ArrowRight', 20);
		await page.keyboard.press('Enter');
		await press(page, 'ArrowDown', 20);
		await page.keyboard.press('Enter');
		await press(page, 'ArrowLeft', 5);
		await page.keyboard.press('Enter');
		await page.keyboard.press('Backspace');
		await expect(page.getByTestId('map-status')).toContainText('il en reste 3');
		await page.getByTestId('map-polygon-finish').focus();
		await page.keyboard.press('Enter');
		await expect(pin(page, 4)).toBeFocused();
		await expect(page.getByTestId('map-polygon')).toHaveCount(2);
		await expect(page.getByTestId('map-legend-row')).toHaveCount(4);
		await expect(page.getByTestId('map-state')).toContainText('4 éléments');

		// Déplacement au clavier d'un élément, puis à la souris.
		await pin(page, 1).focus();
		await page.keyboard.press('ArrowRight');
		await page.keyboard.press('Shift+ArrowDown');
		await saved(page);
		const moved = await position(pin(page, 1));
		expect(moved.x - first.x).toBeCloseTo(0.01, 3);
		expect(moved.y - first.y).toBeCloseTo(0.001, 3);
		if (!isMobile) {
			await pin(page, 2).scrollIntoViewIfNeeded();
			const box = await pin(page, 2).boundingBox();
			if (!box) throw new Error('Marqueur non affiché.');
			await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
			await page.mouse.down();
			await page.mouse.move(box.x + box.width / 2 + 40, box.y + box.height / 2 + 30, {
				steps: 5
			});
			await page.mouse.up();
			await saved(page);
			const dragged = await position(pin(page, 2));
			expect(dragged.x).toBeGreaterThan(second.x + 0.01);
			expect(dragged.y).toBeGreaterThan(second.y + 0.01);
		}
		const created = venues.maps.find((map) => map.name === 'Plan de la fête');
		const mine = () => venues.elements.filter((element) => element.mapId === created?.id);
		expect(mine().find((element) => element.number === 1)?.points[0]?.x).toBeCloseTo(moved.x, 3);

		// --- Numéro manuel (PLAN-08) : doublon refusé tout de suite, sans requête ---
		await pin(page, 4).click();
		const number = page.getByTestId('map-number-input');
		await expect(number).toHaveValue('4');
		api.clear();
		await number.fill('2');
		const selectedPanel = page.getByTestId('map-selected');
		await expect(selectedPanel).toContainText('Le numéro 2 est déjà porté par');
		await expect(number).toHaveAttribute('aria-invalid', 'true');
		await expect(page.getByTestId('map-number-apply')).toBeDisabled();
		await expect(page.getByTestId('map-number-swap')).toBeVisible();
		await number.press('Enter');
		expect(api.requests.filter((request) => request.method !== 'GET')).toEqual([]);
		await expect(pin(page, 4)).toBeVisible();

		// Doublon vu par le serveur seulement (un autre gestionnaire a pris le numéro) : 409 rattaché au champ.
		const third = mine().find((element) => element.number === 3);
		if (!third) throw new Error('Élément 3 introuvable.');
		venues.setElementNumber(third.id, 9);
		await number.fill('9');
		await expect(number).not.toHaveAttribute('aria-invalid', 'true');
		await page.getByTestId('map-number-apply').click();
		await expect(selectedPanel).toContainText('Le numéro 9 est déjà porté par');
		await expect(number).toHaveAttribute('aria-invalid', 'true');
		await expect(pin(page, 9)).toBeVisible();
		await expect(pin(page, 4)).toBeVisible();

		// Numéro libre : accepté.
		await number.fill('12');
		await page.getByTestId('map-number-apply').click();
		await expect(pin(page, 12)).toBeVisible();
		await expectNoHorizontalScroll(page);
		await a11y.check();

		// --- Renumérotation avec aperçu (PLAN-07) ---
		await page.getByTestId('map-renumber').click();
		const renumber = page.getByTestId('renumber-modal');
		await expect(renumber.getByTestId('renumber-preview')).toBeVisible();
		const changes = renumber.getByTestId('renumber-change');
		await expect(changes.first()).toBeVisible();
		expect(await changes.count()).toBeGreaterThanOrEqual(2);
		// L'aperçu ne modifie rien.
		expect(
			mine()
				.map((element) => element.number)
				.sort((a, b) => a - b)
		).toEqual([1, 2, 9, 12]);
		await modalPrimary(page).click();
		await expect(renumber).toHaveCount(0);
		await expect
			.poll(() =>
				page
					.getByTestId('map-legend-row')
					.evaluateAll((rows) => rows.map((row) => row.getAttribute('data-number')))
			)
			.toEqual(['1', '2', '3', '4']);

		// --- Publication (PLAN-09) ---
		await page.getByTestId('map-publish').click();
		await expect(page.getByTestId('map-state')).toContainText('Publié');
		await expect(page.getByTestId('map-unpublish')).toBeVisible();

		// --- Export PNG depuis l'éditeur (PLAN-11) ---
		const exported = await downloadPng(page, page.getByTestId('map-export-button'));
		expect(exported.name).toMatch(/^plan-salle-des-fetes-plan-de-la-fete\.png$/);
		expect(exported.bytes.length).toBeGreaterThan(10_000);
		expectA4(exported.size);

		// --- Lecture : MapView (PLAN-12) ---
		await page.getByTestId('map-preview').click();
		const view = page.getByTestId('map-view');
		await expect(view).toBeVisible();
		await expect(view.getByTestId('map-pin')).toHaveCount(4);
		await expect(view.getByTestId('map-legend-entry')).toHaveCount(4);
		// PLAN-09 : une seule liste, triée par numéro, avec les noms complets et sans sous-titre.
		const numbers = await view
			.getByTestId('map-legend-entry')
			.evaluateAll((entries) => entries.map((entry) => Number(entry.getAttribute('data-number'))));
		expect(numbers).toEqual([1, 2, 3, 4]);
		await expect(view.getByTestId('map-legend').getByRole('list')).toHaveCount(1);
		await expect(view.getByTestId('map-legend').getByRole('heading')).toHaveCount(1);
		const viewPin = view.locator('[data-testid="map-pin"][data-number="1"]');
		await expect(viewPin).toHaveAttribute('href', /\/fr\/manage\/venues\/.+\/locations$/);
		await viewPin.focus();
		await expect(view.getByTestId('map-tip')).toBeVisible();
		await expect(view.getByTestId('map-legend-entry').first()).toHaveClass(/active/);
		await expectNoHorizontalScroll(page);
		await a11y.check();

		// Impression : seuls le plan et la légende restent visibles.
		await page.emulateMedia({ media: 'print' });
		await expect(page.getByRole('banner')).toBeHidden();
		await expect(title(page)).toBeHidden();
		await expect(view.getByTestId('map-export')).toBeHidden();
		await expect(view.getByTestId('map-plan')).toBeVisible();
		await expect(view.getByTestId('map-legend-entry')).toHaveCount(4);
		await expect(view.getByTestId('map-legend-entry').first()).toBeVisible();
		await page.emulateMedia({ media: null });

		// Export depuis MapView, légende dans un fichier séparé : deux fichiers.
		await view.getByTestId('map-export-legend').selectOption('separate');
		const downloads: string[] = [];
		page.on('download', (download) => downloads.push(download.suggestedFilename()));
		const plan = await downloadPng(page, view.getByTestId('map-export-button'));
		expectA4(plan.size);
		await expect.poll(() => downloads.length).toBe(2);
		expect(downloads.some((name) => name.includes('legende'))).toBe(true);

		// Un élément mène à l'URL fournie par l'appelant.
		await viewPin.click();
		await expect(page.getByTestId('location-tree')).toBeVisible();
	});

	test('zoom à deux doigts : le plan grandit sous les doigts, sans déplacer d’élément', async ({
		page,
		context,
		loginAs,
		isMobile,
		browserName
	}) => {
		test.skip(!isMobile || browserName !== 'chromium', 'Gestes tactiles simulés par Chromium');
		await loginAs('venueManager');
		await page.goto(GENERAL_MAP);
		await expect(pin(page, 3)).toBeVisible();
		await page.getByTestId('map-viewport').scrollIntoViewIfNeeded();
		await expect(page.getByTestId('map-zoom')).toHaveText('100 %');
		const before = await position(pin(page, 3));
		const box = await page.getByTestId('map-viewport').boundingBox();
		const start = await pin(page, 3).boundingBox();
		if (!box || !start) throw new Error('Plan introuvable.');

		// Le premier doigt se pose sur un élément : le pincement ne doit pas le déplacer.
		const first = { x: start.x + start.width / 2, y: start.y + start.height / 2, id: 1 };
		const side = first.x < box.x + box.width / 2 ? 1 : -1;
		const session = await context.newCDPSession(page);
		const touch = (type: string, touchPoints: object[]) =>
			session.send('Input.dispatchTouchEvent', { type, touchPoints } as never);
		const second = (gap: number) => ({ x: first.x + side * gap, y: first.y, id: 2 });
		await touch('touchStart', [first]);
		await touch('touchStart', [first, second(50)]);
		for (const gap of [70, 90, 110]) await touch('touchMove', [first, second(gap)]);
		await touch('touchEnd', []);

		await expect(page.getByTestId('map-zoom')).toHaveText('220 %');
		await saved(page);
		const after = await position(pin(page, 3));
		expect(after.x).toBeCloseTo(before.x, 3);
		expect(after.y).toBeCloseTo(before.y, 3);
		await expectNoHorizontalScroll(page);
		// Les boutons repartent d'un palier.
		await page.getByTestId('map-zoom-out').click();
		await expect(page.getByTestId('map-zoom')).toHaveText('200 %');
	});

	test('dépendances : suppression d’emplacement, dépublication et suppression de plan refusées, en nommant ce qui bloque', async ({
		page,
		loginAs,
		a11y
	}) => {
		await loginAs('venueManager');
		await page.goto(`${VENUE_A}/locations`);
		await treeItem(page, 'Salle bleue').click();
		await page.getByTestId('location-delete').click();
		await modalPrimary(page).click();
		const notice = page.getByTestId('blocked-notice');
		await expect(notice).toContainText('« Salle bleue » ne peut pas être supprimé');
		await expect(notice).toContainText('Festival du jeu — samedi 10:00–12:00');
		await expect(notice).toContainText('2 autres éléments');
		await expect(treeItem(page, 'Salle bleue')).toBeVisible();
		await a11y.check();

		// Sans dépendance : supprimé, au clavier.
		await treeItem(page, 'Salle verte').click();
		await page.keyboard.press('Delete');
		await modalPrimary(page).click();
		await expect(treeItem(page, 'Salle verte')).toHaveCount(0);

		// Plan affiché par un évènement : ni dépubliable, ni supprimable.
		await page.goto(GENERAL_MAP);
		await expect(pin(page, 4)).toBeVisible();
		await page.getByTestId('map-unpublish').click();
		await expect(page.getByTestId('blocked-notice')).toContainText('Festival du jeu');
		await expect(page.getByTestId('map-state')).toContainText('Publié');

		await page.goto(`${VENUE_A}/maps`);
		const card = page.locator('[data-testid="map-card"][data-name="Plan général"]');
		await card.getByTestId('map-delete').click();
		await modalPrimary(page).click();
		await expect(page.getByTestId('blocked-notice')).toContainText('Festival du jeu');
		await expect(card).toBeVisible();

		// Duplication : la copie est un brouillon.
		await card.getByTestId('map-duplicate').click();
		await page.locator('#map-copy-name').fill('Plan général bis');
		await modalPrimary(page).click();
		const copy = page.locator('[data-testid="map-card"][data-name="Plan général bis"]');
		await expect(copy).toContainText('Brouillon');
		await expect(copy).toContainText('4 éléments');
		await a11y.check();
	});

	test('verrou optimiste : une modification concurrente est signalée et le plan rechargé', async ({
		page,
		loginAs,
		venues
	}) => {
		await loginAs('venueManager');
		await page.goto(GENERAL_MAP);
		await expect(pin(page, 3)).toBeVisible();
		const before = await position(pin(page, 3));
		const element = venues.elements.find(
			(candidate) => candidate.mapId === SIM_IDS.generalMap && candidate.number === 3
		);
		if (!element) throw new Error('Élément 3 introuvable.');
		venues.touchElement(element.id);

		await pin(page, 3).focus();
		await page.keyboard.press('ArrowRight');
		await expect(toast(page, 'modifié par quelqu’un d’autre')).toBeVisible();
		await saved(page);
		// Rechargé : la position est celle du serveur.
		expect((await position(pin(page, 3))).x).toBeCloseTo(before.x, 3);
	});

	test('gestionnaires et organisateurs : invitation, retrait avec ré-authentification', async ({
		page,
		loginAs,
		a11y
	}) => {
		await loginAs('venueManager');
		await page.goto(`${VENUE_A}/managers`);
		const members = page.getByTestId('member');
		await expect(members).toHaveCount(2);
		await a11y.check();

		// Retrait : confirmation, puis mot de passe redemandé (SEC-24).
		await members.filter({ hasText: 'Camille' }).getByTestId('member-remove').click();
		await modalPrimary(page).click();
		const reauth = page.getByTestId('reauth-modal');
		await expect(reauth).toBeVisible();
		await page.locator('#reauth-password').fill(PASSWORD);
		await modalPrimary(page).click();
		await expect(members).toHaveCount(1);

		// Dernier gestionnaire : le retrait est refusé.
		await members.first().getByTestId('member-remove').click();
		await modalPrimary(page).click();
		await expect(toast(page, 'dernier gestionnaire')).toBeVisible();
		await expect(members).toHaveCount(1);

		// Invitation par l'opération générique.
		await page.locator('input[name="email"]').fill('nouvelle@simulation.invalid');
		await page.getByTestId('form-submit').click();
		const invitations = page.getByTestId('invitation');
		await expect(invitations).toHaveCount(2);
		await invitations
			.filter({ hasText: 'nouvelle@simulation.invalid' })
			.getByTestId('invitation-revoke')
			.click();
		await modalPrimary(page).click();
		await expect(invitations).toHaveCount(1);

		// Organisateurs autorisés.
		await page.getByTestId('venue-nav').getByRole('link', { name: 'Organisateurs' }).click();
		// La page précédente affiche aussi une seule personne : attendre d'abord la nouvelle page.
		await expect(page).toHaveURL(/\/organizers$/);
		await expect(page.getByTestId('member')).toHaveCount(1);
		await page.locator('input[name="email"]').fill('orga@simulation.invalid');
		await page.getByTestId('form-submit').click();
		await expect(page.getByTestId('invitation')).toHaveCount(1);
		await expectNoHorizontalScroll(page);
		await a11y.check();

		// Journal du lieu.
		await page.getByTestId('venue-nav').getByRole('link', { name: 'Journal' }).click();
		await expect(page.getByTestId('venue-journal')).toContainText('Gestionnaire retiré');
	});

	test('informations du lieu : enregistrement, évènements accueillis, suppression refusée', async ({
		page,
		loginAs,
		a11y
	}) => {
		await loginAs('venueManager');
		await page.goto(VENUES);
		await expect(page.getByTestId('venue-card')).toHaveCount(1);
		await expect(page.getByTestId('venue-create')).toHaveCount(0);
		await expectNoHorizontalScroll(page);
		await a11y.check();
		await page.getByTestId('venue-card').click();
		await expect(title(page)).toHaveText('Maison des associations');

		await page.locator('textarea[name="accessibilityInfo"]').fill('Entrée de plain-pied.');
		await page.getByTestId('form-submit').click();
		await expect(toast(page, 'est enregistré')).toBeVisible();

		const hosted = page.getByTestId('hosted-events');
		await expect(hosted).toContainText('Festival du jeu');
		await expect(hosted).toContainText('Un évènement non publié');

		await page.getByTestId('venue-delete').click();
		await modalPrimary(page).click();
		await expect(page.getByTestId('blocked-notice')).toContainText('ne peut pas être supprimé');
		await expectNoHorizontalScroll(page);
		await a11y.check();
	});
});

test.describe('droits', () => {
	test('gestionnaire d’un autre lieu : le lieu n’existe pas pour lui', async ({
		page,
		loginAs
	}) => {
		await loginAs('venueManager');
		for (const path of ['', '/locations', '/maps', '/managers']) {
			await page.goto(`${VENUES}/${SIM_IDS.venueB}${path}`);
			await expect(page.getByTestId('error-state')).toBeVisible();
			await expect(page.getByTestId('venue-nav')).toHaveCount(0);
			await expect(page.getByText('Gymnase du Nord')).toHaveCount(0);
		}
		// Il ne peut pas non plus créer de lieu.
		await page.goto(`${VENUES}/new`);
		await expect(page.getByTestId('access-denied')).toBeVisible();
	});

	test('simple participant : accès refusé, aucune lecture émise', async ({
		page,
		loginAs,
		api
	}) => {
		await loginAs('participant');
		for (const path of [VENUES, `${VENUES}/new`, VENUE_A, `${VENUE_A}/locations`, GENERAL_MAP]) {
			api.clear();
			await page.goto(path);
			await expect(page.getByTestId('access-denied')).toBeVisible();
			expect(
				api.requests.filter((request) => /\/api\/(venues|maps|locations)/.test(request.path))
			).toEqual([]);
		}
	});

	test('l’API refuse aussi : un participant qui force la lecture reçoit 404', async ({
		page,
		loginAs
	}) => {
		await loginAs('participant');
		await page.goto('/fr');
		const statuses = await page.evaluate(
			async (paths) =>
				Promise.all(
					paths.map(async (path) => (await fetch(path, { credentials: 'include' })).status)
				),
			[`/api/venues/${SIM_IDS.venueA}`, `/api/maps/${SIM_IDS.generalMap}/elements`]
		);
		expect(statuses).toEqual([404, 404]);
	});
});

test.describe('hors ligne', () => {
	test('lecture possible, écritures désactivées', async ({
		page,
		loginAs,
		network,
		api,
		browserName
	}) => {
		test.skip(browserName === 'webkit', 'Service worker bloqué sous WebKit (fixture du socle).');
		await loginAs('venueManager', { personalDevice: true, returnTo: VENUES });
		// Pages vues en ligne : elles entrent dans le cache du compte.
		await page.getByTestId('venue-card').click();
		await expect(title(page)).toHaveText('Maison des associations');
		await page.getByTestId('venue-nav').getByRole('link', { name: 'Agencement' }).click();
		await expect(treeItem(page, 'Grande salle')).toBeVisible();
		await page.getByTestId('venue-nav').getByRole('link', { name: 'Plans' }).click();
		await page.locator('[data-name="Plan général"]').getByTestId('map-open').click();
		await expect(pin(page, 4)).toBeVisible();
		await page.getByTestId('map-preview').click();
		await expect(page.getByTestId('map-view').getByTestId('map-pin')).toHaveCount(4);
		await waitForServiceWorker(page);

		await network.goOffline();
		api.clear();
		await page.reload();

		// Lecture : le plan, son image et sa légende viennent du cache.
		const view = page.getByTestId('map-view');
		await expect(view.getByTestId('map-pin')).toHaveCount(4);
		await expect(view.getByTestId('map-legend-entry')).toHaveCount(4);
		await expect
			.poll(() => view.locator('img').evaluate((image) => (image as HTMLImageElement).naturalWidth))
			.toBeGreaterThan(0);
		await expect(page.getByTestId('offline-banner')).toBeVisible();

		// Éditeur : lisible, toutes les écritures désactivées.
		await page.getByRole('link', { name: 'Revenir à l’éditeur' }).click();
		await expect(pin(page, 4)).toBeVisible();
		for (const testid of ['map-unpublish', 'map-renumber', 'map-settings']) {
			await expect(page.getByTestId(testid)).toBeDisabled();
		}
		await expect(page.getByTestId('map-place-marker').first()).toBeDisabled();
		await pin(page, 1).click();
		await expect(page.getByTestId('map-number-input')).toBeDisabled();
		await expect(page.getByTestId('map-number-apply')).toBeDisabled();
		await expect(page.getByTestId('map-element-remove')).toBeDisabled();
		// Le clavier ne déplace rien non plus.
		const before = await position(pin(page, 1));
		await pin(page, 1).focus();
		await page.keyboard.press('ArrowRight');
		expect(await position(pin(page, 1))).toEqual(before);

		// Agencement : lisible, ajout et suppression désactivés.
		await page.getByTestId('venue-nav').getByRole('link', { name: 'Agencement' }).click();
		await expect(treeItem(page, 'Grande salle')).toBeVisible();
		await expect(page.getByTestId('location-add-floor')).toBeDisabled();
		await treeItem(page, 'Grande salle').click();
		await expect(page.getByTestId('location-delete')).toBeDisabled();
		await expect(page.getByTestId('location-up')).toBeDisabled();

		expect(api.offlineWrites()).toEqual([]);
	});
});
