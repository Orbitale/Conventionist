<script lang="ts">
	import { availableLocales, chooseLocale, locale, rememberLocale, t } from '#lib/i18n/index.ts';
	import Dropdown from './Dropdown.svelte';

	interface Props {
		/** URL of the current page in a locale; omit to switch the locale in place (backoffice). */
		hrefFor?: (code: string) => string;
		buttonClass?: string;
	}

	let { hrefFor, buttonClass = 'nav-link' }: Props = $props();
</script>

<Dropdown id="locale" label={$t('common.language')} {buttonClass} end>
	{#snippet button()}
		<i class="fas fa-language" aria-hidden="true"></i>
		<span class="ms-1">{$t(`locale.${$locale}`)}</span>
	{/snippet}
	{#snippet children(close)}
		{#each availableLocales as code (code)}
			<li>
				{#if code === $locale}
					<span class="dropdown-item active" aria-current="true" lang={code}>
						{$t(`locale.${code}`)}
					</span>
				{:else if hrefFor}
					<a
						class="dropdown-item"
						href={hrefFor(code)}
						hreflang={code}
						lang={code}
						onclick={() => {
							// The page of the link sets the locale (N-01: not before the navigation).
							rememberLocale(code);
							close();
						}}
					>
						{$t(`locale.${code}`)}
					</a>
				{:else}
					<button
						type="button"
						class="dropdown-item"
						lang={code}
						onclick={() => {
							chooseLocale(code);
							close();
						}}
					>
						{$t(`locale.${code}`)}
					</button>
				{/if}
			</li>
		{/each}
	{/snippet}
</Dropdown>
