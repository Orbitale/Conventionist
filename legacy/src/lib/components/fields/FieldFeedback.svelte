<script lang="ts">
	import { t } from '#lib/i18n/index.ts';
	import type { Violation } from '#lib/types.ts';

	interface Props {
		id: string;
		errors?: Violation[];
		help?: string;
	}

	let { id, errors = [], help }: Props = $props();
</script>

{#if errors.length}
	<div class="invalid-feedback d-block" id="{id}-errors">
		{#each errors as error, index (index)}
			<div>{$t(error.message, error.params)}</div>
		{/each}
	</div>
{/if}
{#if help}
	<div class="form-text" id="{id}-help">{help}</div>
{/if}
