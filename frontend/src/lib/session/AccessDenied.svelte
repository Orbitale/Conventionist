<script lang="ts">
	/**
	 * Page « accès refusé » (FS CPT-09) : une URL saisie à la main vers une fonction que le compte
	 * ne peut pas utiliser. Dit clairement pourquoi, et où aller.
	 */
	import { _ } from 'svelte-i18n';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { needsTotpSetup } from './rights.ts';
	import { session } from './session.svelte.ts';
</script>

<svelte:head>
	<title>{$_('session.denied.title')} — {$_('common.appName')}</title>
</svelte:head>

<div class="access-denied" data-testid="access-denied">
	<h1>{$_('session.denied.title')}</h1>
	<p>
		{needsTotpSetup(session.account)
			? $_('session.denied.totpRequired')
			: $_('session.denied.text')}
	</p>
	<p>
		<AppLink to="/account" class="bx--link">{$_('session.denied.toAccount')}</AppLink>
	</p>
</div>

<style>
	.access-denied {
		max-width: 40rem;
		padding-block: 2rem;
	}
	h1 {
		margin-bottom: 1rem;
		font-size: 1.75rem;
		font-weight: 400;
	}
	p {
		margin-bottom: 1rem;
	}
</style>
