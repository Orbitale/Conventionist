import { render, screen, waitFor, within } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { goto } from '$app/navigation';
import { api_call, ApiError } from '#lib/api.ts';
import { confirm } from '#lib/confirm.svelte.ts';
import { setUrl } from '#lib/components/testing/app-state.svelte.ts';
import { ADMIN, PUBLIC_EVENT } from '#lib/components/testing/fixtures.ts';
import { locale } from '#lib/i18n/index.ts';
import { session } from '#lib/stores/session.svelte.ts';
import { toasts } from '#lib/toast.svelte.ts';
import type { MyVolunteering, VolunteerRegistrationPage } from '#lib/types.ts';
import MyVolunteeringPage from './MyVolunteeringPage.svelte';
import VolunteerRegistrationPageComponent from './VolunteerRegistrationPage.svelte';

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	// Anonymous visitors only exist on the web target.
	APP_TARGET: 'web',
	api_call: vi.fn()
}));
vi.mock('#lib/confirm.svelte.ts', () => ({ confirm: vi.fn() }));
vi.mock('$app/navigation', () => ({ goto: vi.fn() }));
vi.mock('$app/state', async () => ({
	page: (await import('#lib/components/testing/app-state.svelte.ts')).page
}));

const EVENT = { ...PUBLIC_EVENT, id: 'e1', slug: 'tdc', name: 'TDC' };

const REGISTRATION: VolunteerRegistrationPage = {
	event: EVENT,
	is_open: true,
	teams: [
		{ id: 't1', name: 'Accueil', description: 'Billetterie et vestiaire.', color: '#0d6efd' },
		{ id: 't2', name: 'Buvette', description: '', color: null }
	],
	application_status: null
};

function mine(overrides: Partial<MyVolunteering> = {}): MyVolunteering {
	return {
		event: EVENT,
		allow_volunteer_registration: true,
		application: {
			id: 'v1',
			event_id: 'e1',
			name: 'Visitor',
			email: 'visitor@test.localhost',
			phone: null,
			skills: [],
			message: '',
			status: 'accepted',
			team_ids: ['t1'],
			teams: [{ id: 't1', name: 'Accueil' }],
			availabilities: [],
			created_at: '2026-01-15T10:30:00',
			updated_at: '2026-01-15T10:30:00'
		},
		assignments: [
			{
				id: 'a1',
				shift_id: 's1',
				status: 'confirmed',
				checked_in_at: null,
				checked_out_at: null,
				no_show: false,
				starts_at: '2026-04-25T08:00:00',
				ends_at: '2026-04-25T11:00:00',
				post_name: 'Billetterie',
				post_instructions: 'Vendre les entrées.',
				team_name: 'Accueil',
				booth_label: null,
				can_withdraw: true
			}
		],
		open_shifts: [
			{
				id: 's2',
				post_id: 'p1',
				post_name: 'Vestiaire',
				post_instructions: '',
				required_skills: [],
				team_id: 't1',
				team_name: 'Accueil',
				team_color: '#0d6efd',
				booth_label: null,
				starts_at: '2026-04-25T11:00:00',
				ends_at: '2026-04-25T14:00:00',
				capacity: 2,
				confirmed_count: 2,
				waitlisted_count: 0,
				fill_status: 'full',
				overlaps: false,
				available: true
			},
			{
				id: 's3',
				post_id: 'p2',
				post_name: 'Prêt de jeux',
				post_instructions: '',
				required_skills: ['Connaissance des jeux'],
				team_id: 't2',
				team_name: 'Ludothèque',
				team_color: null,
				booth_label: null,
				starts_at: '2026-04-25T09:00:00',
				ends_at: '2026-04-25T12:00:00',
				capacity: 2,
				confirmed_count: 0,
				waitlisted_count: 0,
				fill_status: 'understaffed',
				overlaps: true,
				available: true
			}
		],
		planned_minutes: 180,
		worked_minutes: 0,
		...overrides
	};
}

const calls = (command: string) =>
	vi.mocked(api_call).mock.calls.filter(([name]) => name === command);

beforeEach(() => {
	session.user = null;
	session.loaded = true;
	toasts.splice(0);
	vi.mocked(goto).mockReset();
	vi.mocked(api_call).mockReset();
	vi.mocked(confirm).mockReset();
});

