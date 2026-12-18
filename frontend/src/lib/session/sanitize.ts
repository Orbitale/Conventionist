/**
 * Assainissement CÔTÉ CLIENT de tout HTML reçu de l'API (SEC-08, SEC-20) : même liste blanche que
 * le serveur, appliquée une seconde fois parce qu'une application mobile peut être connectée à une
 * instance hostile.
 *
 * Balises admises : `p`, `br`, `strong`, `em`, `ul`, `ol`, `li`, `a[href]` ; aucun autre attribut ;
 * `href` en `https:` ou `mailto:` ; liens rendus avec `rel="noopener noreferrer nofollow"` ; l'hôte
 * de destination est affiché à côté d'un lien dont le texte ressemble à une autre adresse.
 *
 * L'arbre est RECONSTRUIT à partir de nœuds neufs : rien de l'entrée (attribut, espace de noms,
 * commentaire) ne survit par défaut.
 */
import { withoutInvisible } from '#lib/i18n/invisible.ts';

const ALLOWED = new Set(['p', 'br', 'strong', 'em', 'ul', 'ol', 'li', 'a']);
/** Équivalents sémantiques courants, convertis plutôt que perdus. */
const RENAMED: Record<string, string> = { b: 'strong', i: 'em' };
/** Éléments supprimés AVEC leur contenu (le reste est remplacé par son contenu). */
const DROPPED = new Set([
	'script',
	'style',
	'template',
	'iframe',
	'object',
	'embed',
	'noscript',
	'svg',
	'math',
	'head',
	'title',
	'textarea',
	'select',
	'option',
	'audio',
	'video',
	'canvas',
	'form',
	'input',
	'button',
	'link',
	'meta',
	'base'
]);
const REL = 'noopener noreferrer nofollow';
const MAX_DEPTH = 32;

/** `href` admis : `https:` ou `mailto:`, absolu, sans identifiants ; sinon `undefined`. */
export function safeHref(raw: string | null | undefined): string | undefined {
	if (!raw) return undefined;
	const trimmed = raw.trim();
	// Un navigateur ignore tabulations et sauts de ligne DANS le schéma : on les refuse.
	// eslint-disable-next-line no-control-regex
	if (/[\u0000-\u001f\u007f]/.test(trimmed)) return undefined;
	let url: URL;
	try {
		url = new URL(trimmed);
	} catch {
		return undefined;
	}
	if (url.protocol === 'mailto:') return mailAddress(url) === undefined ? undefined : url.href;
	if (url.protocol !== 'https:' || url.username !== '' || url.password !== '') return undefined;
	return url.href;
}

/** Adresse d'un lien `mailto:`, ou `undefined` si son encodage est invalide (`mailto:%ZZ`). */
function mailAddress(url: URL): string | undefined {
	try {
		return decodeURIComponent(url.pathname).toLowerCase();
	} catch {
		return undefined;
	}
}

const URL_LIKE =
	/^(?:[a-z][a-z0-9+.-]*:\/\/)?((?:[\p{L}\p{M}\p{N}-]+\.)+\p{L}[\p{L}\p{M}\p{N}-]+)(?::\d+)?(?:[/?#]\S*)?$/iu;
const AROUND = /^[^\p{L}\p{N}]+|[^\p{L}\p{N}/]+$/gu;

/** Hôte lu dans un mot du texte, sous la forme que comparerait le navigateur (punycode compris). */
function shownHost(word: string): string | undefined {
	const host = URL_LIKE.exec(word.replace(AROUND, ''))?.[1];
	if (!host) return undefined;
	try {
		return new URL(`https://${host}`).hostname.replace(/^www\./, '');
	} catch {
		return undefined;
	}
}

/**
 * Destination à afficher à côté du lien si son texte montre une AUTRE adresse que sa cible
 * (« https://ma-banque.example » pointant ailleurs), sinon `undefined`. L'adresse est cherchée dans
 * chaque mot, puis dans le texte sans espaces, une fois retirés les caractères invisibles.
 */
export function misleadingTarget(text: string, href: string): string | undefined {
	const words = withoutInvisible(text.normalize('NFKC').replace(/\s+/g, ' ')).trim().split(' ');
	const label = words.join('');
	const url = new URL(href);
	if (url.protocol === 'mailto:') {
		const address = mailAddress(url) ?? url.pathname;
		const shown = /^[^\s@]+@[^\s@]+$/.test(label) ? label.toLowerCase() : undefined;
		return shown !== undefined && shown !== address ? address : undefined;
	}
	const inWords = words.map(shownHost).filter((host) => host !== undefined);
	const hosts = inWords.length > 0 ? inWords : [shownHost(label)];
	const realHost = url.hostname.replace(/^www\./, '');
	return hosts.some((host) => host !== undefined && host !== realHost) ? url.hostname : undefined;
}

function copyChildren(source: Node, target: Node, output: Document, depth: number): void {
	if (depth > MAX_DEPTH) return;
	for (const child of Array.from(source.childNodes)) {
		if (child.nodeType === Node.TEXT_NODE) {
			target.appendChild(output.createTextNode(child.nodeValue ?? ''));
			continue;
		}
		if (child.nodeType !== Node.ELEMENT_NODE) continue;

		const element = child as Element;
		const original = element.localName.toLowerCase();
		if (DROPPED.has(original)) continue;
		const name = RENAMED[original] ?? original;

		if (!ALLOWED.has(name) || element.namespaceURI !== 'http://www.w3.org/1999/xhtml') {
			// Balise non admise : on garde son contenu, pas elle.
			copyChildren(element, target, output, depth + 1);
			continue;
		}

		if (name === 'a') {
			const href = safeHref(element.getAttribute('href'));
			if (!href) {
				copyChildren(element, target, output, depth + 1);
				continue;
			}
			const link = output.createElement('a');
			link.setAttribute('href', href);
			link.setAttribute('rel', REL);
			copyChildren(element, link, output, depth + 1);
			target.appendChild(link);
			const shown = misleadingTarget(link.textContent ?? '', href);
			if (shown) target.appendChild(output.createTextNode(` (→ ${shown})`));
			continue;
		}

		const clean = output.createElement(name);
		if (name !== 'br') copyChildren(element, clean, output, depth + 1);
		target.appendChild(clean);
	}
}

/** Rend un HTML ne contenant que la liste blanche. Sans DOM (tests Node, rendu serveur) : texte échappé. */
export function sanitizeRichText(html: string | null | undefined): string {
	if (!html) return '';
	if (typeof DOMParser === 'undefined' || typeof document === 'undefined') {
		return html.replace(/[&<>"']/g, (char) => `&#${char.charCodeAt(0)};`);
	}
	// Document inerte : ni script exécuté, ni ressource chargée pendant l'analyse.
	const parsed = new DOMParser().parseFromString(html, 'text/html');
	const output = document.implementation.createHTMLDocument('');
	const container = output.createElement('div');
	copyChildren(parsed.body, container, output, 0);
	return container.innerHTML;
}
