import { render, screen } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { get } from 'svelte/store';
import { afterEach, describe, expect, it } from 'vitest';
import { locale } from '#lib/i18n/index.ts';
import LocaleMenu from './LocaleMenu.svelte';

describe('LocaleMenu (PUB-003)', () => {
	afterEach(() => locale.set('fr'));

	it('marks the current locale and links the others to the localised page', async () => {
		const user = userEvent.setup();
		render(LocaleMenu, { hrefFor: (code: string) => `/${code}/page` });
		await user.click(screen.getByRole('button', { name: 'Langue' }));
		const current = screen.getAllByText('Français').find((e) => e.getAttribute('aria-current'));
		expect(current).toHaveAttribute('lang', 'fr');
		const english = screen.getByRole('link', { name: 'English' });
		expect(english).toHaveAttribute('href', '/en/page');
		expect(english).toHaveAttribute('hreflang', 'en');
	});

	it('leaves the locale to the page of the link, but remembers the choice (QUIRKS-2 N-01)', async () => {
		const user = userEvent.setup();
		render(LocaleMenu, { hrefFor: (code: string) => `/${code}/page` });
		await user.click(screen.getByRole('button', { name: 'Langue' }));
		const english = screen.getByRole('link', { name: 'English' });
		// jsdom does not navigate: the click alone must not translate the current page.
		english.addEventListener('click', (event) => event.preventDefault());
		await user.click(english);
		expect(get(locale)).toBe('fr');
		expect(localStorage.getItem('conventionist:locale-choice')).toBe('en');
		localStorage.clear();
	});

	it('switches the locale in place without hrefFor (backoffice)', async () => {
		const user = userEvent.setup();
		render(LocaleMenu);
		await user.click(screen.getByRole('button', { name: 'Langue' }));
		await user.click(screen.getByRole('button', { name: 'English' }));
		expect(get(locale)).toBe('en');
		expect(screen.getByRole('button', { name: 'Language' })).toHaveTextContent('English');
	});
});
