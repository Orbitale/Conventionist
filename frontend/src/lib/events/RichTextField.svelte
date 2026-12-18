<script lang="ts" generics="T extends FormValues">
	/**
	 * Texte mis en forme (paragraphes, gras, italique, listes, liens — RT-07), relié à un formulaire.
	 * La valeur est toujours nettoyée par la même liste blanche que l'affichage ; le serveur nettoie
	 * de nouveau. Collage : texte seul.
	 */
	import Link from 'carbon-icons-svelte/lib/Link.svelte';
	import ListBulleted from 'carbon-icons-svelte/lib/ListBulleted.svelte';
	import ListNumbered from 'carbon-icons-svelte/lib/ListNumbered.svelte';
	import TextBold from 'carbon-icons-svelte/lib/TextBold.svelte';
	import TextItalic from 'carbon-icons-svelte/lib/TextItalic.svelte';
	import { _ } from 'svelte-i18n';
	import { sanitizeRichText } from '#lib/session/sanitize.ts';
	import type { FormController, FormValues } from '#lib/ui/form/form.svelte.ts';

	let {
		form,
		name,
		label,
		help = ''
	}: { form: FormController<T>; name: keyof T & string; label: string; help?: string } = $props();

	const uid = $props.id();
	const id = $derived(`${uid}-${name}`);
	const error = $derived(form.errorFor(name));
	const describedBy = $derived(
		[help ? `${id}-help` : '', error ? `${id}-error` : ''].filter(Boolean).join(' ') || undefined
	);
	let editor = $state<HTMLElement>();
	let linking = $state(false);
	let linkUrl = $state('');
	let linkError = $state(false);
	let range: Range | undefined;

	const COMMANDS = [
		{ command: 'bold', icon: TextBold, key: 'bold' },
		{ command: 'italic', icon: TextItalic, key: 'italic' },
		{ command: 'insertUnorderedList', icon: ListBulleted, key: 'bullets' },
		{ command: 'insertOrderedList', icon: ListNumbered, key: 'numbers' }
	];

	$effect(() => form.registerField(name, { label, id }));

	const current = () => String(form.values[name] ?? '');
	const clean = (html: string) => {
		const value = sanitizeRichText(html);
		return value.replace(/<[^>]*>|&nbsp;|\s/g, '') === '' ? '' : value;
	};

	// Valeur changée de l'extérieur (chargement, « recharger ») : jamais pendant la frappe.
	$effect(() => {
		const value = current();
		if (!editor || clean(editor.innerHTML) === clean(value)) return;
		// Contenu éditable que Svelte ne gère pas ; HTML reconstruit nœud par nœud par sanitize.ts.
		// eslint-disable-next-line svelte/no-dom-manipulating, no-restricted-syntax -- voir ci-dessus
		editor.innerHTML = clean(value);
	});

	function read() {
		if (editor) (form.values as FormValues)[name] = clean(editor.innerHTML);
	}

	// `execCommand` est déprécié sans remplaçant : tous les navigateurs visés le prennent en charge,
	// et c'est lui qui alimente l'historique d'annulation natif.
	function run(command: string, value?: string) {
		editor?.focus();
		document.execCommand('defaultParagraphSeparator', false, 'p');
		document.execCommand(command, false, value);
		read();
	}

	/** Gras et italique au clavier : tous les navigateurs n'ont pas ces raccourcis ici (Firefox). */
	function shortcut(event: KeyboardEvent) {
		if (!(event.ctrlKey || event.metaKey) || event.altKey || event.shiftKey) return;
		const command = { b: 'bold', i: 'italic' }[event.key.toLowerCase()];
		if (!command) return;
		event.preventDefault();
		run(command);
	}

	function openLink() {
		const selection = window.getSelection();
		range =
			selection?.rangeCount && editor?.contains(selection.anchorNode)
				? selection.getRangeAt(0)
				: undefined;
		linkUrl = '';
		linkError = false;
		linking = true;
	}

	function applyLink() {
		const url = linkUrl.trim();
		if (!/^(https:\/\/|mailto:)\S+$/i.test(url)) {
			linkError = true;
			return;
		}
		linking = false;
		editor?.focus();
		const selection = window.getSelection();
		if (range && selection) {
			selection.removeAllRanges();
			selection.addRange(range);
		}
		if (range && !range.collapsed) run('createLink', url);
		else {
			const text = document.createElement('a');
			text.href = url;
			text.textContent = url;
			run('insertHTML', text.outerHTML);
		}
	}

	function paste(event: ClipboardEvent) {
		event.preventDefault();
		document.execCommand('insertText', false, event.clipboardData?.getData('text/plain') ?? '');
	}
</script>

