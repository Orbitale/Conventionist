# Matrice de droits

Référence : `docs/SECURITY.md` §3. Un fichier YAML par ressource dit, pour **chaque opération**,
**chaque acteur** et **chaque état de référence**, le code de réponse attendu et la liste exacte des
champs renvoyés. L'exécuteur (`tests/Security/MatrixTest.php`, groupe PHPUnit `matrix`) joue chaque
case contre l'API réelle.

    make test-matrix AGENT=<agent>                      # toute la matrice + couverture du routeur
    make test-matrix AGENT=<agent> RESOURCE=venue,event # seulement ces fichiers (sans la couverture)

## Ce que l'exécuteur vérifie

1. **Chaque case** : pour chacun des acteurs de `Matrix/Actor.php`, le code de réponse est celui de
   la ligne. Toute case vide est un échec : un fichier qui ne nomme pas tous les acteurs pour une
   (opération, état) est refusé au chargement, comme un acteur cité deux fois.
2. **Champs** : une réponse 2xx avec un corps est comparée à la liste **exacte** de `fields`
   (récursive : `member[].id`, `relations[].label`). Champ en trop ou manquant = échec. Les clés
   JSON-LD (`@id`, `@type`, `@context`) et l'enveloppe de collection sont ignorées.
3. **Refus sans effet** : après un 401, 403 ou 404, la base est identique (empreinte de toutes les
   tables, hors `audit_log` et `login_throttle`), aucun e-mail n'est parti, aucun fichier n'est créé,
   et le corps ne contient que les clés d'un problème (`type`, `title`, `status`, `detail`, `code`).
4. **Autorisation avant validation** (SEC-02) : sur une écriture refusée, la même requête avec un
   champ inconnu en plus reçoit **le même refus** — jamais 400 ni 422.
5. **Deux transports** : chaque acteur passe par le jeton d'application (`Bearer`) ; un quart des
   couples (opération, acteur), choisi de façon stable, est rejoué par le cookie du site.
6. **CSRF** (SEC-13) : chaque écriture est rejouée par un acteur autorisé avec le cookie sans
   `Origin`, avec une mauvaise origine, sans `X-Conventionist-Client`, et avec cookie + `Bearer` :
   403, 403, 403, 400 et aucun effet.
7. **Couverture** (`testEveryRouteIsInTheMatrixOrJustified`) : la table de routage **complète** est
   parcourue. Chaque route est soit une opération présente dans un fichier, soit une entrée de la
   liste fermée `_public-routes.yaml` (avec sa justification), soit une opération du contrat
   **encore non implémentée**. Une opération implémentée sans ligne fait échouer la commande.
8. **OpenAPI = routeur** (`testOpenApiAndRouterDescribeTheSameOperations`).

### Opérations non implémentées (501)

Une opération dont le `provider` (lecture) ou le `processor` (écriture) est encore
`App\State\NotImplemented\NotImplementedProvider` / `NotImplementedProcessor` est reconnue
automatiquement : elle n'a pas à figurer dans la matrice, et la liste est écrite à chaque exécution
dans `backend/var/matrix/not-implemented.txt`. Dès que vous branchez le vrai traitement, la
couverture exige sa ligne ; à l'inverse, une ligne pour une opération encore 501 est une erreur.

## Format d'un fichier

```yaml
resource: venue                 # = nom du fichier
states: [default, archived]     # liste fermée des états de référence ; `default` = monde tel quel

operations:
    getVenue:                   # operationId (openapi: new Operation(operationId: …))
        fs: LIEU-03             # exigence de FUNCTIONAL-SPECS qui justifie la ligne (obligatoire)
        request:
            params: { id: '@venueA' }          # variables d'URL ; '@nom' = objet du monde de référence
            query: { page: 1 }                 # paramètres de requête
            body: { name: Salle des fêtes }    # corps JSON (écritures)
            files: { file: 'png:16x16' }       # envoi multipart : champ → fichier fabriqué (Tooling/UploadFixtures.php)
            actors:                            # variantes par acteur (remplacent params/query/body)
                SA: { body: { name: Salle, totpCode: '@totpCode' } }
        cells:
            default:  { 200: [GL, AD_GL, SA], 404: ['@members', -GL, -AD_GL, SA_NO_TOTP], 401: ['@unauthenticated'] }
            archived: { 404: ['@authenticated'], 401: ['@unauthenticated'] }
        fields: [id, name, address, 'floors[].id', 'floors[].name', 'settings.*']
        # ou, si les champs dépendent de l'acteur :
        # fields: { GL: [id, name, internalNote], SA: [id, name, internalNote], PA_OWNER: [id, name] }
```

