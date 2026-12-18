<script lang="ts">
	/**
	 * Second facteur (FS CPT-10, SEC-26) : clé en QR code dessiné sur l'appareil, vérification d'un
	 * premier code, puis codes de secours montrés UNE fois.
	 */
	import Copy from 'carbon-icons-svelte/lib/Copy.svelte';
	import Download from 'carbon-icons-svelte/lib/Download.svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { saveFile } from '#lib/api/files.ts';
	import { disableTotp, enableTotp, setupTotp } from '#lib/api/generated/endpoints/totp/totp.ts';
	import { withReauthentication } from '#lib/session/reauth.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { confirm, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { notifyAccountError, submitting } from './errors.ts';
	import Notice from './Notice.svelte';
	import QrCode from './QrCode.svelte';
	import Section from './Section.svelte';
	import StatusTag from './StatusTag.svelte';
	import type { Me } from './types.ts';

	let { me, onchanged }: { me: Me; onchanged: () => Promise<void> } = $props();

	let setup = $state.raw<{ secret: string; uri: string }>();
	let codes = $state.raw<string[]>();
	let busy = $state(false);

	const grouped = $derived(setup?.secret.replace(/(.{4})(?=.)/g, '$1 ') ?? '');

	async function start() {
		busy = true;
		try {
			const { secret, uri } = await withReauthentication(() => api(setupTotp({})));
			if (secret && uri) setup = { secret, uri };
		} catch (error) {
			notifyAccountError(error);
		} finally {
			busy = false;
		}
	}

	const form = createForm({
		initial: { code: '' },
		validate: ({ code }) => ({
			code: /^\d{6}$/.test(code.replace(/\s/g, '')) ? undefined : $_('account.totp.codeInvalid')
		}),
		submit: ({ code }) =>
			submitting(withReauthentication(() => api(enableTotp({ code: code.replace(/\s/g, '') })))),
		onSuccess: async ({ recoveryCodes }) => {
			codes = recoveryCodes ?? [];
			setup = undefined;
			form.reset({ code: '' });
			notifySuccess($_('account.totp.enabled'));
			await onchanged();
		}
	});

	async function disable() {
		const accepted = await confirm({
			title: $_('account.totp.disableTitle'),
			message: $_('account.totp.disableText'),
			confirmLabel: $_('account.totp.disable'),
			danger: true
		});
		if (!accepted) return;
		busy = true;
		try {
			await withReauthentication(() => api(disableTotp({})));
			codes = undefined;
			notifySuccess($_('account.totp.disabled'));
			await onchanged();
		} catch (error) {
			notifyAccountError(error);
		} finally {
			busy = false;
		}
	}

	async function copy() {
		try {
			await navigator.clipboard.writeText((codes ?? []).join('\n'));
			notifySuccess($_('account.totp.copied'));
		} catch {
			// Presse-papiers refusé : les codes restent affichés et téléchargeables.
		}
	}

	const download = () =>
		saveFile(
			new Blob([`${(codes ?? []).join('\n')}\n`], { type: 'text/plain' }),
			`${$_('account.totp.filename')}.txt`
		);
</script>

<Section title={$_('account.totp.title')} intro={$_('account.totp.text')} testid="totp-panel">
	{#snippet actions()}
		<StatusTag
			tone={me.totpEnabled ? 'success' : 'neutral'}
			label={$_(me.totpEnabled ? 'account.totp.on' : 'account.totp.off')}
			testid="totp-state"
		/>
	{/snippet}

	{#if codes}
		<div role="status">
			<Notice title={$_('account.totp.codesTitle')} tone="warning" testid="recovery-codes">
				<p>{$_('account.totp.codesText')}</p>
				<ol>
					{#each codes as code (code)}<li><code>{code}</code></li>{/each}
				</ol>
				<div class="buttons">
					<ActionButton
						kind="tertiary"
						size="field"
						icon={Copy}
						write={false}
						onclick={() => void copy()}
					>
						{$_('account.totp.copy')}
					</ActionButton>
					<ActionButton
						kind="tertiary"
						size="field"
						icon={Download}
						write={false}
						onclick={() => void download()}
					>
						{$_('account.totp.download')}
					</ActionButton>
					<ActionButton
						size="field"
						write={false}
						onclick={() => (codes = undefined)}
						testid="codes-kept"
					>
						{$_('account.totp.kept')}
					</ActionButton>
				</div>
			</Notice>
		</div>
	{/if}

	{#if me.totpEnabled}
		{#if me.superAdmin}
			<p>{$_('account.totp.required')}</p>
		{:else}
			<ActionButton
				kind="danger-tertiary"
				loading={busy}
				onclick={() => void disable()}
				testid="totp-disable"
			>
				{$_('account.totp.disable')}
			</ActionButton>
		{/if}
	{:else if setup}
		<ol class="steps">
			<li>
				<p>{$_('account.totp.step1')}</p>
				<QrCode text={setup.uri} label={$_('account.totp.qr')} />
				<p class="secret">
					{$_('account.totp.manual')}
					<code data-testid="totp-secret">{grouped}</code>
				</p>
			</li>
			<li>
				<p>{$_('account.totp.step2')}</p>
				<Form
					{form}
					label={$_('account.totp.title')}
					submitLabel={$_('account.totp.verify')}
					guard={false}
				>
					<TextField
						{form}
						name="code"
						label={$_('account.totp.code')}
						autocomplete="one-time-code"
						maxlength={10}
						required
					/>
					{#snippet actions()}
						<ActionButton kind="secondary" write={false} onclick={() => (setup = undefined)}>
							{$_('ui.confirm.cancel')}
						</ActionButton>
					{/snippet}
				</Form>
			</li>
		</ol>
	{:else}
		<ActionButton kind="tertiary" loading={busy} onclick={() => void start()} testid="totp-setup">
			{$_('account.totp.enable')}
		</ActionButton>
	{/if}
</Section>

<style>
	ol {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(11rem, 1fr));
		gap: 0.5rem 1.5rem;
		margin: 1rem 0 0 1.5rem;
		list-style: decimal;
	}
	code {
		font-family: 'IBM Plex Mono', monospace;
		font-size: 1rem;
		overflow-wrap: anywhere;
	}
	.buttons {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
	}
	.steps {
		grid-template-columns: minmax(0, 1fr);
		gap: 1.5rem;
	}
	.steps p {
		margin-bottom: 0.75rem;
	}
	.secret {
		margin-top: 0.75rem;
	}
	.secret code {
		display: block;
		font-weight: 600;
	}
</style>
