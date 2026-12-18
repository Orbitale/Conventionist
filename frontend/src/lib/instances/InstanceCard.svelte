<script lang="ts">
	/** Une instance enregistrée : nom, hôte, état, actions (FS MOB-02, MOB-03). */
	import { Modal, Tag, TextInput } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { confirm, notifyError, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import { loadLogo, openInstance, removeInstance, renameInstance } from './instances.svelte.ts';
	import InstanceLogo from './InstanceLogo.svelte';
	import type { InstanceView } from './native.ts';

	let { instance }: { instance: InstanceView } = $props();

	const uid = $props.id();
	let logo = $state<Blob | null>(null);
	let renaming = $state(false);
	let name = $state('');
	let busy = $state(false);

	$effect(() => {
		let current = true;
		void loadLogo(instance)
			.then((blob) => {
				if (current) logo = blob;
			})
			.catch(() => undefined);
		return () => (current = false);
	});

	async function run(action: () => Promise<void>) {
		busy = true;
		try {
			await action();
		} catch (error) {
			notifyError(error);
		} finally {
			busy = false;
		}
	}

	function startRename() {
		name = instance.label ?? '';
		renaming = true;
	}

	const rename = () =>
		run(async () => {
			await renameInstance(instance.id, name.trim());
			renaming = false;
			notifySuccess($_('mobile.instances.renamed'));
		});

	async function remove() {
		const confirmed = await confirm({
			title: $_('mobile.instances.removeTitle', { values: { name: instance.name } }),
			message: $_('mobile.instances.removeText', { values: { host: instance.host } }),
			danger: true,
			confirmLabel: $_('mobile.instances.remove')
		});
		if (!confirmed) return;
		await run(async () => {
			await removeInstance(instance);
			notifySuccess($_('mobile.instances.removed'));
		});
	}
</script>

<article class={{ active: instance.active }} data-testid="instance-card">
	<div class="identity">
		<InstanceLogo name={instance.name} {logo} />
		<div class="names">
			<h3>{instance.name}</h3>
			<p class="host">{instance.host}</p>
			<p class="tags">
				{#if instance.active}<Tag type="blue">{$_('mobile.instances.current')}</Tag>{/if}
				{#if instance.loggedIn}<Tag type="green">{$_('mobile.instances.loggedIn')}</Tag>{/if}
				{#if instance.demo}<Tag type="purple">{$_('mobile.instances.demo')}</Tag>{/if}
			</p>
		</div>
	</div>
	<!-- Aucune de ces actions n'écrit sur l'instance : possibles aussi hors ligne. -->
	<div class="actions">
		<ActionButton
			kind="primary"
			size="field"
			write={false}
			disabled={busy}
			testid="instance-open"
			onclick={() => void run(() => openInstance(instance.id))}
		>
			{$_('mobile.instances.open')}<span class="bx--visually-hidden">&nbsp;{instance.name}</span>
		</ActionButton>
		<ActionButton
			kind="ghost"
			size="field"
			write={false}
			disabled={busy}
			testid="instance-rename"
			onclick={startRename}
		>
			{$_('mobile.instances.rename')}<span class="bx--visually-hidden">&nbsp;{instance.name}</span>
		</ActionButton>
		<ActionButton
			kind="danger-tertiary"
			size="field"
			write={false}
			disabled={busy}
			testid="instance-remove"
			onclick={() => void remove()}
		>
			{$_('mobile.instances.remove')}<span class="bx--visually-hidden">&nbsp;{instance.name}</span>
		</ActionButton>
	</div>
</article>

{#if renaming}
	<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
	<Modal
		open
		size="sm"
		hasForm
		modalHeading={$_('mobile.instances.renameTitle')}
		primaryButtonText={$_('mobile.instances.rename')}
		primaryButtonDisabled={busy}
		secondaryButtonText={$_('ui.confirm.cancel')}
		iconDescription={$_('ui.close')}
		selectorPrimaryFocus={`#${CSS.escape(`${uid}-name`)}`}
		on:click:button--secondary={() => (renaming = false)}
		on:submit={() => void rename()}
		on:close={() => (renaming = false)}
	>
		<form
			onsubmit={(event) => {
				event.preventDefault();
				void rename();
			}}
		>
			<TextInput
				id={`${uid}-name`}
				bind:value={name}
				maxlength={80}
				labelText={$_('mobile.instances.name')}
				helperText={$_('mobile.instances.nameHelp', { values: { name: instance.instanceName } })}
			/>
		</form>
	</Modal>
{/if}

<style>
	article {
		padding: 1rem;
		border-inline-start: 3px solid transparent;
		background: var(--cds-layer, #f4f4f4);
	}
	.active {
		border-inline-start-color: var(--cds-interactive, #0f62fe);
	}
	.identity {
		display: flex;
		gap: 1rem;
	}
	.names {
		min-width: 0;
		overflow-wrap: anywhere;
	}
	h3 {
		font-size: 1rem;
		font-weight: 600;
	}
	.host {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.tags :global(.bx--tag:first-child) {
		margin-inline-start: 0;
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		margin-top: 0.75rem;
	}
</style>
