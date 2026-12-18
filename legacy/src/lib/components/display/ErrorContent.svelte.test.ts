import { render, screen } from '@testing-library/svelte';
import { describe, expect, it, vi } from 'vitest';
import ErrorContent from './ErrorContent.svelte';

const state = vi.hoisted(() => ({ status: 404 }));

vi.mock('$app/state', () => ({
	page: {
		get status() {
			return state.status;
		},
		url: new URL('http://localhost/evenement/nope')
	}
}));

describe('ErrorContent (QUIRKS-2 N-10)', () => {
	it('uses the "not found" wording of the pages for a 404', () => {
		state.status = 404;
		render(ErrorContent);
		expect(screen.getByRole('heading', { name: 'Introuvable' })).toBeInTheDocument();
		expect(screen.getByRole('link', { name: /Retour/ })).toHaveAttribute('href', '/fr');
	});

	it('reports other errors as internal errors', () => {
		state.status = 500;
		render(ErrorContent);
		expect(screen.getByText('500')).toBeInTheDocument();
		expect(screen.queryByRole('heading', { name: 'Introuvable' })).not.toBeInTheDocument();
	});
});
