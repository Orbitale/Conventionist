<script lang="ts">
	/** Choix de l'instance : premier lancement, liste, ajout, renommage, retrait (FS MOB-02, MOB-03). */
	import { _ } from 'svelte-i18n';
	import AddInstance from '#lib/instances/AddInstance.svelte';
	import InstanceCard from '#lib/instances/InstanceCard.svelte';
	import { instances } from '#lib/instances/instances.svelte.ts';
	import TokenStorageNotice from '#lib/instances/TokenStorageNotice.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';

	const first = $derived(instances.all.length === 0);
	const title = $derived($_(first ? 'mobile.instances.firstTitle' : 'mobile.instances.title'));
</script>

<svelte:head>
	<title>{title} — {$_('common.appName')}</title>
</svelte:head>

<h1 data-testid="page-title">{title}</h1>

<TokenStorageNotice />

{#if first}
	<p class="intro">{$_('mobile.instances.intro')}</p>
{:else}
	{#if instances.active}
		<p class="back">
			<AppLink to="/" class="bx--link" data-testid="back-to-instance">
				{$_('mobile.instances.backTo', { values: { name: instances.active.name } })}
			</AppLink>
		</p>
	{/if}
	<h2>{$_('mobile.instances.listTitle')}</h2>
	<ul data-testid="instance-list">
		{#each instances.all as instance (instance.id)}
			<li><InstanceCard {instance} /></li>
		{/each}
	</ul>
{/if}

<section aria-labelledby={first ? undefined : 'add-title'}>
	{#if !first}<h2 id="add-title">{$_('mobile.instances.addTitle')}</h2>{/if}
	<AddInstance />
</section>

<style>
	h1 {
		margin-block: 1rem;
		font-size: 1.75rem;
		font-weight: 400;
		line-height: 1.25;
	}
	h2 {
		margin-bottom: 0.75rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.intro {
		margin-bottom: 1.5rem;
	}
	.back {
		margin-bottom: 1.5rem;
	}
	.back :global(a) {
		display: inline-flex;
		align-items: center;
		min-height: 2.75rem;
	}
	ul {
		display: grid;
		gap: 0.75rem;
		margin-bottom: 2rem;
	}
</style>
