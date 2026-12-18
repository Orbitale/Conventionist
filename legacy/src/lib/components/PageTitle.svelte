<script lang="ts">
	import { t } from '#lib/i18n/index.ts';
	import { documentTitle } from './page-title.ts';

	interface Props {
		/** Most specific first: `["Edit", "CPC", "Event venues"]`; empty values are skipped. */
		parts?: (string | null | undefined)[];
		/** Back-office page: "Administration" is added before the application name. */
		admin?: boolean;
	}

	let { parts = [], admin = false }: Props = $props();

	// Q-05: every page names itself (tabs, history, bookmarks, shared links).
	let title = $derived(documentTitle([...parts, admin ? $t('admin.title') : null, $t('app.name')]));
</script>

<svelte:head>
	<title>{title}</title>
</svelte:head>
