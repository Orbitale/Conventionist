<script lang="ts">
	/**
	 * Fiche de compte (FS INST-05) : identité, rôles globaux, objets gérés, et les actions du
	 * super-administrateur — donner ou retirer un rôle (ROL-05, ré-authentification SEC-24),
	 * renvoyer la vérification, forcer une réinitialisation, désactiver ou réactiver (ROL-07),
	 * fermer les sessions. Aucune action n'est proposée sur son propre compte (CPT-09).
	 */
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import {
		disableUser,
		enableUser,
		forceUserPasswordReset,
		getUser,
		grantUserRole,
		resendUserVerification,
		revokeUserRole,
		revokeUserSessions
	} from '#lib/api/generated/endpoints/admin-user-detail/admin-user-detail.ts';
	import type { AdminUserDetailJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { formatDateTime } from '#lib/i18n/format.ts';
	import { instanceErrorText } from '#lib/instance/errors.ts';
	import {
		GLOBAL_ROLES,
		accountStatus,
		superAdminBlockers,
		type GlobalRole
	} from '#lib/instance/users.ts';
	import { withReauthentication } from '#lib/session/reauth.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { confirm, notify, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const id = $derived(page.params.id ?? '');
	const user = createQuery(() => api(getUser(id)));

	const isSelf = $derived(session.account?.id === id);
	const title = $derived(user.data?.displayName ?? $_('instance.user.title'));
	let busy = $state<string>();

	const date = (value: string | null) =>
		value ? formatDateTime(value, $locale ?? 'fr') : $_('instance.users.never');
	const roleName = (role: GlobalRole) => $_(`instance.users.roles.${role}`);

	/**
	 * Exécute une action de la fiche : confirmation qui nomme le compte, ré-authentification si
	 * l'API l'exige, message de succès, relecture de la fiche ; un refus est expliqué.
	 */
	async function run(options: {
		name: string;
		action: () => Promise<unknown>;
		success: string;
		confirmation?: { title: string; message: string; label: string; danger?: boolean };
	}) {
		if (busy) return;
		if (options.confirmation) {
			const confirmed = await confirm({
				title: options.confirmation.title,
				message: options.confirmation.message,
				confirmLabel: options.confirmation.label,
				danger: options.confirmation.danger ?? false
			});
			if (!confirmed) return;
		}
		busy = options.name;
		try {
			await withReauthentication(options.action);
			notifySuccess(options.success);
		} catch (error) {
			notify('error', instanceErrorText(error));
		} finally {
			busy = undefined;
			await user.reload();
		}
	}

	function changeRole(target: AdminUserDetailJsonld, role: GlobalRole, grant: boolean) {
		const values = { name: target.displayName, role: roleName(role) };
		return run({
			name: `${grant ? 'grant' : 'revoke'}-${role}`,
			action: () =>
				api(grant ? grantUserRole(target.id, { role }) : revokeUserRole(target.id, { role })),
			success: $_(
				grant ? 'instance.user.roles.grantedNotice' : 'instance.user.roles.revokedNotice',
				{
					values
				}
			),
			confirmation: {
				title: $_(grant ? 'instance.user.roles.grantTitle' : 'instance.user.roles.revokeTitle', {
					values
				}),
				message: grant
					? $_(
							role === 'ROLE_SUPER_ADMIN'
								? 'instance.user.roles.grantSuperAdminMessage'
								: 'instance.user.roles.grantAdminMessage',
							{ values }
						)
					: $_('instance.user.roles.revokeMessage', { values }),
				label: $_(grant ? 'instance.user.roles.grant' : 'instance.user.roles.revoke', { values }),
				danger: !grant || role === 'ROLE_SUPER_ADMIN'
			}
		});
	}

	const isGranted = (target: AdminUserDetailJsonld, role: GlobalRole) =>
		target.roles.includes(role);
	/** Le rôle de super-administrateur ne peut pas (encore) être donné à ce compte (ROL-05). */
	const isBlocked = (target: AdminUserDetailJsonld, role: GlobalRole) =>
		role === 'ROLE_SUPER_ADMIN' &&
		!isGranted(target, role) &&
		superAdminBlockers(target).length > 0;

	const named = (key: string, target: AdminUserDetailJsonld) =>
		$_(key, { values: { name: target.displayName } });
</script>

<Page
	{title}
	subtitle={user.data ? $_('instance.user.title') : undefined}
	breadcrumb={[
		{ label: $_('instance.title'), to: '/manage/instance' },
		{ label: $_('instance.users.title'), to: '/manage/instance/users' },
		{ label: title }
	]}
>
	<QueryView query={user}>
		{#snippet children(data)}
			{#if isSelf}
				<p class="note" data-testid="user-self">
					<strong>{$_('instance.user.you')}</strong>
					{$_('instance.user.ownAccount')}
				</p>
			{/if}

			<section aria-labelledby="user-identity-title">
				<h2 id="user-identity-title">{$_('instance.user.identity')}</h2>
				<dl class="facts" data-testid="user-identity">
					<div>
						<dt>{$_('instance.user.name')}</dt>
						<dd>{data.displayName}</dd>
					</div>
					<div>
						<dt>{$_('instance.user.email')}</dt>
						<dd>{data.email}</dd>
					</div>
					<div>
						<dt>{$_('instance.user.status')}</dt>
						<dd data-testid="user-status" data-status={accountStatus(data)}>
							{$_(`instance.users.status.${accountStatus(data)}`)}
						</dd>
					</div>
					<div>
						<dt>{$_('instance.user.totp')}</dt>
						<dd>
							{data.totpEnabled ? $_('instance.users.totp.on') : $_('instance.users.totp.off')}
						</dd>
					</div>
					<div>
						<dt>{$_('instance.user.locale')}</dt>
						<dd>
							{$_(`instance.settings.locales.${data.locale}`, { default: data.locale })}
						</dd>
					</div>
					<div>
						<dt>{$_('instance.user.createdAt')}</dt>
						<dd>{date(data.createdAt)}</dd>
					</div>
					<div>
						<dt>{$_('instance.user.lastLogin')}</dt>
						<dd>{date(data.lastLoginAt)}</dd>
					</div>
					<div>
						<dt>{$_('instance.user.sessions')}</dt>
						<dd data-testid="user-sessions">{data.activeSessions}</dd>
					</div>
				</dl>
				<p class="audit-link">
					<AppLink to={`/manage/instance/audit?actor=${data.id}`} class="bx--link">
						{$_('instance.user.auditLink')}
					</AppLink>
				</p>
			</section>

			<section aria-labelledby="user-roles-title">
				<h2 id="user-roles-title">{$_('instance.user.roles.title')}</h2>
				{#if !isSelf}<p class="hint">{$_('instance.user.roles.intro')}</p>{/if}
				<ul class="rows">
					{#each GLOBAL_ROLES as role (role)}
						<li data-testid={`role-${role}`} data-granted={isGranted(data, role)}>
							<div class="row-text">
								<p class="row-title">
									{roleName(role)} —
									<span data-testid={`role-state-${role}`}>
										{isGranted(data, role)
											? $_('instance.user.roles.granted')
											: $_('instance.user.roles.notGranted')}
									</span>
								</p>
								<p class="hint">
									{role === 'ROLE_ADMIN'
										? $_('instance.user.roles.adminText')
										: $_('instance.user.roles.superAdminText')}
								</p>
								{#if isBlocked(data, role) && !isSelf}
									<div class="hint" data-testid="super-admin-blocked">
										<p>{$_('instance.user.roles.blocked')}</p>
										<ul class="blockers">
											{#each superAdminBlockers(data) as blocker (blocker)}
												<li>{$_(`instance.user.roles.blockers.${blocker}`)}</li>
											{/each}
										</ul>
									</div>
								{/if}
							</div>
							{#if !isSelf && !isBlocked(data, role)}
								<ActionButton
									kind={isGranted(data, role) ? 'danger-tertiary' : 'tertiary'}
									size="field"
									loading={busy !== undefined}
									onclick={() => void changeRole(data, role, !isGranted(data, role))}
									testid={`role-${isGranted(data, role) ? 'revoke' : 'grant'}-${role}`}
								>
									{$_(
										isGranted(data, role)
											? 'instance.user.roles.revoke'
											: 'instance.user.roles.grant',
										{
											values: { role: roleName(role) }
										}
									)}
								</ActionButton>
							{/if}
						</li>
					{/each}
				</ul>
			</section>

			<section aria-labelledby="user-relations-title">
				<h2 id="user-relations-title">{$_('instance.user.relations.title')}</h2>
				{#if data.relations.length === 0}
					<p data-testid="user-relations-empty">{$_('instance.user.relations.empty')}</p>
				{:else}
					<ul class="relations" data-testid="user-relations">
						{#each data.relations as relation (`${relation.kind}:${relation.objectId}`)}
							<li>
								{$_(`instance.user.relations.kinds.${relation.kind}`, { default: relation.kind })} :
								{#if relation.objectType === 'venue' || relation.objectType === 'event'}
									<AppLink
										to={`/manage/${relation.objectType}s/${relation.objectId}`}
										class="bx--link"
									>
										{relation.label}
									</AppLink>
								{:else}
									{relation.label}
								{/if}
							</li>
						{/each}
					</ul>
				{/if}
			</section>

			{#if !isSelf}
				<section aria-labelledby="user-actions-title">
					<h2 id="user-actions-title">{$_('instance.user.actions.title')}</h2>
					<ul class="rows">
						{#if !data.verified}
							<li>
								<p class="row-text hint">{$_('instance.user.actions.resendVerificationText')}</p>
								<ActionButton
									kind="tertiary"
									size="field"
									loading={busy !== undefined}
									onclick={() =>
										void run({
											name: 'resend',
											action: () => api(resendUserVerification(data.id, {})),
											success: named('instance.user.actions.verificationResent', data)
										})}
									testid="user-resend-verification"
								>
									{$_('instance.user.actions.resendVerification')}
								</ActionButton>
							</li>
						{/if}
						{#if data.verified && !data.disabled}
							<li>
								<p class="row-text hint">{$_('instance.user.actions.forceResetText')}</p>
								<ActionButton
									kind="tertiary"
									size="field"
									loading={busy !== undefined}
									onclick={() =>
										void run({
											name: 'reset',
											action: () => api(forceUserPasswordReset(data.id, {})),
											success: named('instance.user.actions.forceResetDone', data),
											confirmation: {
												title: named('instance.user.actions.forceResetTitle', data),
												message: $_('instance.user.actions.forceResetText'),
												label: $_('instance.user.actions.forceReset'),
												danger: true
											}
										})}
									testid="user-force-reset"
								>
									{$_('instance.user.actions.forceReset')}
								</ActionButton>
							</li>
						{/if}
						<li>
							<p class="row-text hint">{$_('instance.user.actions.revokeSessionsText')}</p>
							<ActionButton
								kind="tertiary"
								size="field"
								loading={busy !== undefined}
								onclick={() =>
									void run({
										name: 'sessions',
										action: () => api(revokeUserSessions(data.id, {})),
										success: named('instance.user.actions.sessionsRevoked', data),
										confirmation: {
											title: named('instance.user.actions.revokeSessionsTitle', data),
											message: $_('instance.user.actions.revokeSessionsText'),
											label: $_('instance.user.actions.revokeSessions'),
											danger: true
										}
									})}
								testid="user-revoke-sessions"
							>
								{$_('instance.user.actions.revokeSessions')}
							</ActionButton>
						</li>
						{#if data.disabled}
							<li>
								<p class="row-text hint">{$_('instance.user.actions.enableText')}</p>
								<ActionButton
									size="field"
									loading={busy !== undefined}
									onclick={() =>
										void run({
											name: 'enable',
											action: () => api(enableUser(data.id, {})),
											success: named('instance.user.actions.enabled', data)
										})}
									testid="user-enable"
								>
									{$_('instance.user.actions.enable')}
								</ActionButton>
							</li>
						{:else}
							<li>
								<p class="row-text hint">{$_('instance.user.actions.disableText')}</p>
								<ActionButton
									kind="danger-tertiary"
									size="field"
									loading={busy !== undefined}
									onclick={() =>
										void run({
											name: 'disable',
											action: () => api(disableUser(data.id, {})),
											success: named('instance.user.actions.disabled', data),
											confirmation: {
												title: named('instance.user.actions.disableTitle', data),
												message: named('instance.user.actions.disableMessage', data),
												label: $_('instance.user.actions.disable'),
												danger: true
											}
										})}
									testid="user-disable"
								>
									{$_('instance.user.actions.disable')}
								</ActionButton>
							</li>
						{/if}
					</ul>
				</section>
			{/if}
		{/snippet}
	</QueryView>
</Page>

<style>
	section {
		margin-block: 2.5rem;
		max-width: 56rem;
	}
	h2 {
		margin-bottom: 1rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.note {
		max-width: 56rem;
		padding: 1rem;
		border-left: 3px solid var(--cds-support-info, #0043ce);
		background: var(--cds-layer, #f4f4f4);
	}
	.facts {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr));
		gap: 1rem 2rem;
	}
	dt,
	.hint {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	dd {
		margin: 0.125rem 0 0;
		overflow-wrap: anywhere;
	}
	.audit-link {
		margin-top: 1rem;
	}
	.audit-link :global(a),
	.relations :global(a) {
		display: inline-block;
		min-height: 1.5rem;
	}
	.rows {
		display: flex;
		flex-direction: column;
	}
	.rows > li {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem 1.5rem;
		align-items: center;
		justify-content: space-between;
		padding-block: 1rem;
		border-top: 1px solid var(--cds-border-subtle, #e0e0e0);
	}
	.row-text {
		flex: 1 1 18rem;
		min-width: 0;
		margin: 0;
	}
	.row-title {
		margin: 0 0 0.25rem;
		font-weight: 600;
	}
	.hint {
		margin: 0;
	}
	.blockers {
		margin: 0.25rem 0 0 1.25rem;
		list-style: disc;
	}
	.relations {
		display: flex;
		flex-direction: column;
		gap: 0.5rem;
	}
</style>
