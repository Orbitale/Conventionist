<script lang="ts">
	import PageTitle from '#lib/components/PageTitle.svelte';
	import { adminBase } from '#lib/admin/paths.ts';
	import { api_call } from '#lib/api.ts';
	import { accountsEnabled } from '#lib/instances.svelte.ts';
	import Spinner from '#lib/components/display/Spinner.svelte';
	import { errorMessage } from '#lib/errors.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import { session } from '#lib/stores/session.svelte.ts';
	import type { PublicEventSummary } from '#lib/types.ts';
	import { excerpt, formatDateRange } from '#lib/utils/format.ts';
	import { paths } from './paths.ts';

	// Port of templates/index/index.html.twig (PUB-002).
	let events: PublicEventSummary[] | null = $state(null);
	let error: unknown = $state(null);

	$effect(() => {
		api_call<PublicEventSummary[]>('list_public_events')
			.then((data) => (events = data))
			.catch((e: unknown) => (error = e));
	});
</script>

<PageTitle />

<div class="px-2 py-4 py-lg-5 my-lg-4 text-center">
	<h1 class="display-5 fw-bold text-body-emphasis">{$t('app.name')}</h1>
	<div class="col-lg-6 mx-auto">
		<p class="lead mb-4">{$t('index.jumbotron.message')}</p>
		<div class="d-grid gap-2 d-sm-flex justify-content-sm-center">
			{#if session.user}
				<a href={$adminBase} class="btn btn-primary btn-lg px-4">
					{$t('index.jumbotron.links.authenticated_cta')}
				</a>
			{:else if accountsEnabled() && session.loaded}
				<a href={paths.register($locale)} class="btn btn-primary btn-lg px-4">{$t('register')}</a>
				<a href={paths.login($locale)} class="btn btn-outline-secondary btn-lg px-4">
					{$t('login.title')}
				</a>
			{/if}
		</div>
	</div>
</div>

{#if error}
	<div class="alert alert-danger" role="alert">{errorMessage(error, $t)}</div>
{:else if events === null}
	<Spinner />
{:else if events.length}
	<section class="py-4 py-lg-5" aria-labelledby="upcoming-events">
		<h2 id="upcoming-events" class="pb-2 mb-3 text-center">{$t('index.events.upcoming')}</h2>
		<div class="col-lg-8 col-xl-6 mx-auto">
			<div class="list-group">
				{#each events as event (event.id)}
					<a
						href={paths.event($locale, event.slug)}
						class="list-group-item list-group-item-action d-flex gap-3 py-3"
					>
						<i class="fas fa-calendar-days fa-2x" aria-hidden="true"></i>
						<div class="d-flex flex-column flex-sm-row gap-2 w-100 justify-content-between">
							<div>
								<h3 class="h5 mb-1">{event.name}</h3>
								<p class="mb-0 opacity-75">{excerpt(event.description)}</p>
							</div>
							<small class="opacity-75 text-sm-end text-nowrap">
								{formatDateRange(event.starts_at, event.ends_at, $locale)}
								{#if event.venue_address}
									<br />{event.venue_address}
								{/if}
							</small>
						</div>
					</a>
				{/each}
			</div>
		</div>
	</section>
{:else}
	<p class="text-center text-body-secondary">{$t('index.events.none')}</p>
{/if}
