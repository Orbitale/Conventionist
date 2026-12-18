<script lang="ts">
	/**
	 * Rappel des restrictions du mode démonstration (FS DEMO-02, DEMO-03), affiché sur les pages
	 * d'instance en plus du bandeau commun. Le mode se lit dans `GET /api/instance`.
	 */
	import { InlineNotification } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { instance } from '#lib/api/instance.svelte.ts';
	import DemoReset from './DemoReset.svelte';
</script>

{#if instance.info?.demo}
	<div data-testid="instance-demo-notice">
		<InlineNotification
			kind="info"
			lowContrast
			hideCloseButton
			title={$_('instance.demo.title')}
			subtitle={$_('instance.demo.text')}
		>
			<DemoReset />
		</InlineNotification>
	</div>
{/if}
