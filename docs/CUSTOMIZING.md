# Personnaliser le site public de votre instance

Ce guide s'adresse à une personne qui installe Conventionist pour son association et connaît un peu
[Svelte](https://svelte.dev). Il explique comment :

1. [créer une page](#1-créer-une-page) ;
2. [l'ajouter au menu ou au pied de page](#2-ajouter-la-page-au-menu) ;
3. [changer le nom et le logo](#3-changer-le-nom-et-le-logo) ;
4. [mettre en ligne](#4-vérifier-et-mettre-en-ligne) ;
5. [mettre à jour Conventionist sans perdre vos pages](#5-mettre-à-jour-conventionist).

**Sans toucher au code**, vous pouvez déjà régler dans l'application (Organisation → Instance →
Réglages) : le nom de l'instance, l'adresse de contact, les mentions légales et la politique de
confidentialité.

## Ce qui est à vous

| Fichier ou dossier | Contenu |
| --- | --- |
| `frontend/src/routes/[locale=locale]/(site)/(custom)/` | vos pages |
| `frontend/src/site.config.ts` | votre menu, votre pied de page, votre nom et votre logo |
| `frontend/static/` | vos images (ajoutez des fichiers, ne remplacez pas ceux qui existent) |

Conventionist réserve ces emplacements aux instances. Modifier un autre fichier reste possible,
mais une mise à jour peut alors entrer en conflit avec votre changement.

> L'application mobile n'affiche ni vos pages ni ce menu : elle peut se connecter à plusieurs
> instances.

## 1. Créer une page

Une page est un dossier qui contient un fichier `+page.svelte`. **Le nom du dossier devient
l'adresse.** Partez de l'exemple fourni, depuis la racine du dépôt :

```bash
cp -r "frontend/src/lib/site/example/a-propos" \
      "frontend/src/routes/[locale=locale]/(site)/(custom)/"
```

La page répond à `/fr/a-propos` et à `/en/a-propos`. Les dossiers entre parenthèses n'apparaissent
pas dans l'adresse. Le fichier ressemble à ceci :

```svelte
<script lang="ts">
	import { locale } from 'svelte-i18n';
	import AppLink from '#lib/ui/AppLink.svelte';
	import Page from '#lib/ui/Page.svelte';

	const texts = {
		fr: { title: 'À propos', text: 'Nous organisons un festival de jeux.' },
		en: { title: 'About', text: 'We run a games festival.' }
	};
	const text = $derived($locale === 'en' ? texts.en : texts.fr);
</script>

<Page title={text.title}>
	<p>{text.text}</p>
	<p><AppLink to="/" class="bx--link">Accueil</AppLink></p>
</Page>
```

À savoir :

- **`Page`** affiche le titre principal et celui de l'onglet. Une page a un seul titre principal :
  commencez vos sous-titres à `<h2>`.
- **`AppLink`** fait un lien vers une page du site. Écrivez l'adresse sans la langue : `/a-propos`,
  pas `/fr/a-propos`.
- **Images** : déposez le fichier dans `frontend/static/` (par exemple `static/equipe.jpg`), puis
  écrivez `<img src="/equipe.jpg" alt="Notre équipe devant le stand" />`. Le texte `alt` décrit
  l'image aux personnes qui ne la voient pas.
- **Adresses déjà prises** : `e`, `link`, `legal`, `privacy`, `contact`, `registrations`, `account`
  et `manage`. Ne donnez pas ces noms à vos dossiers.

## 2. Ajouter la page au menu

Ouvrez `frontend/src/site.config.ts` et ajoutez une ligne à `menu` :

```ts
export default defineSiteConfig({
	menu: [
		{ label: 'nav.site.home', to: '/' },
		{ label: 'public.recover.title', to: '/registrations' },
		{ label: { fr: 'À propos', en: 'About' }, to: '/a-propos' }
	],
	footer: [
		{ label: 'site.contact.title', to: '/contact' },
		{ label: 'site.legal.title', to: '/legal' },
		{ label: 'site.privacy.title', to: '/privacy' },
		{ label: { fr: 'Notre association', en: 'Our association' }, href: 'https://asso.example' }
	]
});
```

- `label` : le texte, dans chaque langue. Les libellés comme `'nav.site.home'` sont des textes déjà
  traduits par Conventionist : gardez-les tels quels.
- `to` : une page de ce site, sans la langue.
- `href` : un autre site, en `https://`. Les liens externes s'affichent **seulement dans le pied de
  page**.

L'ordre des lignes est l'ordre d'affichage. Gardez les mentions légales et la politique de
confidentialité dans le pied de page : les formulaires y renvoient.

## 3. Changer le nom et le logo

Le nom affiché est celui de l'instance (réglages de l'application). Pour en afficher un autre sur le
site public, ou pour ajouter un logo, complétez `site.config.ts` :

```ts
export default defineSiteConfig({
	name: 'Les Ludophiles',
	logo: { src: '/logo-association.svg', alt: 'Les Ludophiles' },
	menu: [/* … */],
	footer: [/* … */]
});
```

Déposez le fichier dans `frontend/static/logo-association.svg`. Le logo mesure 32 pixels de haut à
l'écran ; préférez un SVG lisible sur fond clair **et** sur fond sombre.

## 4. Vérifier et mettre en ligne

```bash
make start            # base de données et API de développement
make dev              # le site, rechargé à chaque enregistrement
make lint-frontend    # signale les erreurs avant la mise en ligne
```

Vos pages font partie du site construit : reconstruisez l'image après chaque changement.

```bash
docker compose --env-file .env.prod -f compose.prod.yaml up -d --build
```

## 5. Mettre à jour Conventionist

Gardez vos changements dans **votre propre branche Git** :

```bash
git switch -c mon-association
git add "frontend/src/routes/[locale=locale]/(site)/(custom)" frontend/src/site.config.ts frontend/static
git commit -m "Pages de mon association"
```

Pour chaque mise à jour, sauvegardez d'abord la base de données, puis :

```bash
git fetch origin
git merge origin/main
make lint-frontend
docker compose --env-file .env.prod -f compose.prod.yaml up -d --build
```

- Le dossier `(custom)/` n'est pas modifié par les mises à jour.
- Si Git annonce un conflit dans `site.config.ts`, gardez votre version avec
  `git checkout --ours frontend/src/site.config.ts`, puis
  `git add frontend/src/site.config.ts` et `git commit`.
- Si `make lint-frontend` signale une de vos pages, un composant a changé : comparez-la avec la page
  d'exemple `frontend/src/lib/site/example/a-propos/+page.svelte`, toujours à jour.

## Sécurité : à lire avant d'ajouter un script

Le site public, l'espace personnel et l'organisation partagent la même adresse. **Un script tiers
ajouté à une page (statistiques, bouton de réseau social, carte, messagerie) peut agir au nom des
personnes connectées**, y compris des administrateurs.

- N'ajoutez pas de script tiers. La politique de sécurité du site bloque d'ailleurs les scripts
  d'autres domaines ; ne l'assouplissez pas.
- Pour une vidéo, une carte ou un réseau social, mettez un lien.
- N'utilisez pas `{@html …}` : la vérification du code le refuse.
- Ne mettez aucun mot de passe ni clé dans une page : tout le monde peut lire son contenu.
