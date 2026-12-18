<script lang="ts">
	/** Contacter l'instance (FS PUB-09) ; chaque évènement a aussi son propre contact. */
	import { _ } from 'svelte-i18n';
	import { instance } from '#lib/api/instance.svelte.ts';
	import ExternalLink from '#lib/session/ExternalLink.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import Page from '#lib/ui/Page.svelte';
</script>

<Page title={$_('site.contact.title')}>
	<div class="contact">
		{#if instance.info?.contactEmail}
			<p>{$_('site.contact.text')}</p>
			<p>
				<ExternalLink href={`mailto:${instance.info.contactEmail}`}>
					{instance.info.contactEmail}
				</ExternalLink>
			</p>
		{:else}
			<p>{$_('site.contact.none')}</p>
		{/if}
		<p>
			{$_('site.contact.event')}
			<AppLink to="/" class="bx--link">{$_('site.event.all')}</AppLink>
		</p>
	</div>
</Page>

<style>
	.contact {
		max-width: 44rem;
	}
	p {
		margin-bottom: 1rem;
	}
	p :global(.bx--link) {
		font-size: inherit;
	}
</style>
