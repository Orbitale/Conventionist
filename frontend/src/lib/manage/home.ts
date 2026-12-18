/** Accueil de l'organisation : ce qui attend une action, évènement par évènement. Fonctions pures. */
import type {
	EventSummaryForManagerJsonld,
	MyVolunteerTeamJsonld
} from '#lib/api/generated/model/index.ts';

/** `label` : clé de traduction ; `count` : valeur de `{count}`. */
export type HomeAction = { label: string; count: number; to: string };
export type HomeTodo = { id: string; title: string; context?: string; actions: HomeAction[] };

type EventLike = Pick<
	EventSummaryForManagerJsonld,
	| 'id'
	| 'name'
	| 'status'
	| 'finished'
	| 'schedulePublished'
	| 'pendingProposals'
	| 'openRequests'
	| 'pendingVolunteers'
	| 'understaffedShifts'
>;

/** Évènements en cours, à venir ou en préparation : ni terminés, ni archivés. */
export const isCurrent = (event: Pick<EventLike, 'status' | 'finished'>): boolean =>
	event.status !== 'archived' && !event.finished;

function eventTodo(event: EventLike): HomeTodo {
	const base = `/manage/events/${event.id}`;
	const actions: HomeAction[] = [
		{ label: 'events.pending.pendingProposals', count: event.pendingProposals, to: '/proposals' },
		// Demandes de plusieurs natures (annulations, activités, bénévoles) : le tableau de bord les détaille.
		{ label: 'events.pending.openRequests', count: event.openRequests, to: '' },
		{
			label: 'events.pending.pendingVolunteers',
			count: event.pendingVolunteers,
			to: '/volunteers/people'
		},
		{
			label: 'events.pending.understaffedShifts',
			count: event.understaffedShifts,
			to: '/volunteers'
		},
		{
			label: 'manage.home.publishEvent',
			count: event.status === 'draft' ? 1 : 0,
			to: '/settings/publication'
		},
		{
			label: 'manage.home.publishSchedule',
			count: event.status === 'published' && !event.schedulePublished ? 1 : 0,
			to: '/settings/publication'
		}
	];
	return {
		id: event.id,
		title: event.name,
		actions: actions
			.filter(({ count }) => count > 0)
			.map((item) => ({ ...item, to: base + item.to }))
	};
}

function teamTodo(team: MyVolunteerTeamJsonld): HomeTodo {
	const base = `/manage/events/${team.eventId}/volunteers`;
	return {
		id: team.id,
		title: team.name,
		context: team.eventName,
		actions: [
			{ label: 'manage.home.wishes', count: team.pendingWishes, to: `${base}/wishes` },
			{ label: 'events.pending.understaffedShifts', count: team.understaffedShifts, to: base }
		].filter(({ count }) => count > 0)
	};
}

/** Une équipe d'un évènement déjà géré par le compte n'est pas comptée deux fois. */
export function homeTodos(
	events: readonly EventLike[],
	teams: readonly MyVolunteerTeamJsonld[]
): HomeTodo[] {
	const managed = new Set(events.map(({ id }) => id));
	return [
		...events.filter(isCurrent).map(eventTodo),
		...teams.filter((team) => !team.finished && !managed.has(team.eventId)).map(teamTodo)
	].filter(({ actions }) => actions.length > 0);
}