afterEach(() => locale.set('fr'));

describe('VolunteerRegistrationPage (V-06, BR-V-07)', () => {
	it('sends the application of an anonymous visitor and explains the account e-mail', async () => {
		const user = userEvent.setup();
		vi.mocked(api_call).mockResolvedValue({ id: 'v9' });
		render(VolunteerRegistrationPageComponent, { slug: 'tdc', initial: REGISTRATION });

		await user.type(await screen.findByLabelText(/^Adresse e-mail/), 'new@example.com');
		await user.type(screen.getByLabelText(/^Nom/), 'Alex');
		await user.type(screen.getByLabelText('Téléphone'), '0600000000');
		await user.click(screen.getByRole('checkbox', { name: /Buvette/ }));
		await user.type(screen.getByLabelText('Compétences'), 'Anglais, , Premiers secours');
		await user.click(screen.getByRole('button', { name: /Ajouter une disponibilité/ }));
		await user.type(screen.getByLabelText('Message'), 'Bonjour');
		await user.click(screen.getByRole('button', { name: 'Envoyer ma candidature' }));

		expect(calls('register_volunteer')[0][1]).toEqual({
			eventId: 'e1',
			locale: 'fr',
			payload: {
				email: 'new@example.com',
				name: 'Alex',
				phone: '0600000000',
				skills: ['Anglais', 'Premiers secours'],
				team_ids: ['t2'],
				availabilities: [{ starts_at: '2026-04-10T08:00:00', ends_at: '2026-04-10T20:00:00' }],
				message: 'Bonjour'
			}
		});
		expect(
			await screen.findByText(/Un compte a été créé avec votre adresse e-mail/)
		).toBeInTheDocument();
		expect(goto).not.toHaveBeenCalled();
	});

	it('shows the violations under their fields', async () => {
		const user = userEvent.setup();
		vi.mocked(api_call).mockRejectedValue(
			new ApiError('validation_failed', 'errors.validation_failed', 422, [
				{ field: 'name', message: 'validators.name_blank' },
				{ field: 'availabilities', message: 'validators.availability_invalid' }
			])
		);
		render(VolunteerRegistrationPageComponent, { slug: 'tdc', initial: REGISTRATION });

		await user.click(await screen.findByRole('button', { name: 'Envoyer ma candidature' }));

		expect(await screen.findByText('Veuillez entrer un nom')).toBeInTheDocument();
		expect(
			screen.getByText(
				'Chaque disponibilité doit avoir un début et une fin valides, le début avant la fin.'
			)
		).toBeInTheDocument();
		expect(screen.getByLabelText(/^Nom/)).toHaveClass('is-invalid');
	});

	it('takes a logged-in user to their volunteer space', async () => {
		const user = userEvent.setup();
		session.user = { ...ADMIN, username: 'visitor', is_admin: false, roles: ['ROLE_USER'] };
		locale.set('en');
		vi.mocked(api_call).mockResolvedValue({ id: 'v9' });
		render(VolunteerRegistrationPageComponent, { slug: 'tdc', initial: REGISTRATION });

		expect(await screen.findByLabelText(/^Name/)).toHaveValue('visitor');
		await user.click(screen.getByRole('button', { name: 'Send my application' }));

		expect(calls('register_volunteer')[0][1]).not.toHaveProperty('payload.email');
		await waitFor(() => expect(goto).toHaveBeenCalledWith('/en/volunteering/tdc/me'));
	});

	it('says when applications are closed or already sent', async () => {
		const { unmount } = render(VolunteerRegistrationPageComponent, {
			slug: 'tdc',
			initial: { ...REGISTRATION, is_open: false }
		});
		expect(
			await screen.findByText(
				'Les candidatures de bénévoles ne sont pas ouvertes pour cet évènement.'
			)
		).toBeInTheDocument();
		expect(screen.queryByRole('form')).toBeNull();
		unmount();

		render(VolunteerRegistrationPageComponent, {
			slug: 'tdc',
			initial: { ...REGISTRATION, application_status: 'pending' }
		});
		expect(
			await screen.findByText(/Vous avez déjà candidaté \(statut : En attente\)/)
		).toBeInTheDocument();
		expect(screen.getByRole('link', { name: 'Mon bénévolat' })).toHaveAttribute(
			'href',
			'/fr/benevolat/tdc/mon-espace'
		);
	});
});

