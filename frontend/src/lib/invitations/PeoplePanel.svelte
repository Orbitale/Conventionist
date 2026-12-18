<script lang="ts" module>
	export type Person = {
		id: string;
		name: string;
		/** Coordonnées, si le demandeur peut les lire. */
		email?: string;
		/** Date d'ajout (ISO). */
		since?: string;
		/** Libellé du retrait quand « Retirer » ne convient pas (« Me retirer »). */
		removeLabel?: string;
		/** Explication affichée À LA PLACE du bouton : cette personne ne peut pas être retirée. */
		locked?: string;
	};

	/** Textes propres au rôle, déjà traduits ; le reste est commun (`people.*`). */
	export type PeopleTexts = {
		intro?: string;
		/** Titre de la liste ; absent si la page en porte déjà un. */
		listTitle?: string;
		empty: string;
		inviteTitle: string;
		inviteHelp: string;
	};
</script>

<script lang="ts" generics="P extends Person">
	/**
	 * Personnes ayant un rôle sur un objet (FS ROL-04) : liste, retrait confirmé, invitation par
	 * adresse e-mail, invitations en attente et leur annulation, confirmée elle aussi. Sert aux
	 * gestionnaires de lieu et d'évènement, organisateurs autorisés, responsables d'équipe, animateurs.
	 */
	import { _, locale } from 'svelte-i18n';
	import { isEmail } from '#lib/account/password.ts';
	import { api } from '#lib/api/errors.ts';
	import {
		invite,
		listPendingInvitations,
		revokeInvitation
	} from '#lib/api/generated/endpoints/pending-invitation/pending-invitation.ts';
	import type { PendingInvitationJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { formatDate } from '#lib/i18n/format.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import { withReauthentication } from '#lib/session/reauth.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { confirm, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { collection } from '#lib/ui/list/hydra.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	let {
		type,
		targetId,
		load,
		texts,
		removal,
		remove,
		onremoved = undefined,
		notifyError,
		submitting = (send) => send(),
		headingLevel = 2
	}: {
		/** Type d'invitation de l'API (`event_manager`, `team_lead`…). */
		type: string;
		targetId: string;
		load: () => Promise<P[]>;
		texts: PeopleTexts;
		/** Textes du retrait d'une personne : question, conséquence, confirmation affichée ensuite. */
		removal: (person: P) => { title: string; message: string; done: string };
		remove: (person: P) => Promise<unknown>;
		/** Suite d'un retrait ; par défaut, la liste est relue. */
		onremoved?: (person: P) => void | Promise<void>;
		/** Notifie une erreur avec les textes du domaine. */
		notifyError: (error: unknown) => void;
		/** Traduit les refus de l'API pour le formulaire. */
		submitting?: <T>(send: () => Promise<T>) => Promise<T>;
		headingLevel?: 2 | 3;
	} = $props();

	const uid = $props.id();
	const date = (value: string) => formatDate(value, $locale ?? DEFAULT_LOCALE);

	const people = createQuery(() => load());
	const pending = createQuery(() => api(listPendingInvitations({ type, targetId })));

	const form = createForm({
		initial: { email: '' },
		validate: ({ email }) => ({
			email: isEmail(email) ? undefined : $_('people.emailInvalid')
		}),
		submit: ({ email }) =>
			submitting(() =>
				withReauthentication(() => api(invite({ type, targetId, email: email.trim() })))
			),
		onSuccess: async (_result, { email }) => {
			// Même message que le compte existe ou non (ROL-04).
			notifySuccess($_('people.invited', { values: { email: email.trim() } }));
			form.reset({ email: '' });
			await pending.reload();
		}
	});

	async function removePerson(person: P) {
		const { title, message, done } = removal(person);
		const confirmLabel = person.removeLabel ?? $_('people.remove');
		if (!(await confirm({ title, message, danger: true, confirmLabel }))) return;
		try {
			await withReauthentication(() => remove(person));
			notifySuccess(done);
			await (onremoved ? onremoved(person) : people.reload());
		} catch (error) {
			notifyError(error);
		}
	}

	async function revoke({ id, email }: PendingInvitationJsonld) {
		const confirmed = await confirm({
			title: $_('people.revokeTitle', { values: { email } }),
			message: $_('people.revokeText'),
			danger: true,
			confirmLabel: $_('people.revoke')
		});
		if (!confirmed) return;
		try {
			await withReauthentication(() => api(revokeInvitation(id)));
			notifySuccess($_('people.revoked', { values: { email } }));
			await pending.reload();
		} catch (error) {
			notifyError(error);
		}
	}
