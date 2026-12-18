<script lang="ts">
	import type { Snippet } from 'svelte';
	import { MODAL_BASE_Z, focusableElements, pushModal } from '#lib/modal-stack.ts';
	import { isBackdropClick } from '#lib/utils/modal.ts';

	interface Props {
		/** Id of the element naming the dialog (its title). */
		labelledby: string;
		/** Id of the element describing the dialog, if any. */
		describedby?: string;
		/** Escape, backdrop click. */
		onClose: () => void;
		/** Bootstrap dialog size class (`modal-sm`, `modal-lg`...). */
		size?: string;
		children: Snippet;
	}

	let { labelledby, describedby, onClose, size = '', children }: Props = $props();

	// Bootstrap `.modal` markup driven by Svelte (F-22), stacked by `modal-stack.ts` (F-03) with
	// focus management (F-12): initial focus on `[data-autofocus]` (else the first focusable
	// element), Tab trapped inside, focus restored on close.
	let dialog: HTMLDivElement | undefined = $state();
	let level = $state(0);

	$effect(() => {
		const element = dialog;
		if (!element) {
			return;
		}
		const registration = pushModal({
			element,
			onEscape: () => onClose(),
			returnFocus: document.activeElement
		});
		level = registration.level;
		const initial =
			element.querySelector<HTMLElement>('[data-autofocus]') ?? focusableElements(element)[0];
		(initial ?? element).focus();
		return registration.release;
	});

	let zIndex = $derived(MODAL_BASE_Z + level * 10);
</script>

<div class="modal-backdrop fade show" style:z-index={zIndex - 1}></div>
<!-- The click handler only detects backdrop clicks; Escape and Tab are handled for the topmost
	modal by the window listener of modal-stack.ts, so no keydown handler is needed here. -->
<!-- svelte-ignore a11y_click_events_have_key_events -->
<div
	bind:this={dialog}
	class="modal fade show d-block"
	style:z-index={zIndex}
	role="dialog"
	aria-modal="true"
	aria-labelledby={labelledby}
	aria-describedby={describedby}
	tabindex="-1"
	onclick={(event) => isBackdropClick(event) && onClose()}
>
	<div class="modal-dialog modal-dialog-centered modal-dialog-scrollable {size}">
		<div class="modal-content">
			{@render children()}
		</div>
	</div>
</div>
