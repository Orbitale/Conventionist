<script lang="ts">
	/** Gestionnaires d'un évènement (FS EVT-08, ROL-04) ; ré-authentification exigée (SEC-24). */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		listEventManagers,
		removeEventManager
	} from '#lib/api/generated/endpoints/event/event.ts';
	import type { EventMemberJsonld } from '#lib/api/generated/model/index.ts';
	import PeoplePanel, { type Person } from '#lib/invitations/PeoplePanel.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { collection } from '#lib/ui/list/hydra.ts';
	import { notifyEventError, submitting } from './errors.ts';
	import { navigate } from './navigate.ts';

	let { eventId, eventName }: { eventId: string; eventName: string } = $props();

	type Manager = Person & { self: boolean };

	let version = $state(0);
	const load = async (): Promise<Manager[]> => {
		void version;
		const data = await api(listEventManagers(eventId, { itemsPerPage: 100 }));
		return collection<EventMemberJsonld>(data).member.map((member) => ({
			id: member.id,
			name: member.displayName,
			email: member.email,
			since: member.addedAt,
			self: member.userId === session.account?.id
		}));
	};
</script>

<PeoplePanel
	type="event_manager"
	targetId={eventId}
	{load}
	texts={{
		intro: $_('events.managers.intro'),
		listTitle: $_('events.managers.listTitle'),
		empty: $_('events.managers.empty'),
		inviteTitle: $_('events.managers.inviteTitle'),
		inviteHelp: $_('events.managers.inviteHelp')
	}}
	removal={({ name, self }) => ({
		title: $_('events.managers.removeTitle', { values: { name } }),
		message: $_(self ? 'events.managers.removeSelf' : 'events.managers.removeText', {
			values: { name, event: eventName }
		}),
		done: $_('events.managers.removed', { values: { name } })
	})}
	remove={({ id }) => api(removeEventManager(id))}
	onremoved={async ({ self }) => {
		if (self && !session.can('instance')) await navigate('/manage/events');
		else version += 1;
	}}
	notifyError={notifyEventError}
	{submitting}
/>