<div class="bx--form-item rich">
	<span class="bx--label" id="{id}-label">{label} {$_('ui.form.optional')}</span>
	<div class="toolbar" role="group" aria-label={$_('events.richText.toolbar')}>
		{#each COMMANDS as { command, icon: Icon, key } (command)}
			<button
				type="button"
				aria-label={$_(`events.richText.${key}`)}
				title={$_(`events.richText.${key}`)}
				onmousedown={(event) => event.preventDefault()}
				onclick={() => run(command)}
			>
				<Icon size={16} />
			</button>
		{/each}
		<button
			type="button"
			aria-label={$_('events.richText.link')}
			title={$_('events.richText.link')}
			aria-expanded={linking}
			onclick={openLink}
		>
			<Link size={16} />
		</button>
	</div>
	{#if linking}
		<div class="link">
			<label class="bx--label" for="{id}-link">{$_('events.richText.linkUrl')}</label>
			<div class="link-row">
				<!-- svelte-ignore a11y_autofocus (champ ouvert par une action explicite) -->
				<input
					id="{id}-link"
					class="bx--text-input"
					type="url"
					autofocus
					placeholder="https://"
					bind:value={linkUrl}
					aria-invalid={linkError}
					aria-describedby={linkError ? `${id}-link-error` : undefined}
					onkeydown={(event) => {
						if (event.key === 'Enter') {
							event.preventDefault();
							applyLink();
						} else if (event.key === 'Escape') {
							linking = false;
							editor?.focus();
						}
					}}
				/>
				<button type="button" class="text" onclick={applyLink}>
					{$_('events.richText.linkApply')}
				</button>
				<button type="button" class="text" onclick={() => (linking = false)}>
					{$_('ui.confirm.cancel')}
				</button>
			</div>
			{#if linkError}
				<p class="error" id="{id}-link-error" role="alert">{$_('events.richText.linkInvalid')}</p>
			{/if}
		</div>
	{/if}
	<div
		{id}
		bind:this={editor}
		class={['editor', { invalid: error !== undefined }]}
		contenteditable="true"
		role="textbox"
		tabindex="0"
		aria-multiline="true"
		aria-labelledby="{id}-label"
		aria-describedby={describedBy}
		aria-invalid={error !== undefined}
		oninput={read}
		onkeydown={shortcut}
		onfocus={() => document.execCommand('defaultParagraphSeparator', false, 'p')}
		onpaste={paste}
		data-testid={`rich-${name}`}
	></div>
	{#if help}<p class="bx--form__helper-text" id="{id}-help">{help}</p>{/if}
	{#if error}<p class="error" id="{id}-error">{error}</p>{/if}
</div>

<style>
	.rich {
		align-items: stretch;
	}
	.toolbar {
		display: flex;
		flex-wrap: wrap;
		border: 1px solid var(--cds-border-subtle, #c6c6c6);
		border-bottom: 0;
	}
	button {
		display: inline-flex;
		align-items: center;
		justify-content: center;
		min-width: 2.5rem;
		min-height: 2.5rem;
		border: 0;
		background: none;
		color: var(--cds-text-primary, #161616);
		cursor: pointer;
	}
	button:hover {
		background: var(--cds-layer-hover, #e8e8e8);
	}
	button:focus-visible,
	.editor:focus {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: -2px;
	}
	button.text {
		padding: 0 0.75rem;
	}
	.link {
		padding: 0.75rem;
		border: 1px solid var(--cds-border-subtle, #c6c6c6);
		border-bottom: 0;
	}
	.link-row {
		display: flex;
		flex-wrap: wrap;
	}
	.link-row input {
		flex: 1 1 12rem;
		width: auto;
	}
	.editor {
		min-height: 9rem;
		max-height: 28rem;
		padding: 0.75rem 1rem;
		overflow-y: auto;
		border-bottom: 1px solid var(--cds-border-strong, #8d8d8d);
		background: var(--cds-field, #f4f4f4);
		color: var(--cds-text-primary, #161616);
		line-height: 1.5;
		overflow-wrap: anywhere;
	}
	.editor.invalid {
		outline: 2px solid var(--cds-support-error, #da1e28);
		outline-offset: -2px;
	}
	.editor :global(p) {
		margin-bottom: 0.75rem;
		font-size: inherit;
	}
	.editor :global(ul),
	.editor :global(ol) {
		margin: 0 0 0.75rem 1.5rem;
	}
	.editor :global(ul) {
		list-style: disc;
	}
	.editor :global(ol) {
		list-style: decimal;
	}
	.editor :global(strong),
	.editor :global(b) {
		font-weight: 600;
	}
	.editor :global(em),
	.editor :global(i) {
		font-style: italic;
	}
	.editor :global(a) {
		color: var(--cds-link-primary, #0f62fe);
	}
	.error {
		margin-top: 0.25rem;
		color: var(--cds-text-error, #da1e28);
		font-size: 0.75rem;
	}
</style>
