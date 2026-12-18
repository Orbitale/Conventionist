<script lang="ts">
	/** Application et instance incompatibles (FS MOB-04) : lecture seule, et quoi faire. */
	import { _ } from 'svelte-i18n';
	import { instances } from './instances.svelte.ts';

	const active = $derived(instances.active);
</script>

{#if active && active.compatibility !== 'compatible'}
	<p class="incompatible" role="status" data-testid="incompatible-instance">
		<strong>{$_(`mobile.compatibility.${active.compatibility}.title`)}</strong>
		{$_(`mobile.compatibility.${active.compatibility}.text`, {
			values: {
				client: instances.clientVersion,
				required: active.minClientVersion,
				api: active.apiVersion
			}
		})}
	</p>
{/if}

<style>
	.incompatible {
		margin: 0;
		padding: 0.75rem 1rem;
		/* Couleurs fixes, contrastées dans les deux thèmes (blanc sur #a2191f : 8,1:1). */
		background: #a2191f;
		color: #fff;
		font-size: 0.875rem;
	}
	strong {
		font-weight: 600;
	}
</style>
