<script lang="ts">
	/** Accueil de l'espace « Instance » : ce qu'est cette instance (INST-08) et où aller. */
	import { _ } from 'svelte-i18n';
	import { instance } from '#lib/api/instance.svelte.ts';
	import DemoNotice from '#lib/instance/DemoNotice.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import Page from '#lib/ui/Page.svelte';
	import LoadingState from '#lib/ui/states/LoadingState.svelte';

	const info = $derived(instance.info);

	const sections = [
		{ to: '/manage/instance/settings', label: 'instance.menu.settings', text: 'settingsText' },
		{ to: '/manage/instance/users', label: 'instance.menu.users', text: 'usersText' },
		{ to: '/manage/instance/venues', label: 'instance.menu.venues', text: 'venuesText' },
		{ to: '/manage/instance/events', label: 'instance.menu.events', text: 'eventsText' },
		{ to: '/manage/instance/audit', label: 'instance.menu.audit', text: 'auditText' }
	];
</script>

<Page
	title={$_('instance.title')}
	subtitle={$_('instance.subtitle')}
	breadcrumb={[{ label: $_('instance.title') }]}
>
	<DemoNotice />

	<section aria-labelledby="instance-summary-title">
		<h2 id="instance-summary-title">{$_('instance.home.summary')}</h2>
		{#if info}
			<dl class="facts" data-testid="instance-summary">
				<div>
					<dt>{$_('instance.home.name')}</dt>
					<dd>{info.name}</dd>
				</div>
				<div>
					<dt>{$_('instance.home.version')}</dt>
					<dd>{info.version}</dd>
				</div>
				<div>
					<dt>{$_('instance.home.locales')}</dt>
					<dd>{info.locales.join(', ')}</dd>
				</div>
				<div>
					<dt>{$_('instance.home.registration')}</dt>
					<dd>
						{info.registrationOpen
							? $_('instance.home.registrationOpen')
							: $_('instance.home.registrationClosed')}
					</dd>
				</div>
				<div>
					<dt>{$_('instance.home.contact')}</dt>
					<dd>{info.contactEmail ?? $_('instance.home.none')}</dd>
				</div>
			</dl>
		{:else}
			<LoadingState />
		{/if}
	</section>

	<section aria-labelledby="instance-sections-title">
		<h2 id="instance-sections-title">{$_('instance.home.sections')}</h2>
		<ul class="sections">
			{#each sections as section (section.to)}
				<li>
					<AppLink to={section.to} class="bx--link">{$_(section.label)}</AppLink>
					<p>{$_(`instance.home.${section.text}`)}</p>
				</li>
			{/each}
		</ul>
	</section>
</Page>

<style>
	section {
		margin-block: 2rem;
	}
	h2 {
		margin-bottom: 1rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.facts {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr));
		gap: 1rem 2rem;
	}
	dt {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	dd {
		margin: 0.125rem 0 0;
		overflow-wrap: anywhere;
	}
	.sections {
		display: grid;
		gap: 1.25rem;
		max-width: 44rem;
	}
	.sections :global(a) {
		/* Cible d'au moins 24 px de haut (WCAG 2.5.8). */
		display: inline-block;
		min-height: 1.5rem;
		font-weight: 600;
	}
	.sections p {
		margin: 0.25rem 0 0;
		color: var(--cds-text-secondary, #525252);
	}
</style>
