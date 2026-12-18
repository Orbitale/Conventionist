<script lang="ts">
	/** Animateurs d'une activité (FS PROP-03) : inviter par e-mail, retirer, se retirer soi-même. */
	import { _ } from 'svelte-i18n';
	import { notifyAccountError, submitting } from '#lib/account/errors.ts';
	import { navigate } from '#lib/account/navigate.ts';
	import Section from '#lib/account/Section.svelte';
	import type { MyActivity } from '#lib/account/types.ts';
	import { api } from '#lib/api/errors.ts';
	import { removeActivityHost } from '#lib/api/generated/endpoints/activity/activity.ts';
	import PeoplePanel, { type Person } from '#lib/invitations/PeoplePanel.svelte';

	let { activity, onchanged }: { activity: MyActivity; onchanged: () => Promise<void> } = $props();

	type Host = Person & { displayName: string; self: boolean };

	const hosts = $derived(
		activity.hosts.map(({ id, displayName, self }): Host => {
			if (!self) return { id, displayName, self, name: displayName };
			return {
				id,
				displayName,
				self,
				name: $_('activities.hosts.me', { values: { name: displayName } }),
				removeLabel: $_('activities.hosts.leave'),
				...(activity.hosts.length === 1 ? { locked: $_('activities.hosts.last') } : {})
			};
		})
	);
	const keyOf = ({ self }: Host) => `activities.hosts.${self ? 'leave' : 'remove'}`;
</script>

<Section
	title={$_('activities.hosts.title')}
	intro={$_('activities.hosts.intro')}
	testid="hosts-panel"
>
	<PeoplePanel
		type="co_host"
		targetId={activity.id}
		load={() => Promise.resolve(hosts)}
		texts={{
			empty: $_('activities.hosts.none'),
			inviteTitle: $_('activities.hosts.inviteTitle'),
			inviteHelp: $_('activities.hosts.inviteHelp')
		}}
		removal={(host) => ({
			title: $_(`${keyOf(host)}Title`, { values: { name: host.displayName } }),
			message: $_(`${keyOf(host)}Text`, { values: { activity: activity.name } }),
			done: $_(`${keyOf(host)}Done`, { values: { name: host.displayName } })
		})}
		remove={({ id }) => api(removeActivityHost(id))}
		onremoved={({ self }) => (self ? navigate('/account/activities') : onchanged())}
		notifyError={notifyAccountError}
		submitting={(send) => submitting(send())}
		headingLevel={3}
	/>
</Section>
