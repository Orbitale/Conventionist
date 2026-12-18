<script lang="ts">
	/**
	 * Bouton d'action. Par défaut c'est une ÉCRITURE : hors ligne il est désactivé et relié à
	 * l'explication du bandeau hors ligne (FS HL-04). Passer `write={false}` pour une action qui
	 * ne modifie rien (ouvrir un panneau, télécharger depuis le cache…).
	 */
	import { Button } from 'carbon-components-svelte';
	import type { Component, Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { OFFLINE_HINT_ID } from '#lib/offline/hints.ts';
	import { network } from '#lib/offline/network.svelte.ts';

	let {
		children,
		onclick = undefined,
		kind = 'primary',
		size = undefined,
		type = 'button',
		icon = undefined,
		disabled = false,
		loading = false,
		write = true,
		testid = undefined
	}: {
		children: Snippet;
		onclick?: (event: MouseEvent) => void;
		kind?: 'primary' | 'secondary' | 'tertiary' | 'ghost' | 'danger' | 'danger-tertiary';
		size?: 'small' | 'field' | 'lg' | 'xl';
		type?: 'button' | 'submit';
		// eslint-disable-next-line @typescript-eslint/no-explicit-any
		icon?: Component<any>;
		disabled?: boolean;
		loading?: boolean;
		write?: boolean;
		testid?: string;
	} = $props();

	const offlineBlocked = $derived(write && !network.online);
</script>

<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
<Button
	{kind}
	{size}
	{type}
	{icon}
	disabled={disabled || loading || offlineBlocked}
	aria-describedby={offlineBlocked ? OFFLINE_HINT_ID : undefined}
	title={offlineBlocked ? $_('offline.writeDisabled') : undefined}
	data-testid={testid}
	data-offline-disabled={offlineBlocked ? '' : undefined}
	on:click={(event) => onclick?.(event)}
>
	{@render children()}
</Button>
