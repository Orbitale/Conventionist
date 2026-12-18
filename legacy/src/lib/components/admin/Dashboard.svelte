<script lang="ts">
	import { adminUrls } from '#lib/admin/paths.ts';
	import { api_call, APP_TARGET } from '#lib/api.ts';
	import { accountsEnabled } from '#lib/instances.svelte.ts';
	import PageTitle from '#lib/components/PageTitle.svelte';
	import { canResetDemoData, resetDemoData } from '#lib/stores/demo-data.svelte.ts';
	import StateBadge from '#lib/components/display/StateBadge.svelte';
	import { t } from '#lib/i18n/index.ts';
	import { SCHEDULED_ACTIVITY_STATES, type DashboardData } from '#lib/types.ts';

	// Port of templates/admin/dashboard/admin_view.html.twig (ADM-002). OQ-028: the "Venues" card
	// links to the venues, and every user gets the same cards.
	let data = $state<DashboardData | null>(null);

	$effect(() => {
		api_call<DashboardData>('get_dashboard')
			.then((result) => (data = result))
			.catch(() => (data = null));
	});

	let cards = $derived([
		{
			key: 'create_events',
			title: 'labels.events',
			icon: 'fas fa-calendar',
			href: $adminUrls.create('events'),
			count: data?.events
		},
		{
			key: 'manage_venues',
			title: 'labels.venues',
			icon: 'fas fa-building-circle-arrow-right',
			href: $adminUrls.list('venues'),
			count: data?.venues
		},
		{
			key: 'manage_time_slot',
			title: 'labels.time_slots',
			icon: 'fas fa-timeline',
			href: $adminUrls.list('time-slots'),
			count: data?.time_slots
		}
	]);
</script>

<PageTitle parts={[$t('labels.dashboard')]} admin />

<h1 class="h3 pb-2 border-bottom">{$t('labels.dashboard')}</h1>

<div class="row g-4 py-4 row-cols-1 row-cols-lg-3">
	{#each cards as card (card.key)}
		<div class="col">
			<div class="card h-100">
				<div class="card-body d-flex flex-column">
					<div class="mb-3">
						<span class="badge bg-primary bg-gradient fs-4 p-3">
							<i class={card.icon} aria-hidden="true"></i>
						</span>
					</div>
					<h2 class="h4">
						{$t(card.title)}
						{#if card.count !== undefined}
							<span class="badge text-bg-secondary fs-6 align-middle">{card.count}</span>
						{/if}
					</h2>
					{#each $t(`dashboard.view.${card.key}.text`).split('<br>') as line, index (index)}
						<p class="mb-2">{line}</p>
					{/each}
					<div class="mt-auto">
						<a href={card.href} class="btn btn-secondary">
							<i class="fas fa-arrow-right" aria-hidden="true"></i>
							{$t(`dashboard.view.${card.key}.title`)}
						</a>
					</div>
				</div>
			</div>
		</div>
	{/each}
</div>

{#if data}
	<div class="card">
		<div class="card-body">
			<h2 class="h5">{$t('labels.scheduled_activities')}</h2>
			<ul class="list-inline mb-0">
				{#each SCHEDULED_ACTIVITY_STATES as state (state)}
					<li class="list-inline-item mb-2">
						<a href={$adminUrls.list('scheduled-activities')} class="text-decoration-none">
							<StateBadge {state} />
							<span class="ms-1 text-body">{data.scheduled_activities[state] ?? 0}</span>
						</a>
					</li>
				{/each}
			</ul>
			<p class="mb-0 mt-2 text-body-secondary small">
				{$t('admin.dashboard.upcoming_events', { count: data.upcoming_events })} ·
				{$t('admin.dashboard.activities', { count: data.activities })}
				<!-- Q-32: user management only exists where there are accounts (web, remote instance). -->
				{#if data.users !== null && accountsEnabled()}
					· {$t('admin.dashboard.users', { count: data.users })}
				{/if}
			</p>
		</div>
	</div>
{/if}

{#if canResetDemoData()}
	<!-- Q-31: local backends (tauri local instance, demo) can restore the demo data. -->
	<div class="card mt-4 border-danger-subtle">
		<div class="card-body d-flex flex-wrap align-items-center gap-3">
			<div class="me-auto">
				<h2 class="h5">{$t('demo.reset.title')}</h2>
				<p class="mb-0 text-body-secondary">{$t('demo.reset.help')}</p>
			</div>
			<button type="button" class="btn btn-outline-danger" onclick={resetDemoData}>
				<i class="fas fa-rotate-left" aria-hidden="true"></i>
				{$t(APP_TARGET === 'demo' ? 'demo.reset.button' : 'demo.reset.local_button')}
			</button>
		</div>
	</div>
{/if}
