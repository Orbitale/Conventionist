<script lang="ts">
	/**
	 * Aperçu d'un PDF dans la page (FS BADGE-06). `pdfjs-dist` et son worker ne sont chargés qu'à
	 * l'affichage, depuis notre propre site (jamais de CDN). La version « legacy » couvre les
	 * navigateurs intégrés aux téléphones. Si l'aperçu échoue, le téléchargement reste possible.
	 */
	import ChevronLeft from 'carbon-icons-svelte/lib/ChevronLeft.svelte';
	import ChevronRight from 'carbon-icons-svelte/lib/ChevronRight.svelte';
	import type { PDFDocumentProxy } from 'pdfjs-dist/legacy/build/pdf.mjs';
	import { _ } from 'svelte-i18n';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import LoadingState from '#lib/ui/states/LoadingState.svelte';

	let { file }: { file: Blob } = $props();

	let canvas = $state<HTMLCanvasElement>();
	let width = $state(0);
	let document = $state.raw<PDFDocumentProxy>();
	let page = $state(1);
	let failed = $state(false);
	let rendered = $state(false);

	const MAX_WIDTH = 720;

	$effect(() => {
		const source = file;
		let cancelled = false;
		let close: (() => Promise<void>) | undefined;
		document = undefined;
		failed = false;
		rendered = false;
		page = 1;
		void (async () => {
			try {
				const [pdfjs, worker, data] = await Promise.all([
					import('pdfjs-dist/legacy/build/pdf.mjs'),
					import('pdfjs-dist/legacy/build/pdf.worker.min.mjs?url'),
					source.arrayBuffer()
				]);
				if (cancelled) return;
				pdfjs.GlobalWorkerOptions.workerSrc = worker.default;
				const task = pdfjs.getDocument({ data });
				close = () => task.destroy();
				const loaded = await task.promise;
				if (!cancelled) document = loaded;
			} catch {
				if (!cancelled) failed = true;
			}
		})();
		return () => {
			cancelled = true;
			void close?.();
		};
	});

	$effect(() => {
		const [source, target, number, available] = [document, canvas, page, width];
		if (!source || !target || available === 0) return;
		let cancelled = false;
		let stop: (() => void) | undefined;
		void (async () => {
			try {
				const sheet = await source.getPage(number);
				if (cancelled) return;
				const shown = Math.min(available, MAX_WIDTH);
				const scale =
					(shown / sheet.getViewport({ scale: 1 }).width) * Math.min(devicePixelRatio, 2);
				const viewport = sheet.getViewport({ scale });
				target.width = Math.round(viewport.width);
				target.height = Math.round(viewport.height);
				const task = sheet.render({ canvas: target, viewport });
				stop = () => task.cancel();
				await task.promise;
				if (!cancelled) rendered = true;
			} catch {
				if (!cancelled) failed = true;
			}
		})();
		return () => {
			cancelled = true;
			stop?.();
		};
	});
</script>

<div class="preview" bind:clientWidth={width} data-testid="pdf-preview" data-rendered={rendered}>
	{#if failed}
		<p role="alert">{$_('badges.preview.failed')}</p>
	{:else if !document}
		<LoadingState />
	{:else}
		{#if document.numPages > 1}
			<div class="pages">
				<ActionButton
					kind="ghost"
					size="field"
					icon={ChevronLeft}
					write={false}
					disabled={page <= 1}
					onclick={() => (page -= 1)}
				>
					{$_('badges.preview.previous')}
				</ActionButton>
				<span role="status">
					{$_('badges.preview.page', { values: { page, total: document.numPages } })}
				</span>
				<ActionButton
					kind="ghost"
					size="field"
					icon={ChevronRight}
					write={false}
					disabled={page >= document.numPages}
					onclick={() => (page += 1)}
				>
					{$_('badges.preview.next')}
				</ActionButton>
			</div>
		{/if}
		<div
			role="img"
			aria-label={$_('badges.preview.label', { values: { page, total: document.numPages } })}
		>
			<canvas bind:this={canvas}></canvas>
		</div>
	{/if}
</div>

<style>
	.preview {
		width: 100%;
	}
	canvas {
		display: block;
		width: 100%;
		max-width: 45rem;
		border: 1px solid var(--cds-border-subtle, #c6c6c6);
		background: #fff;
	}
	.pages {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		align-items: center;
		margin-bottom: 0.5rem;
	}
</style>
