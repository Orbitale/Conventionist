# Instances (application Tauri uniquement)

> **Archive.** Ce document décrit une version de Conventionist dont le code a été supprimé du dépôt
> (dernier état : commit `bef2e56`). Il ne décrit pas l'application actuelle : voir
> `docs/FUNCTIONAL-SPECS.md`, `docs/ARCHITECTURE.md` et `docs/API-CONTRACT.md`.

L'application Tauri (bureau et mobile) peut gérer plusieurs **instances** de Conventionist. Une
instance a deux paramètres :

- un **nom**, choisi par l'utilisateur ;
- un **mode d'exécution** :
  - `local` : base SQLite sur l'appareil, commandes Rust (comportement historique de l'app Tauri) ;
  - `remote` : un serveur Conventionist « web » (Node.js, `pnpm build:web`) joignable à une **URL**.

Choisir une instance n'est **pas** s'authentifier. L'authentification reste celle du backend de
l'instance :

- instance distante : les comptes du serveur (`login`, `logout`, `register`… de `docs/COMMANDS.md`
  §9), exactement comme sur le site web ;
- instance locale : le backend Rust (aujourd'hui l'administrateur local, `LOCAL_USER`; une future
  commande `login` Rust s'y branchera sans changer ce document).

Les builds `web` et `demo` ne sont pas concernés : ils n'ont ni registre d'instances ni sélecteur.

## 1. Registre (Rust, `src-tauri/src/instances.rs`)

Fichier JSON `instances.json` dans le répertoire de configuration de l'app
(`app.path().app_config_dir()`), écrit de façon atomique (fichier temporaire + renommage) :

```json
{
  "version": 1,
  "active_id": "<id>",
  "instances": [
    { "id": "<uuid>", "name": "Conventionist", "kind": "local", "url": null, "created_at": "YYYY-MM-DD HH:MM:SS" },
    { "id": "<uuid>", "name": "Festival 2027", "kind": "remote", "url": "https://conv.example.org", "created_at": "…" }
  ],
  "tokens": { "<remote instance id>": "<session token>" }
}
```

- **Premier lancement** (fichier absent) : une instance locale nommée `Conventionist` est créée et
  active. Elle utilise **la base existante** (`conventionist.db` du répertoire de données, chemin
  inchangé) : une installation existante garde ses données. Les autres instances locales ont
  chacune leur base : `instances/<id>.db` dans le répertoire de données.
- Il y a **toujours** une instance active ; on ne peut pas supprimer l'instance active.
- Les jetons de session des instances distantes restent dans le registre (côté Rust) : le
  JavaScript ne les voit jamais. Le registre est écrit en mode `0600` sous Unix.
- L'instance créée au premier lancement a l'identifiant fixe `00000000-0000-4000-8000-000000000000` :
  c'est lui qui la lie à la base historique ; si le registre est perdu, l'instance par défaut
  recréée retrouve donc ses données.
- Champ interne optionnel `last_local_id` (jamais renvoyé au JavaScript) : la dernière instance
  locale utilisée, pour ouvrir une base au démarrage quand l'instance active est distante.
- Registre illisible : il est renommé `instances.json.invalid` et un registre par défaut est
  recréé (les bases ne sont pas touchées). Registre incohérent : réparé (instance active manquante
  → la première, URL des instances locales → `null`, jetons d'instances non distantes retirés).

## 2. Commandes Tauri de l'application

Ces commandes ne font pas partie du contrat partagé (`docs/COMMANDS.md`) : elles n'existent que dans
l'app Tauri, ne sont pas dans le registre TS et ne passent jamais par une instance distante.
Erreurs au format habituel `{ code, message, violations? }`.

| Commande | Paramètres | Résultat | Erreurs |
|---|---|---|---|
| `list_instances` | — | `InstancesState` | — |
| `add_instance` | `payload: InstancePayload` | `Instance` | `validation_failed` |
| `update_instance` | `instanceId`, `payload: InstancePayload` | `Instance` | `not_found`, `validation_failed` (`kind` ne change pas : `validators.cannot_change`) |
| `remove_instance` | `instanceId`, `deleteData: boolean` | `null` | `not_found`, `conflict` `errors.instance_active` |
| `select_instance` | `instanceId` | `Instance` | `not_found`, `internal` (base locale impossible à ouvrir) |
| `remote_call` | `command: string`, `params: object` | le JSON du serveur | voir §3 |

Types (TS, `src/lib/types.ts`) :

```ts
type InstanceKind = 'local' | 'remote';
interface Instance { id: string; name: string; kind: InstanceKind; url: string | null;
  created_at: string; logged_in: boolean } // logged_in : remote avec jeton ; toujours false en local
interface InstancesState { active_id: string; instances: Instance[] } // ordre : created_at, puis nom
interface InstancePayload { name: string; kind: InstanceKind; url?: string | null }
```

Validation de `InstancePayload` (violations dans cet ordre) :

- `name` : espaces de début et de fin retirés ; vide → `validators.name_blank` ; > 100 caractères → `validators.too_long`
  `{max: 100}` ; déjà utilisé par une autre instance (sans casse) → `validators.instance_name_taken` ;
- `kind` : autre que `local`/`remote` → `invalid_params` ;
- `url` (remote seulement, ignorée et stockée `null` en local) : vide → `validators.url_blank` ;
  pas une URL absolue `http`/`https` avec hôte, ou avec identifiants, requête ou fragment →
  `validators.url_invalid`. Normalisée : schéma et hôte en minuscules, `/` final retiré
  (`https://Conv.Example.org/app/` → `https://conv.example.org/app`).

`update_instance` d'une URL distante différente efface le jeton de cette instance.
`remove_instance` avec `deleteData: true` sur une instance locale supprime sa base (`.db`, `-wal`,
`-shm`) ; la base historique `conventionist.db` n'est supprimée que si `deleteData` est vrai aussi.

`select_instance` :

- instance locale : ouvre (ou crée) sa base, applique les migrations, insère l'administrateur
  local, puis **remplace** la connexion de `DbState` (les commandes suivantes utilisent cette base)
  et remet la session à l'administrateur local ;
- instance distante : rien n'est ouvert ; les commandes passent par `remote_call`.
- puis enregistre `active_id`. Le front recharge entièrement l'application après un changement.

Au démarrage, `DbState` ouvre la base de l'instance active si elle est locale (sinon la base de la
dernière instance locale utilisée, ou la base historique, pour que l'état géré existe toujours).

## 3. `remote_call` (instance distante active)

Le front appelle `invoke('remote_call', { command, params })` au lieu de `invoke(command, params)`.
Rust (crate `reqwest`, TLS rustls, seulement avec la feature `app`) envoie :

```
POST {url}/api/commands/{command}
Content-Type: application/json
Accept: application/json
X-Conventionist-Client: app
Authorization: Bearer <jeton>        (si l'instance en a un)
<params en JSON>
```

- `params` est optionnel (`null` ou absent → `{}`). Le nom de commande doit respecter
  `[a-z0-9_]+` (sinon `{ code: 'invalid_params', status: 0 }`) : il ne peut pas modifier le chemin
  de la requête. Instance active non distante → `{ code: 'conflict', message:
  'errors.instance_not_remote', status: 0 }`. Les redirections ne sont pas suivies (une réponse
  3xx devient `internal` avec son statut).
- Réponse 2xx : le corps JSON est renvoyé tel quel (corps vide → `null`).
- Réponse d'erreur : le corps `{ error: { code, message, violations?, blocking? } }` est rejeté
  sous la forme `{ code, message, violations?, blocking?, status }` ; un corps illisible →
  `{ code: 'internal', message: 'errors.internal', status }` ; 413 →
  `{ code: 'payload_too_large', message: 'errors.payload_too_large', status: 413 }`.
- Serveur injoignable (DNS, connexion, TLS, délai de 30 s) →
  `{ code: 'network', message: 'errors.network', status: 0 }`.
- **Jeton** : si la réponse porte l'en-tête `X-Conventionist-Session`, sa valeur devient le jeton
  de l'instance (valeur vide → jeton effacé). Une réponse 401 efface aussi le jeton.
- Aucune autre instance ne reçoit jamais ce jeton ; il n'est envoyé qu'à l'URL de son instance.

## 4. Serveur web (`src/hooks.server.ts`, `src/lib/server/auth/`)

- La session est lue depuis le cookie `conventionist_session` **ou** depuis
  `Authorization: Bearer <jeton>` (même table `sessions`, même hachage, même renouvellement
  glissant). Le cookie reste prioritaire s'il est valide.
- Quand la requête porte `X-Conventionist-Client: app`, chaque fois que le serveur pose le cookie de
  session (connexion, inscription/vérification qui connecte) il ajoute l'en-tête
  `X-Conventionist-Session: <jeton>` ; quand il l'efface (`logout`, session invalide), il ajoute
  `X-Conventionist-Session:` vide.
- Les liens envoyés par e-mail (vérification, mot de passe oublié) restent des pages du site web :
  l'app ouvre le site de l'instance dans le navigateur pour ces parcours.

- Précisions d'implémentation : le jeton Bearer est accepté avec ou sans
  `X-Conventionist-Client` ; l'en-tête vide n'est envoyé qu'aux clients `app`, jamais quand un
  jeton Bearer valide reste utilisable, et le nouveau jeton d'une connexion l'emporte sur
  l'effacement. Un `login` raté répond 422 (et non 401) : il n'efface pas le jeton de l'app.

## 5. Interface (build `tauri`)

- `src/lib/instances.svelte.ts` : état de l'instance active, chargé une fois au démarrage
  (`list_instances`) avant le premier `api_call`.
- Le comportement de l'interface dépend du **backend effectif** et plus seulement de la cible de
  build : `accountsEnabled()` = cible `web`, ou cible `tauri` avec une instance distante active.
  Les écrans de comptes (connexion, inscription, déconnexion, gestion des utilisateurs, garde du
  back-office) suivent `accountsEnabled()` ; les écrans « locaux » (réinitialisation des données
  de démonstration) suivent l'inverse.
- `api_call` (cible `tauri`) : instance locale → `invoke(command, params)` ; instance distante →
  `invoke('remote_call', { command, params })`, erreurs converties en `ApiError` avec le `status`
  renvoyé.
- Page **Instances** (`/{locale}/instances`) : liste, instance active, ajout (nom, mode, URL),
  modification, suppression (avec la case « supprimer aussi les données locales »), bouton
  « Utiliser » qui sélectionne puis recharge l'app sur `/`. Accessible depuis un sélecteur
  d'instance dans la barre de navigation publique et dans le back-office (build `tauri` seulement).
- Instance distante injoignable : message d'erreur réseau habituel, avec un lien vers la page
  Instances.
- Précisions d'implémentation :
  - pages des liens reçus par e-mail (vérification, réinitialisation) sur une instance distante :
    elles affichent l'URL correspondante du site de l'instance avec un bouton « copier » (pas
    d'ouverture automatique du navigateur : aucun plugin d'ouverture n'est installé) ;
  - instance distante injoignable : bandeau d'avertissement dans le layout racine, avec un lien
    vers la page Instances ;
  - si `list_instances` échoue, l'app retombe sur le backend local ;
  - les traductions sont sous `app_instances.*`.