describe('MyVolunteeringPage (V-10, V-15)', () => {
	it('lists the shifts and signs up, on the waiting list when full', async () => {
		const user = userEvent.setup();
		vi.mocked(api_call).mockImplementation(async (command) =>
			command === 'get_my_volunteering' ? mine() : { id: 'a9', status: 'waitlisted' }
		);
		render(MyVolunteeringPage, { slug: 'tdc' });

		const shifts = await screen.findByRole('region', { name: 'Mes créneaux' });
		expect(within(shifts).getByText('Billetterie')).toBeInTheDocument();
		expect(within(shifts).getByText('Vendre les entrées.')).toBeInTheDocument();
		expect(screen.getByText('3 h 00')).toBeInTheDocument();

		const open = screen.getByRole('region', { name: 'Créneaux disponibles' });
		const [vestiaire, pret] = within(open).getAllByRole('listitem');
		expect(within(pret).getByText('Vous avez déjà un créneau à ce moment-là.')).toBeInTheDocument();
		expect(within(pret).getByRole('button', { name: /Prêt de jeux/ })).toBeDisabled();
		const waitlist = within(vestiaire).getByRole('button', { name: /Vestiaire/ });
		expect(waitlist).toHaveTextContent("Liste d'attente");
		await user.click(waitlist);

		expect(calls('sign_up_volunteer_shift')[0][1]).toEqual({ shiftId: 's2' });
		await waitFor(() =>
			expect(toasts.at(-1)?.message).toBe("Vous êtes sur la liste d'attente de ce créneau.")
		);
		expect(calls('get_my_volunteering')).toHaveLength(2);
	});

	it('withdraws from a shift and from the application after a confirmation', async () => {
		const user = userEvent.setup();
		vi.mocked(confirm).mockResolvedValue(true);
		vi.mocked(api_call).mockImplementation(async (command) =>
			command === 'get_my_volunteering' ? mine() : null
		);
		render(MyVolunteeringPage, { slug: 'tdc' });

		await user.click(await screen.findByRole('button', { name: 'Me désister' }));
		expect(confirm).toHaveBeenCalledWith('Vous désister du créneau « Billetterie » ?');
		expect(calls('withdraw_volunteer_shift')[0][1]).toEqual({ assignmentId: 'a1' });

		await user.click(screen.getByRole('button', { name: 'Retirer ma candidature' }));
		expect(calls('withdraw_volunteer_application')[0][1]).toEqual({ volunteerId: 'v1' });
	});

	it('asks anonymous visitors to log in, and offers to apply without an application', async () => {
		setUrl('/fr/benevolat/tdc/mon-espace');
		vi.mocked(api_call).mockRejectedValueOnce(
			new ApiError('unauthenticated', 'errors.unauthenticated', 401)
		);
		const { unmount } = render(MyVolunteeringPage, { slug: 'tdc' });
		expect(
			await screen.findByText('Connectez-vous pour voir votre espace bénévole.')
		).toBeInTheDocument();
		expect(screen.getByRole('link', { name: 'Se connecter' })).toHaveAttribute(
			'href',
			'/connexion?target=%2Ffr%2Fbenevolat%2Ftdc%2Fmon-espace'
		);
		unmount();

		vi.mocked(api_call).mockResolvedValueOnce(
			mine({ application: null, assignments: [], open_shifts: [], planned_minutes: 0 })
		);
		render(MyVolunteeringPage, { slug: 'tdc' });
		expect(
			await screen.findByText(/Vous n'avez pas encore candidaté pour cet évènement/)
		).toBeInTheDocument();
		expect(screen.getByRole('link', { name: 'Devenir bénévole' })).toHaveAttribute(
			'href',
			'/fr/benevolat/tdc'
		);
	});

	it('only lists the open shifts of an accepted application', async () => {
		vi.mocked(api_call).mockResolvedValue(
			mine({
				application: { ...mine().application!, status: 'pending' },
				assignments: [],
				open_shifts: []
			})
		);
		render(MyVolunteeringPage, { slug: 'tdc' });

		expect(
			await screen.findByText("Votre candidature est en cours d'examen par les organisateurs.")
		).toBeInTheDocument();
		expect(screen.queryByRole('region', { name: 'Créneaux disponibles' })).toBeNull();
	});
});
