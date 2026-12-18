<script lang="ts">
	/** Thème clair ou sombre de cet appareil (FS P-7). */
	import { RadioButton, RadioButtonGroup } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { setTheme, theme, THEMES } from '#lib/ui/theme.svelte.ts';
	import Section from './Section.svelte';
</script>

<Section title={$_('account.theme.title')} intro={$_('account.theme.text')} testid="theme-panel">
	<RadioButtonGroup
		legendText={$_('account.theme.title')}
		hideLegend
		name="theme"
		bind:selected={
			() => theme.current,
			(value: string | number | undefined) => {
				const next = THEMES.find((candidate) => candidate === value);
				if (next && next !== theme.current) setTheme(next);
			}
		}
	>
		{#each THEMES as value (value)}
			<RadioButton {value} labelText={$_(`account.theme.${value}`)} />
		{/each}
	</RadioButtonGroup>
</Section>