- `cells` : `état → code → acteurs`. Groupes : `@anonymous` (sans jeton), `@invalid_session`
  (compte non vérifié, désactivé, session révoquée : **401 partout**, même sur une opération
  publique), `@unauthenticated` (les deux précédents), `@members` (comptes actifs hors SA),
  `@authenticated` (`@members` + SA + SA_NO_TOTP), `@public` (`@anonymous` + `@authenticated`),
  `@everyone`. `-ACTEUR` retire un acteur des groupes déjà cités dans la même liste. Il n'y a pas de
  « tous les autres » implicite. Une opération publique s'écrit
  `{ 200: ['@public'], 401: ['@invalid_session'] }`.
- `fields` : `chemin.*` déclare un dictionnaire libre (ses clés ne sont pas comparées). Les
  sous-champs d'une liste vide ou d'un objet nul ne sont pas comptés manquants.
- `request.files` (opérations `multipart/form-data` seulement) : chaque champ reçoit un fichier
  fabriqué par `Tooling/UploadFixtures.php` — `png:16x16`, `jpeg:LxH`, `webp:LxH`, `text:…`.
- Réponse **binaire** (image, PDF, CSV : opération dont les formats de sortie ne contiennent pas de
  JSON) : la requête part avec `Accept: */*`, seul le code est vérifié, aucun `fields` n'est attendu.
  Les en-têtes et le contenu se vérifient par un test ciblé (`ApiTester::download()`, `content()`).
- `checkNoEffect: false` : désactive la comparaison de la base après refus, à réserver à une
  opération dont le refus écrit volontairement (compteur d'essais) — justifiez-le en commentaire.
- `awaiting: "raison"` : la ligne est écrite mais pas encore exécutable (dépendance d'un autre
  chantier) ; le test est marqué « incomplet » avec la raison. À retirer dès que possible.
- Refus : 404 quand l'existence de l'objet ne doit pas être révélée (SEC-03, `Deny::AS_NOT_FOUND`),
  403 quand l'objet est connu de l'acteur ou que la ressource est globale, 401 sans session.
- Si le SA doit se ré-authentifier (`RECENT_AUTH`), sa session du monde de référence est récente.

## Le monde de référence

`World/MatrixWorld.php` construit, pour chaque case, deux associations symétriques A et B et un
compte par acteur (deux sessions chacun : site et application). Le socle
(`World/AccountWorldContributor.php`) fournit :

| Nom | Objet |
|---|---|
| `user<ACTEUR>` | compte de l'acteur (`@userGL`, `@userPA_OWNER`…) |
| `venueA`, `venueB` | lieux ; GL et AD_GL gèrent A, GL_OTHER gère B, ORGANIZER est autorisé sur A |
| `eventA` (publié), `eventA2` (brouillon, lieu A), `eventB` (publié, lieu B) | GE, GE_OTHER, GE_OTHER_VENUE les gèrent |
| `teamA`, `teamA2`, `teamB` | RE et RE_VOLUNTEER mènent A, RE_OTHER mène A2 |
| `verifyToken`, `resetToken`, `accountInvitationToken`, `emailChangeConfirmToken`, `emailChangeCancelToken`, `unsubscribeToken` | jetons de liens de compte |
| `sandboxInvitation`, `sandboxInvitationToken`, `sandboxType` | invitation de test de GL vers PA_OWNER |
| `password`, `totpCode` | mot de passe commun des comptes, code TOTP courant de SA |

### Ajouter les objets de votre domaine

Créez `tests/<Domaine>/World/<Nom>WorldContributor.php` (classe
`App\Tests\<Domaine>\World\<Nom>WorldContributor implements WorldContributor`) : il est découvert
automatiquement et exécuté par `order()` croissant (socle : 0).

```php
public function build(MatrixWorld $world): void
{
    $event = $world->get('eventA');                       // objet déjà créé par le socle
    $activity = new Activity($event, 'Atelier A', $world->user(Actor::AN), $world->now());
    $world->em()->persist($activity);
    $world->set('activityA', $activity);                  // désormais '@activityA' dans les YAML
}

public function applyState(MatrixWorld $world, string $resource, string $state): bool
{
    if ('activity' === $resource && 'cancelled' === $state) {
        $world->get('activityA')->cancel($world->now());
        return true;                                      // état pris en charge
    }
    return false;
}
```

Règles : symétrie (ce que vous créez pour A, créez-le pour B) ; rattachez les acteurs de votre
domaine (BE_*, AN*, CO_HOST*, PA_*, FORMER_MANAGER) à **leurs** comptes ; un lien signé se dépose
comme valeur (`$world->set('registrationLinkValid', $token)`) et s'utilise en paramètre d'URL ou de
corps via `request.actors` pour LINK_VALID / LINK_OTHER / LINK_EXPIRED.
