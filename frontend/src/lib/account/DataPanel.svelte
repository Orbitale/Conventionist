<script lang="ts">
	/** Télécharger ses données (FS CPT-06) : un fichier JSON, jamais conservé dans le cache. */
	import Download from 'carbon-icons-svelte/lib/Download.svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { saveFile } from '#lib/api/files.ts';
	import { exportMyData } from '#lib/api/generated/endpoints/my-data/my-data.ts';
	import { withReauthentication } from '#lib/session/reauth.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import { notifyAccountError } from './errors.ts';
	import Section from './Section.svelte';

	let busy = $state(false);

	async function download() {
		busy = true;
		try {
			const { data } = await withReauthentication(() => api(exportMyData({})));
			const day = new Date().toISOString().slice(0, 10);
			await saveFile(
				new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' }),
				`${$_('account.data.filename')}-${day}.json`
			);
			notifySuccess($_('account.data.done'));
		} catch (error) {
			notifyAccountError(error);
		} finally {
			busy = false;
		}
	}
</script>

<Section title={$_('account.data.title')} intro={$_('account.data.text')} testid="data-panel">
	<ActionButton
		kind="tertiary"
		icon={Download}
		loading={busy}
		onclick={() => void download()}
		testid="export-data"
	>
		{$_('account.data.action')}
	</ActionButton>
</Section>
