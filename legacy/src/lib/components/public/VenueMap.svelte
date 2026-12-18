<script lang="ts">
	import { t } from '#lib/i18n/index.ts';

	interface Props {
		image: string;
		width: number | null;
		height: number | null;
	}

	let { image, width, height }: Props = $props();
</script>

<!-- Port of templates/maps/map.html.twig (PUB-005). -->
<figure class="mt-4 mb-0">
	<figcaption class="h6">
		<i class="fas fa-map-location-dot" aria-hidden="true"></i>
		{$t('event.venue_map')}
	</figcaption>
	<img
		src={image}
		alt={$t('event.venue_map')}
		width={width ?? undefined}
		height={height ?? undefined}
		class="img-fluid rounded border"
		style="max-height: 800px; width: auto; height: auto"
	/>
</figure>
