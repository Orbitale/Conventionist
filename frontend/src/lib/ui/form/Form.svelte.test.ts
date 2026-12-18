import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { render } from 'vitest-browser-svelte';
import { page, userEvent } from 'vitest/browser';
import { errorFromResponse } from '#lib/api/errors.ts';
import { setupI18n } from '#lib/i18n/index.ts';
import { resetNetworkForTests } from '#lib/offline/network.svelte.ts';
import FormHarness from '../testing/FormHarness.svelte';
import type { FormController } from './form.svelte.ts';

type Values = { name: string; capacity: number | null; version: number };

const violations = (list: Array<{ propertyPath: string; code?: string; message: string }>) =>
	errorFromResponse(422, { status: 422, violations: list });

async function mount(submit: (values: Values) => Promise<unknown>, onreload?: () => void) {
	let form!: FormController<Values>;
	await render(FormHarness, { submit, onreload, onready: (ready) => (form = ready) });
	return { form, name: page.getByLabelText('Nom'), capacity: page.getByLabelText(/Capacité/) };
}

beforeEach(() => {
	resetNetworkForTests();
	setupI18n('fr');
});
afterEach(() => resetNetworkForTests());

describe('Form (FS P-4, A11Y-04, RT-04, HL-04)', () => {
	it('chaque champ a un libellé visible, une aide, et « facultatif » s’il l’est', async () => {
		const { name } = await mount(async () => undefined);

		await expect.element(name).toBeVisible();
		await expect.element(page.getByText('Nom affiché au public.')).toBeVisible();
		await expect.element(page.getByLabelText('Capacité (facultatif)')).toBeVisible();
		await expect.element(name).toHaveAttribute('required');
	});

	it('envoie les valeurs saisies ; le formulaire n’est plus « modifié » après succès', async () => {
		const sent: Values[] = [];
		const { form, name } = await mount(async (values) => void sent.push(values));

		await name.fill('Grande salle');
		expect(form.dirty).toBe(true);
		await page.getByTestId('form-submit').click();

		await expect.poll(() => sent).toEqual([{ name: 'Grande salle', capacity: 10, version: 1 }]);
		await expect.poll(() => form.dirty).toBe(false);
		await expect.element(page.getByTestId('form-error-summary')).not.toBeInTheDocument();
	});

	it('422 : chaque violation est rattachée à son champ, annoncée et reliée (aria-describedby)', async () => {
		const { form, name } = await mount(async () => {
			throw violations([
				{ propertyPath: 'name', code: 'is_blank', message: 'This value should not be blank.' },
				{ propertyPath: 'capacity', code: 'code_inconnu', message: 'Trop de monde.' },
				{ propertyPath: 'floor.plan', message: 'Plan manquant.' }
			]);
		});

		await name.fill('x');
		await page.getByTestId('form-submit').click();

		const summary = page.getByTestId('form-error-summary');
		// Message traduit à partir du code stable, message du serveur en secours.
		await expect
			.poll(() => summary.query()?.textContent ?? '')
			.toMatch(/Nom : Ce champ est obligatoire\./);
		await expect
			.poll(() => summary.query()?.textContent ?? '')
			.toMatch(/Capacité : Trop de monde\./);
		// Violation sans champ à l'écran : visible quand même, dans le récapitulatif.
		await expect
			.poll(() => summary.query()?.textContent ?? '')
			.toMatch(/floor\.plan : Plan manquant\./);
		await expect
			.poll(() => summary.query()?.textContent ?? '')
			.toMatch(/3 erreurs sont à corriger/);

		await expect.element(name).toHaveAttribute('aria-invalid', 'true');
		const describedBy = name.element().getAttribute('aria-describedby') ?? '';
		const described = describedBy
			.split(' ')
			.map((id) => document.getElementById(id)?.textContent ?? '')
			.join(' ');
		expect(described).toContain('Ce champ est obligatoire.');
		// La saisie est conservée.
		expect(form.values.name).toBe('x');
		await expect.element(name).toHaveValue('x');
	});

	it('après un envoi refusé, le récapitulatif reçoit le focus ; ses liens mènent au champ', async () => {
		const { name } = await mount(async () => {
			throw violations([{ propertyPath: 'name', code: 'is_blank', message: 'x' }]);
		});

		await page.getByTestId('form-submit').click();

		const summary = page.getByTestId('form-error-summary');
		await expect.element(summary).toHaveFocus();
		await expect.element(summary).toHaveAttribute('role', 'alert');

		await summary.getByRole('link').click();
		await expect.element(name).toHaveFocus();
	});

	it('le focus revient au récapitulatif à CHAQUE envoi refusé', async () => {
		const { name } = await mount(async () => {
			throw violations([{ propertyPath: 'name', code: 'is_blank', message: 'x' }]);
		});

		await page.getByTestId('form-submit').click();
		await expect.element(page.getByTestId('form-error-summary')).toHaveFocus();
		await name.fill('encore');
		await userEvent.keyboard('{Enter}');

		await expect.element(page.getByTestId('form-error-summary')).toHaveFocus();
	});

	it('la validation côté client bloque l’envoi', async () => {
		let calls = 0;
		const { capacity } = await mount(async () => void (calls += 1));

		await capacity.fill('-5');
		await page.getByTestId('form-submit').click();

		await expect
			.poll(() => page.getByTestId('form-error-summary').query()?.textContent ?? '')
			.toMatch(/Capacité : Capacité négative\./);
		expect(calls).toBe(0);
	});

	it('409 stale_object : avertissement, saisie conservée, rechargement proposé', async () => {
		let reloads = 0;
		const { form, name } = await mount(
			async () => {
				throw errorFromResponse(409, { code: 'stale_object', currentVersion: 2 });
			},
			() => (reloads += 1)
		);

		await name.fill('Ma saisie');
		await page.getByTestId('form-submit').click();

		await expect
			.poll(() => page.getByTestId('form-stale').query()?.textContent ?? '')
			.toMatch(/Cet élément a changé\./);
		await expect.element(name).toHaveValue('Ma saisie');
		expect(form.stale).toBe(true);

		await page.getByTestId('form-stale').getByRole('button').click();
		expect(reloads).toBe(1);

		form.reset({ name: 'Version du serveur', capacity: 20, version: 2 });
		await expect.element(page.getByTestId('form-stale')).not.toBeInTheDocument();
		await expect.element(name).toHaveValue('Version du serveur');
		expect(form.dirty).toBe(false);
	});

	it('une autre erreur (409 métier, 500…) s’affiche sans perdre la saisie', async () => {
		const { name } = await mount(async () => {
			throw errorFromResponse(500, {});
		});

		await name.fill('Ma saisie');
		await page.getByTestId('form-submit').click();

		await expect.element(page.getByTestId('form-error-summary')).toBeVisible();
		await expect.element(name).toHaveValue('Ma saisie');
	});

	it('hors ligne : envoi désactivé avec une explication, et rien n’est tenté', async () => {
		let calls = 0;
		const { form } = await mount(async () => void (calls += 1));

		resetNetworkForTests(false);

		const button = page.getByTestId('form-submit');
		await expect.element(button).toBeDisabled();
		await expect.element(button).toHaveAttribute('aria-describedby', 'offline-write-hint');
		await expect.element(page.getByTestId('form-offline-help')).toBeVisible();

		// Même appelé par programme, l'envoi ne part pas.
		expect(await form.submit()).toBe(false);
		expect(calls).toBe(0);

		resetNetworkForTests(true);
		await expect.element(button).toBeEnabled();
	});
});
