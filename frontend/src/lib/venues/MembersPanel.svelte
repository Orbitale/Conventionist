<script lang="ts">
	/**
	 * Gestionnaires (FS LIEU-07) ou organisateurs autorisés (LIEU-11) d'un lieu. Ajouter ou retirer un
	 * gestionnaire exige la ré-authentification (SEC-24).
	 */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		listVenueAuthorizedOrganizers,
		listVenueManagers,
		removeVenueAuthorizedOrganizer,
		removeVenueManager
	} from '#lib/api/generated/endpoints/venue/venue.ts';
	import type { VenueMemberJsonld } from '#lib/api/generated/model/index.ts';
	import PeoplePanel from '#lib/invitations/PeoplePanel.svelte';
	import { collection } from '#lib/ui/list/hydra.ts';
	import { notifyVenueError } from './errors.ts';
	import { VENUE_INVITATION_TYPES, type VenueMemberKind } from './invitations.ts';

	let { venueId, venueName, kind }: { venueId: string; venueName: string; kind: VenueMemberKind } =
		$props();

	const t = (key: string, values?: Record<string, string>) =>
		$_(`venues.members.${kind}.${key}`, values ? { values } : undefined);
	const load = async () => {
		const list = kind === 'manager' ? listVenueManagers : listVenueAuthorizedOrganizers;
		const data = await api(list(venueId, { itemsPerPage: 100 }));
		return collection<VenueMemberJsonld>(data).member.map((member) => ({
			id: member.id,
			name: member.displayName,
			email: member.email,
			since: member.addedAt
		}));
	};
</script>

<PeoplePanel
	type={VENUE_INVITATION_TYPES[kind]}
	targetId={venueId}
	{load}
	texts={{
		intro: t('intro'),
		listTitle: t('listTitle'),
		empty: t('empty'),
		inviteTitle: t('inviteTitle'),
		inviteHelp: $_('venues.members.inviteHelp')
	}}
	removal={({ name }) => ({
		title: t('removeTitle', { name }),
		message: t('removeText', { name, venue: venueName }),
		done: t('removed', { name })
	})}
	remove={({ id }) =>
		kind === 'manager' ? api(removeVenueManager(id)) : api(removeVenueAuthorizedOrganizer(id))}
	notifyError={notifyVenueError}
/>
