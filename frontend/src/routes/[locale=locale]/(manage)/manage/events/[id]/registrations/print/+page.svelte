<script lang="ts">
	/** Feuilles de pointage imprimables (FS PROG-11, HL-04) : une séance, ou toutes celles d'un jour. */
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { getSession } from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import { setParams } from '#lib/events/navigate.ts';
	import PrintArea from '#lib/events/PrintArea.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import {
		attendance,
		fetchRegistrations,
		fetchSessions
	} from '#lib/registrations/registrations.ts';
	import DayPicker from '#lib/schedule/DayPicker.svelte';
	import { dayLabel, dayOf, defaultDay, eventDays, timeRange } from '#lib/schedule/days.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const workspace = useEvent();
	const zone = $derived(workspace.event.timezone);
	const days = $derived(eventDays(workspace.event, zone));
	const sessionId = $derived(page.url.searchParams.get('session') ?? undefined);
	const day = $derived.by(() => {
		const asked = page.url.searchParams.get('day');
		return asked && days.includes(asked) ? asked : defaultDay(days, new Date(), zone);
	});

	const sheets = createQuery(async () => {
		const [sessions, registrations] = await Promise.all([
			sessionId
				? api(getSession(sessionId)).then((one) => [one])
				: fetchSessions(workspace.id, day),
			fetchRegistrations(workspace.id, sessionId)
		]);
		return sessions
			.filter((session) => session.access === 'registration' || session.registrationCount > 0)
			.map((session) => ({
				session,
				list: registrations
					.filter((item) => item.sessionId === session.id && item.status === 'confirmed')
					.sort((a, b) => a.name.localeCompare(b.name))
			}));
	});
</script>

<EventPage
	title={$_('registrations.sheets')}
	crumbs={[{ label: $_('registrations.title'), to: '/registrations' }]}
>
	{#if !sessionId}
		<div class="days">
			<DayPicker {days} value={day} onchange={(next) => void setParams({ day: next })} />
		</div>
	{/if}
	<QueryView
		query={sheets}
		isEmpty={(list) => list.length === 0}
		emptyTitle={$_('registrations.noSheet')}
	>
		{#snippet children(list)}
			<PrintArea>
				{#each list as { session, list: people } (session.id)}
					<section class="sheet" data-testid="sheet">
						<h2>{session.title}</h2>
						<p>
							{workspace.event.name} — {dayLabel(
								dayOf(session.startsAt, zone),
								$locale ?? DEFAULT_LOCALE
							)}, {timeRange(session, zone, $_('schedule.nextDay'))} — {session.locationFullName}
						</p>
						<p>{$_('registrations.expected', { values: { ...attendance(people) } })}</p>
						<table>
							<thead>
								<tr>
									<th scope="col" class="tick">{$_('registrations.present')}</th>
									<th scope="col">{$_('registrations.add.name')}</th>
									<th scope="col">{$_('registrations.add.partySize')}</th>
								</tr>
							</thead>
							<tbody>
								{#each people as person (person.id)}
									<tr>
										<td>{person.attended ? '✓' : '☐'}</td>
										<td>
											{person.name}
											{#if person.companions.length > 0}
												<br />{$_('registrations.with', {
													values: { names: person.companions.join(', ') }
												})}
											{/if}
										</td>
										<td>{person.partySize}</td>
									</tr>
								{:else}
									<tr><td colspan="3">{$_('registrations.none')}</td></tr>
								{/each}
							</tbody>
						</table>
					</section>
				{/each}
			</PrintArea>
		{/snippet}
	</QueryView>
</EventPage>

<style>
	.days {
		margin-bottom: 1rem;
	}
	h2 {
		margin-top: 1rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	table {
		margin-top: 0.5rem;
	}
	.tick {
		width: 6rem;
	}
</style>
