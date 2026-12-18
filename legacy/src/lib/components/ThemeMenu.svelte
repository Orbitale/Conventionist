<script lang="ts">
	import { t } from '#lib/i18n/index.ts';
	import { setTheme, theme, THEME_MODES, type ThemeMode } from '#lib/stores/theme.svelte.ts';
	import Dropdown from './Dropdown.svelte';

	let { buttonClass = 'nav-link' }: { buttonClass?: string } = $props();

	const ICONS: Record<ThemeMode, string> = {
		auto: 'fas fa-circle-half-stroke',
		light: 'fas fa-sun',
		dark: 'fas fa-moon'
	};
</script>

<Dropdown id="theme" label={$t('theme.label')} {buttonClass} end>
	{#snippet button()}
		<i class={ICONS[theme.mode]} aria-hidden="true"></i>
		<span class="d-lg-none ms-1">{$t('theme.label')}</span>
	{/snippet}
	{#snippet children(close)}
		{#each THEME_MODES as mode (mode)}
			<li>
				<button
					type="button"
					class="dropdown-item"
					class:active={theme.mode === mode}
					aria-pressed={theme.mode === mode}
					onclick={() => {
						setTheme(mode);
						close();
					}}
				>
					<i class="{ICONS[mode]} fa-fw" aria-hidden="true"></i>
					{$t(`theme.${mode}`)}
				</button>
			</li>
		{/each}
	{/snippet}
</Dropdown>