</script>

{#snippet heading(id: string, text: string)}
	<svelte:element this={`h${headingLevel}`} id="{uid}-{id}" class="heading">{text}</svelte:element>
{/snippet}

{#snippet list()}
	<QueryView query={people} isEmpty={(all) => all.length === 0} emptyTitle={texts.empty}>
		{#snippet children(all)}
			<ul data-testid="members-list">
				{#each all as person (person.id)}
					<li data-testid="member" data-email={person.email}>
						<div class="who">
							<strong>{person.name}</strong>
							{#if person.email}<span>{person.email}</span>{/if}
							{#if person.since}
								<span class="meta">
									{$_('people.since', { values: { date: date(person.since) } })}
								</span>
							{/if}
							{#if person.locked}<span class="meta">{person.locked}</span>{/if}
						</div>
						{#if !person.locked}
							<ActionButton
								kind="danger-tertiary"
								size="small"
								onclick={() => void removePerson(person)}
								testid="member-remove"
							>
								{person.removeLabel ?? $_('people.remove')}<span class="bx--visually-hidden">
									&nbsp;: {person.name}
								</span>
							</ActionButton>
						{/if}
					</li>
				{/each}
			</ul>
		{/snippet}
	</QueryView>
{/snippet}

{#if texts.intro}<p class="hint">{texts.intro}</p>{/if}

{#if texts.listTitle}
	<section aria-labelledby="{uid}-list">
		{@render heading('list', texts.listTitle)}
		{@render list()}
	</section>
{:else}
	{@render list()}
{/if}

<section aria-labelledby="{uid}-invite">
	{@render heading('invite', texts.inviteTitle)}
	<p class="hint">{texts.inviteHelp}</p>
	<Form {form} label={texts.inviteTitle} submitLabel={$_('people.invite')} guard={false}>
		<TextField
			{form}
			name="email"
			type="email"
			label={$_('people.email')}
			autocomplete="off"
			maxlength={LIMITS.email}
			required
		/>
	</Form>
</section>

<section aria-labelledby="{uid}-pending">
	{@render heading('pending', $_('people.pendingTitle'))}
	<QueryView
		query={pending}
		isEmpty={(data) => collection(data).member.length === 0}
		emptyTitle={$_('people.pendingEmpty')}
	>
		{#snippet children(data)}
			<ul data-testid="invitations-list">
				{#each collection<PendingInvitationJsonld>(data).member as invitation (invitation.id)}
					<li data-testid="invitation" data-email={invitation.email}>
						<div class="who">
							<strong>{invitation.email}</strong>
							<span class="meta">
								{$_('people.expires', { values: { date: date(invitation.expiresAt) } })}
							</span>
						</div>
						<ActionButton
							kind="danger-tertiary"
							size="small"
							onclick={() => void revoke(invitation)}
							testid="invitation-revoke"
						>
							{$_('people.revoke')}<span class="bx--visually-hidden">
								&nbsp;: {invitation.email}
							</span>
						</ActionButton>
					</li>
				{/each}
			</ul>
		{/snippet}
	</QueryView>
</section>

<style>
	section {
		margin-block: 2rem;
	}
	.heading {
		margin-bottom: 0.75rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	h3.heading {
		font-size: 1rem;
	}
	.hint {
		max-width: 44rem;
		margin-bottom: 1rem;
		color: var(--cds-text-secondary, #525252);
	}
	ul {
		max-width: 44rem;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1rem;
		align-items: center;
		justify-content: space-between;
		padding: 0.75rem 1rem;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
		background: var(--cds-layer-01, #f4f4f4);
	}
	.who {
		display: flex;
		flex-direction: column;
		min-width: 0;
		overflow-wrap: anywhere;
	}
	.meta {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.75rem;
	}
</style>
