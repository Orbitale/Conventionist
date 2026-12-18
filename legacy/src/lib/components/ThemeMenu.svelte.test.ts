import { render, screen } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it } from 'vitest';
import { setTheme, theme } from '#lib/stores/theme.svelte.ts';
import ThemeMenu from './ThemeMenu.svelte';

describe('ThemeMenu', () => {
	beforeEach(() => {
		localStorage.clear();
		setTheme('auto');
	});

	it('lists the three modes and marks the current one', async () => {
		const user = userEvent.setup();
		render(ThemeMenu);
		const toggle = screen.getByRole('button', { name: 'Thème' });
		expect(toggle).toHaveAttribute('aria-expanded', 'false');
		await user.click(toggle);
		expect(toggle).toHaveAttribute('aria-expanded', 'true');
		expect(screen.getByRole('button', { name: 'Automatique' })).toHaveAttribute(
			'aria-pressed',
			'true'
		);
		expect(screen.getByRole('button', { name: 'Clair' })).toHaveAttribute('aria-pressed', 'false');
		expect(screen.getByRole('button', { name: 'Sombre' })).toBeInTheDocument();
	});

	it('applies, stores and forgets the chosen mode', async () => {
		const user = userEvent.setup();
		render(ThemeMenu);
		await user.click(screen.getByRole('button', { name: 'Thème' }));
		await user.click(screen.getByRole('button', { name: 'Sombre' }));
		expect(theme.mode).toBe('dark');
		expect(document.documentElement).toHaveAttribute('data-bs-theme', 'dark');
		expect(localStorage.getItem('conventionist:theme')).toBe('dark');
		expect(screen.getByRole('button', { name: 'Thème' })).toHaveAttribute('aria-expanded', 'false');

		await user.click(screen.getByRole('button', { name: 'Thème' }));
		await user.click(screen.getByRole('button', { name: 'Automatique' }));
		expect(localStorage.getItem('conventionist:theme')).toBeNull();
	});

	it('closes on Escape', async () => {
		const user = userEvent.setup();
		render(ThemeMenu);
		const toggle = screen.getByRole('button', { name: 'Thème' });
		await user.click(toggle);
		await user.keyboard('{Escape}');
		expect(toggle).toHaveAttribute('aria-expanded', 'false');
	});
});
