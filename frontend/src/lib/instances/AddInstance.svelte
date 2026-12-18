<script lang="ts">
	/**
	 * Ajout d'une instance par son adresse (FS MOB-02) : l'application la vérifie, montre à qui on
	 * s'apprête à faire confiance (nom, hôte, logo), puis l'enregistre et l'ouvre.
	 */
	import { TextInput } from 'carbon-components-svelte';
	import { tick } from 'svelte';
	import { _ } from 'svelte-i18n';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { errorText } from '#lib/ui/feedback.svelte.ts';
	import InstanceLogo from './InstanceLogo.svelte';
	import { addInstance, imageBlob, openInstance } from './instances.svelte.ts';
	import { native, type InstanceProbe } from './native.ts';

	let url = $state('');
	let error = $state<string>();
	let busy = $state(false);
	let found = $state<InstanceProbe>();
	let foundTitle = $state<HTMLElement>();
	const logo = $derived(found?.logo ? imageBlob(found.logo) : null);

	const focusField = () => document.getElementById('instance-url')?.focus();

	async function attempt(action: () => Promise<void>) {
		busy = true;
		error = undefined;
		try {
			await action();
		} catch (reason) {
			error = errorText(reason);
			found = undefined;
			await tick();
		} finally {
			busy = false;
		}
		if (error) {
			await tick();
			focusField();
		}
	}

	async function check(event: SubmitEvent) {
		event.preventDefault();
		if (busy) return;
		if (url.trim() === '') {
			error = $_('mobile.instances.urlRequired');
			focusField();
			return;
		}
		await attempt(async () => {
			found = await native.probeInstance(url.trim());
			await tick();
			foundTitle?.focus();
		});
	}

	async function use() {
		const probe = found;
		if (!probe) return;
		await attempt(() =>
			probe.registeredId ? openInstance(probe.registeredId) : addInstance(probe.baseUrl)
		);
	}

	async function edit() {
		found = undefined;
		await tick();
		focusField();
	}
</script>

{#if found}
	<div class="found" data-testid="instance-found">
		<h2 bind:this={foundTitle} tabindex="-1">{$_('mobile.instances.found')}</h2>
		<div class="identity">
			<InstanceLogo name={found.info.name} {logo} />
			<div>
				<p class="name">{found.info.name}</p>
				<p class="host">{found.host}</p>
			</div>
		</div>
		{#if found.registeredId}
			<p>{$_('mobile.instances.already')}</p>
		{:else if found.compatibility !== 'compatible'}
			<p class="refused" data-testid="instance-incompatible">
				{$_(`mobile.errors.${found.compatibility}`)}
			</p>
		{:else}
			<p>{$_('mobile.instances.confirm')}</p>
		{/if}
		<div class="actions">
			{#if found.registeredId || found.compatibility === 'compatible'}
				<ActionButton
					write={!found.registeredId}
					loading={busy}
					testid="instance-use"
					onclick={() => void use()}
				>
					{$_(found.registeredId ? 'mobile.instances.openExisting' : 'mobile.instances.use')}
				</ActionButton>
			{/if}
			<ActionButton kind="ghost" write={false} disabled={busy} onclick={() => void edit()}>
				{$_('mobile.instances.edit')}
			</ActionButton>
		</div>
	</div>
{:else}
	<form onsubmit={check} novalidate data-testid="add-instance">
		<TextInput
			id="instance-url"
			bind:value={url}
			type="url"
			inputmode="url"
			autocomplete="url"
			autocapitalize="none"
			spellcheck="false"
			enterkeyhint="go"
			labelText={$_('mobile.instances.url')}
			helperText={$_('mobile.instances.urlHelp')}
			invalid={error !== undefined}
			invalidText={error}
		/>
		<ActionButton type="submit" loading={busy} testid="instance-check">
			{$_('mobile.instances.check')}
		</ActionButton>
	</form>
{/if}
<p class="progress" role="status">{busy ? $_('mobile.instances.checking') : ''}</p>

<style>
	form {
		display: grid;
		gap: 1.25rem;
		justify-items: start;
		max-width: 30rem;
	}
	form :global(.bx--form-item) {
		width: 100%;
	}
	.found {
		padding: 1rem;
		background: var(--cds-layer, #f4f4f4);
	}
	h2 {
		margin-bottom: 0.75rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	h2:focus {
		outline: none;
	}
	.identity {
		display: flex;
		gap: 1rem;
		align-items: center;
		margin-bottom: 1rem;
	}
	.identity > div {
		min-width: 0;
		overflow-wrap: anywhere;
	}
	.name {
		font-weight: 600;
	}
	.host {
		color: var(--cds-text-secondary, #525252);
	}
	.refused {
		font-weight: 600;
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		margin-top: 1rem;
	}
	.progress {
		min-height: 1.5rem;
		margin-top: 0.75rem;
		font-size: 0.875rem;
	}
</style>
