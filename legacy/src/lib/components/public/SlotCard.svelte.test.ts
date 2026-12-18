import { render, screen } from '@testing-library/svelte';
import { describe, expect, it } from 'vitest';
import { PUBLIC_EVENT, publicActivity, publicSlot } from '#lib/components/testing/fixtures.ts';
import SlotCard from './SlotCard.svelte';

describe('SlotCard (PUB-004, Q-03)', () => {
	it('offers the registration to an accepted activity', () => {
		render(SlotCard, {
			slot: publicSlot({ accepted_activity: publicActivity() }),
			event: PUBLIC_EVENT
		});
		expect(screen.getByRole('link', { name: /S'inscrire|inscrire/ })).toHaveAttribute(
			'href',
			'/inscription/activite/sa1'
		);
	});

	it('says "registered" instead of offering the registration again', () => {
		render(SlotCard, {
			slot: publicSlot({ accepted_activity: publicActivity({ user_registered: true }) }),
			event: PUBLIC_EVENT
		});
		expect(screen.queryByRole('link')).not.toBeInTheDocument();
		expect(screen.getByText('Vous avez fait votre inscription !')).toBeInTheDocument();
	});

	it('offers nothing when the activity cannot be registered to', () => {
		render(SlotCard, {
			slot: publicSlot({ accepted_activity: publicActivity({ can_be_registered_to: false }) }),
			event: PUBLIC_EVENT
		});
		expect(screen.queryByRole('link')).not.toBeInTheDocument();
	});
});
