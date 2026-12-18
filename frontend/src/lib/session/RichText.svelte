<script lang="ts">
	/**
	 * SEUL composant autorisé à utiliser `{@html}` (SEC-08, règle de lint `svelte/no-at-html-tags`).
	 * Affiche un texte mis en forme reçu de l'API (description d'évènement ou d'activité, mentions
	 * légales, politique de confidentialité) après assainissement côté client (SEC-20).
	 * Tout autre champ est du texte brut : l'afficher avec `{valeur}`.
	 */
	import { sanitizeRichText } from './sanitize.ts';

	let { html, class: className = undefined }: { html: string | null | undefined; class?: string } =
		$props();

	const safe = $derived(sanitizeRichText(html));
</script>

<div class={['rich-text', className]} data-testid="rich-text">
	<!-- eslint-disable-next-line svelte/no-at-html-tags -- contenu assaini par sanitizeRichText (SEC-08) -->
	{@html safe}
</div>

<style>
	.rich-text :global(p) {
		margin-block: 0 1rem;
	}
	.rich-text :global(ul),
	.rich-text :global(ol) {
		margin: 0 0 1rem 1.5rem;
	}
	.rich-text :global(ul) {
		list-style: disc;
	}
	.rich-text :global(ol) {
		list-style: decimal;
	}
	.rich-text :global(strong) {
		font-weight: 600;
	}
	.rich-text :global(em) {
		font-style: italic;
	}
	.rich-text :global(a) {
		color: var(--cds-link-primary, #0f62fe);
		text-decoration: underline;
		overflow-wrap: anywhere;
	}
</style>
