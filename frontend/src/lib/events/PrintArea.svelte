<script lang="ts">
	/** Zone imprimable : à l'impression, tout le reste de l'écran (menu, barre, boutons) disparaît. */
	import Printer from 'carbon-icons-svelte/lib/Printer.svelte';
	import type { Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import ActionButton from '#lib/ui/ActionButton.svelte';

	let { children }: { children: Snippet } = $props();
</script>

<div class="print-button">
	<ActionButton icon={Printer} write={false} onclick={() => window.print()} testid="print">
		{$_('events.print')}
	</ActionButton>
</div>
<div class="print-area" data-testid="print-area">{@render children()}</div>

<style>
	.print-button {
		margin-bottom: 1.5rem;
	}
	.print-area {
		max-width: 60rem;
	}
	.print-area :global(table) {
		width: 100%;
		margin-bottom: 1rem;
		border-collapse: collapse;
	}
	.print-area :global(th),
	.print-area :global(td) {
		padding: 0.5rem;
		border: 1px solid var(--cds-border-strong, #8d8d8d);
		text-align: left;
		vertical-align: top;
		overflow-wrap: anywhere;
	}
	.print-area :global(th) {
		font-weight: 600;
	}
	@media print {
		:global(body) {
			visibility: hidden;
		}
		.print-button {
			display: none;
		}
		.print-area {
			position: absolute;
			inset: 0 auto auto 0;
			width: 100%;
			max-width: none;
			background: #fff;
			color: #000;
			visibility: visible;
		}
		.print-area :global(*) {
			color: #000;
		}
		.print-area :global(.sheet) {
			break-after: page;
		}
		.print-area :global(tr) {
			break-inside: avoid;
		}
	}
</style>
