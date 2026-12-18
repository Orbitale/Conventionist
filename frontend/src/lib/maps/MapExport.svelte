<script lang="ts">
	/**
	 * Export PNG d'un plan (FS PLAN-10) : choix de la place de la légende, puis enregistrement par
	 * `saveFile`. Ne modifie rien : utilisable hors ligne si l'image du plan est en cache.
	 */
	import { Select, SelectItem } from 'carbon-components-svelte';
	import Download from 'carbon-icons-svelte/lib/Download.svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { getFile } from '#lib/api/generated/endpoints/common/common.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { notifyError, notifyInfo, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import { exportMapPng, type LegendPlacement } from './export-png.ts';
	import type { LoadPlanImage, MapViewData } from './types.ts';

	let {
		map,
		slug,
		loadImage = undefined
	}: {
		/** Le plan, ou une fonction qui le lit au moment de l'export (éditeur : état enregistré). */
		map: MapViewData | (() => Promise<MapViewData>);
		/** Radical du nom de fichier `plan-{slug}-{nom}.png` : slug de l'évènement, ou nom du lieu. */
		slug: string;
		/** Lecture de l'image de fond ; par défaut `getFile` (voir `MapView`). */
		loadImage?: LoadPlanImage;
	} = $props();

	const uid = $props.id();
	let legend = $state<LegendPlacement>('right');
	let busy = $state(false);

	async function run() {
		busy = true;
		try {
			const data = typeof map === 'function' ? await map() : map;
			const image = await (loadImage ? loadImage(data.imageId) : api(getFile(data.imageId)));
			const rendered = await exportMapPng(data, image instanceof Blob ? image : undefined, {
				legend,
				slug,
				types: {
					floor: $_('maps.types.floor'),
					room: $_('maps.types.room'),
					booth: $_('maps.types.booth')
				},
				legendTitle: $_('maps.export.legendTitle', { values: { name: data.name } }),
				legendSuffix: $_('maps.export.legendSuffix')
			});
			if (rendered.reduced) notifyInfo($_('maps.export.reduced'));
			else notifySuccess($_('maps.export.done', { values: { count: rendered.files.length } }));
		} catch (error) {
			notifyError(error);
		} finally {
			busy = false;
		}
	}
</script>

<div class="map-export" data-testid="map-export">
	<Select
		id="{uid}-legend"
		size="sm"
		labelText={$_('maps.export.legend')}
		bind:selected={legend}
		data-testid="map-export-legend"
	>
		<SelectItem value="right" text={$_('maps.export.legendRight')} />
		<SelectItem value="separate" text={$_('maps.export.legendSeparate')} />
	</Select>
	<ActionButton
		kind="tertiary"
		size="small"
		icon={Download}
		write={false}
		loading={busy}
		onclick={() => void run()}
		testid="map-export-button"
	>
		{$_('maps.export.button')}
	</ActionButton>
</div>

<style>
	.map-export {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		align-items: flex-end;
	}
	.map-export :global(.bx--select) {
		width: auto;
	}
</style>
