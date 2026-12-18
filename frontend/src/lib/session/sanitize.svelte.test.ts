import { describe, expect, it } from 'vitest';
import { render } from 'vitest-browser-svelte';
import { page } from 'vitest/browser';
import RichText from './RichText.svelte';
import { misleadingTarget, safeHref, sanitizeRichText } from './sanitize.ts';

declare global {
	interface Window {
		__xss?: number;
	}
}

describe('assainissement côté client du HTML reçu de l’API (SEC-08, SEC-20)', () => {
	it('garde la liste blanche et rien d’autre', () => {
		const clean = sanitizeRichText(
			'<p>Un <strong>texte</strong> <em>mis</em> en forme<br>sur deux lignes</p>' +
				'<ul><li>a</li></ul><ol><li>b</li></ol>'
		);

		expect(clean).toBe(
			'<p>Un <strong>texte</strong> <em>mis</em> en forme<br>sur deux lignes</p>' +
				'<ul><li>a</li></ul><ol><li>b</li></ol>'
		);
	});

	it('retire tous les attributs, sauf href sur un lien', () => {
		expect(sanitizeRichText('<p class="x" style="color:red" onclick="alert(1)" id="y">t</p>')).toBe(
			'<p>t</p>'
		);
		expect(
			sanitizeRichText('<a href="https://asso.test/a" target="_blank" onclick="x()">lien</a>')
		).toBe('<a href="https://asso.test/a" rel="noopener noreferrer nofollow">lien</a>');
	});

	it.each([
		['<script>window.__xss = 1</script>', ''],
		['<img src=x onerror="window.__xss = 1">', ''],
		['<svg><script>window.__xss = 1</script></svg>', ''],
		['<svg onload="window.__xss = 1"></svg>', ''],
		['<iframe src="javascript:window.__xss = 1"></iframe>', ''],
		['<style>*{display:none}</style>', ''],
		['<math><mi xlink:href="javascript:alert(1)">x</mi></math>', ''],
		['<form action="https://evil.test"><input name="password"></form>', ''],
		['<noscript><p title="</noscript><img src=x onerror=alert(1)>">', '<p></p>'],
		['<template><script>window.__xss = 1</script></template>', ''],
		['<object data="x"></object><embed src="x">', ''],
		['<a href="javascript:window.__xss = 1">clic</a>', 'clic'],
		['<a href="JaVaScRiPt:alert(1)">clic</a>', 'clic'],
		['<a href="java\tscript:alert(1)">clic</a>', 'clic'],
		['<a href=" javascript:alert(1)">clic</a>', 'clic'],
		['<a href="data:text/html,<script>alert(1)</script>">clic</a>', 'clic'],
		['<a href="vbscript:x">clic</a>', 'clic'],
		['<a href="http://asso.test">clic</a>', 'clic'],
		['<a href="//evil.test">clic</a>', 'clic'],
		['<a href="/relatif">clic</a>', 'clic'],
		['<a href="https://user:pass@evil.test">clic</a>', 'clic'],
		['<a>sans cible</a>', 'sans cible'],
		['<div><span>bloc</span></div>', 'bloc'],
		['<h1>Titre</h1>', 'Titre'],
		['<b>gras</b> <i>italique</i>', '<strong>gras</strong> <em>italique</em>'],
		['<!-- commentaire --><p>t</p>', '<p>t</p>'],
		['<p>t<!--[if IE]><script>alert(1)</script><![endif]--></p>', '<p>t</p>']
	])('neutralise %s', (hostile, expected) => {
		expect(sanitizeRichText(hostile)).toBe(expected);
	});

	it("n'exécute rien pendant l'analyse", () => {
		window.__xss = 0;
		sanitizeRichText('<img src="x" onerror="window.__xss = 1"><script>window.__xss = 2</script>');
		expect(window.__xss).toBe(0);
	});

	it('accepte https et mailto, rien d’autre', () => {
		expect(safeHref('https://asso.test/page?x=1')).toBe('https://asso.test/page?x=1');
		expect(safeHref('mailto:contact@asso.test')).toBe('mailto:contact@asso.test');
		expect(safeHref('http://asso.test')).toBeUndefined();
		expect(safeHref('ftp://asso.test')).toBeUndefined();
		expect(safeHref('')).toBeUndefined();
		expect(safeHref(null)).toBeUndefined();
	});

	it("affiche l'hôte réel à côté d'un lien dont le texte ressemble à une autre adresse", () => {
		expect(
			sanitizeRichText('<a href="https://evil.test/login">https://ma-banque.example</a>')
		).toBe(
			'<a href="https://evil.test/login" rel="noopener noreferrer nofollow">https://ma-banque.example</a> (→ evil.test)'
		);
		expect(misleadingTarget('www.asso.test', 'https://asso.test/x')).toBeUndefined();
		expect(misleadingTarget('Notre site', 'https://asso.test')).toBeUndefined();
		expect(misleadingTarget('ma-banque.example/compte', 'https://evil.test')).toBe('evil.test');
		expect(misleadingTarget('a@asso.test', 'mailto:b@evil.test')).toBe('b@evil.test');
		expect(misleadingTarget('a@asso.test', 'mailto:a@asso.test')).toBeUndefined();
	});

	it('borne la profondeur d’imbrication', () => {
		const deep = '<em>'.repeat(200) + 'x' + '</em>'.repeat(200);
		expect(sanitizeRichText(deep).match(/<em>/g)?.length).toBeLessThanOrEqual(34);
	});

	it('une valeur absente donne une chaîne vide', () => {
		expect(sanitizeRichText(null)).toBe('');
		expect(sanitizeRichText(undefined)).toBe('');
	});
});

describe('RichText, seul composant à utiliser {@html}', () => {
	it('affiche la charge d’une API hostile sans rien exécuter', async () => {
		window.__xss = 0;
		await render(RichText, {
			html:
				'<p>Bonjour <strong>à tous</strong></p>' +
				'<img src="x" onerror="window.__xss = 1">' +
				'<script>window.__xss = 2</script>' +
				'<a href="javascript:window.__xss = 3">piège</a>'
		});

		const rendered = page.getByTestId('rich-text');
		await expect.poll(() => rendered.query()?.textContent ?? '').toMatch(/^Bonjour à touspiège$/);
		await new Promise((resolve) => setTimeout(resolve, 50));

		expect(window.__xss).toBe(0);
		expect(rendered.element().querySelector('img, script, a')).toBeNull();
		expect(rendered.element().querySelector('strong')?.textContent).toBe('à tous');
	});
});
