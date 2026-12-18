<script lang="ts">
	/**
	 * Sélecteur d'évènement courant (FS P-2) : passe d'un évènement géré à un autre. Liste native,
	 * utilisable au clavier et sur téléphone. Masqué tant qu'aucun évènement n'est fourni.
	 */
	import { Select, SelectItem } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import type { ManageEvent } from './manage-context.svelte.ts';

	let {
		events,
		current = undefined,
		onselect
	}: {
		events: ManageEvent[];
		current?: string;
		onselect: (eventId: string) => void;
	} = $props();
</script>

{#if events.length > 0}
	<div class="event-switcher" data-testid="event-switcher">
		<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
		<Select
			inline
			size="sm"
			labelText={$_('nav.manage.currentEvent')}
			selected={current ?? ''}
			on:update={(event) => {
				const id = String(event.detail ?? '');
				if (id !== '' && id !== current) onselect(id);
			}}
		>
			{#if !current}
				<SelectItem value="" text={$_('nav.manage.chooseEvent')} />
			{/if}
			{#each events as item (item.id)}
				<SelectItem value={item.id} text={item.name} />
			{/each}
		</Select>
	</div>
{/if}

<style>
	.event-switcher {
		max-width: 100%;
	}
	@media (max-width: 41.98rem) {
		.event-switcher,
		.event-switcher :global(:is(.bx--form-item, .bx--select, .bx--select-input--inline__wrapper)) {
			width: 100%;
			max-width: 100%;
		}
		/* Le nom de l'évènement est juste dessous : le libellé reste lu, sans prendre de place. */
		.event-switcher :global(.bx--label) {
			position: absolute;
			width: 1px;
			height: 1px;
			margin: -1px;
			overflow: hidden;
			clip-path: inset(50%);
			white-space: nowrap;
		}
	}
</style>
