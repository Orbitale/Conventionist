/** Couleur des états (le texte est `activities.*.status.<état>`). */
import type { Tone } from '#lib/account/StatusTag.svelte';

const TONES: Record<string, Tone> = {
	submitted: 'info',
	shortlisted: 'attention',
	placed: 'success',
	declined: 'error',
	withdrawn: 'neutral',
	open: 'info',
	accepted: 'success',
	planned: 'success',
	cancelled: 'error',
	cancelled_by_organizer: 'error',
	confirmed: 'success',
	pending: 'info',
	pending_confirmation: 'attention',
	assigned: 'success',
	present: 'success',
	done: 'neutral',
	absent: 'error',
	resigned: 'neutral',
	removed: 'neutral'
};

export const toneOf = (status: string): Tone => TONES[status] ?? 'neutral';
