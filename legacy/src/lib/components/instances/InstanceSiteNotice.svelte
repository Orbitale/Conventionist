<script lang="ts">
	import AuthCard from '#lib/components/auth/AuthCard.svelte';
	import { t } from '#lib/i18n/index.ts';
	import { toast } from '#lib/toast.svelte.ts';

	interface Props {
		/** Address of the page on the website of the active remote instance. */
		url: string;
	}

	let { url }: Props = $props();

	// docs/INSTANCES.md §4: the pages of the e-mail links (verification, password reset) rely on
	// the browser's cookies: in the app, they are opened on the instance's website.
	async function copy() {
		try {
			await navigator.clipboard.writeText(url);
			toast($t('app_instances.site_notice.copied'));
		} catch {
			// No clipboard access: the address stays selectable.
		}
	}
</script>

<AuthCard title={$t('app_instances.site_notice.title')}>
	<p>{$t('app_instances.site_notice.message')}</p>
	<p class="user-select-all text-break font-monospace bg-body-tertiary p-2 rounded">
		<a href={url} target="_blank" rel="noopener noreferrer">{url}</a>
	</p>
	<button type="button" class="btn btn-outline-secondary" onclick={copy}>
		<i class="fas fa-copy" aria-hidden="true"></i>
		{$t('app_instances.site_notice.copy')}
	</button>
</AuthCard>
