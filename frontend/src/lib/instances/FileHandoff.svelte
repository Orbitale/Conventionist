<script lang="ts">
	/** Que faire d'un fichier prêt : le partager ou l'enregistrer (FS MOB-05, application Android). */
	import { Modal } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { finishHandoff, handoff } from './files.svelte.ts';
</script>

{#if handoff.filename !== undefined}
	<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
	<Modal
		open
		size="xs"
		modalHeading={$_('mobile.file.title')}
		primaryButtonText={$_('mobile.file.share')}
		primaryButtonDisabled={handoff.busy}
		secondaryButtonText={$_('mobile.file.save')}
		iconDescription={$_('ui.close')}
		preventCloseOnClickOutside
		data-testid="file-handoff"
		on:click:button--secondary={() => void finishHandoff('save')}
		on:submit={() => void finishHandoff('share')}
		on:close={() => void finishHandoff('cancel')}
	>
		<p class="name">{handoff.filename}</p>
	</Modal>
{/if}

<style>
	.name {
		overflow-wrap: anywhere;
	}
</style>
