<script lang="ts">
	/** Inscrits d'une séance (FS INS-08) : recherche, pointage, annulation, ajout sur place, exports. */
	import { Search, Tag, Toggle } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import { SvelteURLSearchParams } from 'svelte/reactivity';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { saveFile } from '#lib/api/files.ts';
	import {
		cancelRegistration,
		checkInRegistration,
		exportEventRegistrations
	} from '#lib/api/generated/endpoints/registration/registration.ts';
	import { getSession } from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { notifyEventError } from '#lib/events/errors.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import { navigate } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import { dayLabel, dayOf, timeRange } from '#lib/schedule/days.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import AddRegistration from './AddRegistration.svelte';
	import CancelModal from './CancelModal.svelte';
	import Gauge from './Gauge.svelte';
	import { attendance, fetchRegistrations, isActive, type Registration } from './registrations.ts';

	let { sessionId }: { sessionId: string } = $props();

	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}`);
	const zone = $derived(workspace.event.timezone);
	const session = createQuery(() => api(getSession(sessionId)));
	const registrations = createQuery(() => fetchRegistrations(workspace.id, sessionId));

	// La recherche et le filtre vivent dans l'URL : un rechargement ou un lien les retrouvent. La
	// saisie filtre tout de suite, l'URL suit après une courte pause.
	const params = $derived(page.url.searchParams);
	let typed = $state<string>();
	let typing: ReturnType<typeof setTimeout> | undefined;
	const search = $derived(typed ?? params.get('q') ?? '');
	const showCancelled = $derived(params.get('cancelled') === '1');
	$effect(() => () => clearTimeout(typing));

	function setParam(name: 'q' | 'cancelled', value: string) {
		const next = new SvelteURLSearchParams(page.url.search);
		if (value) next.set(name, value);
		else next.delete(name);
		const query = next.toString();
		// eslint-disable-next-line svelte/no-navigation-without-resolve -- même page, autres paramètres
		void goto(`${page.url.pathname}${query ? `?${query}` : ''}`, { replace: true, reset: false });
	}
	function onsearch(value: string) {
		if (value === search) return;
		typed = value;
		clearTimeout(typing);
		typing = setTimeout(() => setParam('q', value.trim()), 300);
	}
	let cancelling = $state.raw<Registration>();
	let pending = $state<string>();

	const matches = (registration: Registration) =>
		(showCancelled || isActive(registration)) &&
		[registration.name, registration.email ?? '', ...registration.companions]
			.join(' ')
			.toLocaleLowerCase()
			.includes(search.trim().toLocaleLowerCase());

	const reload = async () => {
		await Promise.all([registrations.reload(), session.reload()]);
	};

	async function checkIn(registration: Registration) {
		pending = registration.id;
		try {
			await api(checkInRegistration(registration.id, { present: !registration.attended }));
		} catch (error) {
			notifyEventError(error);
		}
		await registrations.reload();
		pending = undefined;
	}

	async function download() {
		try {
			const file = await api(exportEventRegistrations(workspace.id, { sessionId }));
			await saveFile(file as unknown as Blob, `${workspace.event.slug}-inscrits.csv`);
		} catch (error) {
			notifyEventError(error);
		}
	}

	const contact = (registration: Registration) =>
		registration.email ?? registration.manualContact ?? '';
</script>

<EventPage
	title={session.data?.title ?? $_('registrations.session')}
	crumbs={[{ label: $_('registrations.title'), to: '/registrations' }]}
>
	{#snippet actions()}
		<ActionButton
			kind="tertiary"
			write={false}
			onclick={() => void navigate(`${base}/registrations/print?session=${sessionId}`)}
		>
			{$_('registrations.sheet')}
		</ActionButton>
		<ActionButton kind="ghost" onclick={() => void download()} testid="session-export">
			{$_('registrations.export')}
		</ActionButton>
	{/snippet}

	<QueryView query={session}>
		{#snippet children(data)}
			<p>
				{dayLabel(dayOf(data.startsAt, zone), $locale ?? DEFAULT_LOCALE)},
				{timeRange(data, zone, $_('schedule.nextDay'))} — {data.locationFullName}
			</p>
			<div class="state">
				<Gauge session={data} />
				<span>
					{$_(
						data.access === 'free'
							? 'schedule.access.free'
							: data.registrationsOpen
								? 'schedule.access.open'
								: 'schedule.access.closed'
					)}
				</span>
				<AppLink to={`${base}/schedule/sessions/${data.id}`}>
					{$_('registrations.settings')}
				</AppLink>
			</div>
		{/snippet}
	</QueryView>

	<section aria-labelledby="attendees-title">
		<h2 id="attendees-title">{$_('registrations.attendees')}</h2>
		<QueryView query={registrations}>
			{#snippet children(list)}
				{const totals = $derived(attendance(list))}
				{const rows = $derived(list.filter(matches))}
				<p role="status" data-testid="attendance">
					{$_('registrations.totals', { values: { ...totals } })}
				</p>
				<div class="tools">
					<div class="search">
						<Search
							labelText={$_('registrations.search')}
							placeholder={$_('registrations.search')}
							closeButtonLabelText={$_('ui.list.clearSearch')}
							bind:value={() => search, (value) => onsearch(value ?? '')}
						/>
					</div>
					<Toggle
						size="sm"
						labelText={$_('registrations.showCancelled')}
						labelA={$_('schedule.filter.off')}
						labelB={$_('schedule.filter.on')}
						bind:toggled={() => showCancelled, (value) => setParam('cancelled', value ? '1' : '')}
					/>
				</div>
				{#if rows.length === 0}
					<p class="meta" data-testid="no-attendee">
						{$_(list.length === 0 ? 'registrations.none' : 'registrations.noMatch')}
					</p>
				{:else}
					<ReadOnly>
						<ul data-testid="attendees">
							{#each rows as registration (registration.id)}
								<li data-testid="attendee" class={{ off: !isActive(registration) }}>
									<div class="who">
										<strong>{registration.name}</strong>
										<span class="meta">
											{[
												$_('registrations.party', { values: { count: registration.partySize } }),
												contact(registration),
												registration.origin === 'public'
													? ''
													: $_(`registrations.origin.${registration.origin}`)
											]
												.filter(Boolean)
												.join(' · ')}
										</span>
										{#if registration.companions.length > 0}
											<span class="meta">
												{$_('registrations.with', {
													values: { names: registration.companions.join(', ') }
												})}
											</span>
										{/if}
										{#if registration.cancellationReason}
											<span class="meta">{registration.cancellationReason}</span>
										{/if}
									</div>
									{#if registration.status !== 'confirmed'}
										<Tag type={registration.status === 'pending' ? 'blue' : 'gray'}>
											{$_(`registrations.status.${registration.status}`)}
										</Tag>
									{/if}
									{#if isActive(registration)}
										<div class="buttons">
											{#if registration.status === 'confirmed'}
												<ActionButton
													kind={registration.attended ? 'secondary' : 'tertiary'}
													size="small"
													loading={pending === registration.id}
													onclick={() => void checkIn(registration)}
													testid="check-in"
												>
													{$_(
														registration.attended
															? 'registrations.present'
															: 'registrations.checkIn'
													)}<span class="bx--visually-hidden">&nbsp;: {registration.name}</span>
												</ActionButton>
											{/if}
											<ActionButton
												kind="danger-tertiary"
												size="small"
												onclick={() => (cancelling = registration)}
												testid="registration-cancel"
											>
												{$_('registrations.cancel.open')}<span class="bx--visually-hidden">
													&nbsp;: {registration.name}
												</span>
											</ActionButton>
										</div>
									{/if}
								</li>
							{/each}
						</ul>
					</ReadOnly>
				{/if}
			{/snippet}
		</QueryView>
	</section>

	{#if !workspace.readonly && session.data?.status === 'planned'}
		<section aria-labelledby="add-title">
			<h2 id="add-title">{$_('registrations.add.title')}</h2>
			<AddRegistration {sessionId} onadded={reload} />
		</section>
	{/if}
</EventPage>

{#if cancelling}
	{const target = $derived(cancelling)}
	<CancelModal
		heading={$_('registrations.cancel.title', { values: { name: target.name } })}
		text={$_('registrations.cancel.text')}
		submit={async (reason) => {
			await api(cancelRegistration(target.id, { reason }));
			notifySuccess($_('registrations.cancel.done', { values: { name: target.name } }));
			await reload();
		}}
		onclose={() => (cancelling = undefined)}
	/>
{/if}

<style>
	section {
		margin-top: 2rem;
	}
	h2 {
		margin-bottom: 0.5rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.state {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1.5rem;
		align-items: center;
		margin-top: 0.75rem;
	}
	.tools {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem 2rem;
		align-items: flex-end;
		margin-block: 0.75rem;
	}
	.tools :global(.bx--form-item) {
		flex: none;
	}
	.search {
		flex: 1 1 14rem;
		max-width: 24rem;
	}
	ul {
		max-width: 60rem;
		margin: 0;
		padding: 0;
		border-top: 1px solid var(--cds-border-strong, #8d8d8d);
		list-style: none;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1rem;
		align-items: center;
		padding-block: 0.75rem;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.who {
		display: flex;
		flex: 1 1 14rem;
		flex-direction: column;
		min-width: 0;
		overflow-wrap: anywhere;
	}
	.off strong {
		font-weight: 400;
		text-decoration: line-through;
	}
	.meta {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.buttons {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem;
	}
</style>
