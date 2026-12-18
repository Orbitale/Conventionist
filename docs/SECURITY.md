# Conventionist — modèle de sécurité et cloisonnement des rôles

Statut : **v3 — amendée après relectures métier, sécurité et QA (2026-12-25)**.

Référence. Complète `docs/FUNCTIONAL-SPECS.md` (FS ; rôles en §3) et `docs/ARCHITECTURE.md`. Chaque
exigence `SEC-xx` est un critère d'acceptation de toutes les fonctionnalités ; un écart est un
défaut bloquant. Les valeurs chiffrées sont réunies dans l'**annexe A « Limites »** (tableau
unique, testé) ; la visibilité de chaque donnée personnelle par rôle est dans l'**annexe B**.

## 1. Modèle de menace

Attaquants considérés :

1. **Anonyme sur Internet** : énumération de comptes, robots sur les formulaires publics, force
   brute, lecture d'évènements en brouillon, saturation des jauges, usage de l'instance comme
   relais d'e-mails.
2. **Compte ordinaire malveillant** (participant, bénévole, animateur) : accès aux objets d'autrui
   en changeant un identifiant dans une requête, lecture de coordonnées, élévation de privilèges par
   champs supplémentaires dans une requête, contenu piégé (XSS) dans un nom ou une description,
   contenu modifié après modération, inondation des gestionnaires.
3. **Gestionnaire d'un évènement A** cherchant à agir sur l'évènement B ou sur un lieu qu'il ne
   gère pas (instance partagée entre associations), y compris par changement de lieu, duplication,
   listes de blocage et avertissements.
4. **Client modifié** : l'interface n'est jamais une barrière ; tout est revérifié par l'API.
5. **Appareil perdu ou partagé** : cache hors ligne et jetons de l'application mobile.
6. **Instance hostile** saisie dans l'application mobile : ne doit rien apprendre des autres
   instances enregistrées, ni obtenir l'exécution de script dans la vue commune.
7. **Session volée** (appareil déverrouillé, XSS) : ne doit pas permettre la prise définitive du
   compte ni l'export massif sans ré-authentification.

Hors périmètre et limites assumées :

- compromission du serveur ou de la base, attaque par l'hébergeur ;
- **l'exploitant de l'instance est de confiance** : sur une instance partagée entre associations,
  le SA lit tout (FS §6.3) ;
- les identifiants UUID v7 révèlent la date de création des objets : ils ne sont pas secrets ;
- le blocage d'une jauge par un attaquant déterminé ne peut pas être rendu impossible sans
  paiement ni CAPTCHA : il est rendu coûteux et réparable (FS INS-11, INS-12).

## 2. Exigences

### Autorisation

- **SEC-01 Refus par défaut.** Chaque opération de l'API déclare explicitement sa règle d'accès.
  Une opération sans règle fait **échouer la compilation** de l'application (ARCHITECTURE §3.3) ;
  une opération publique le déclare explicitement. Un test échoue s'il existe une route exposée
  sans ligne dans la matrice de droits (§3). Aucune ressource n'expose les opérations génériques
  qu'aucune exigence ne demande.
- **SEC-02 Autorisation par objet.** L'accès se décide sur l'objet réel chargé depuis la base
  (voters), jamais sur un identifiant fourni par le client ni sur un rôle global seul. La chaîne de
  propriété est toujours remontée côté serveur : emplacement, plan → lieu ; créneau, séance,
  proposition, équipe, poste, créneau bénévole, candidature, type de badge → évènement ;
  inscription, demande → séance ; évènement → lieu. L'autorisation est évaluée **avant** la
  validation : une charge invalide envoyée par un acteur non autorisé donne 403 ou 404, jamais 422.
- **SEC-03 Listes filtrées à la source.** Toute collection est restreinte par une contrainte de
  requête appliquée automatiquement selon l'utilisateur ; aucune liste ne compte sur un filtre
  fourni par le client. Les paramètres de filtre et de tri non déclarés sont refusés (400), et
  aucun filtre ni tri ne porte sur un champ que l'acteur ne peut pas lire. Un objet inaccessible
  répond **404** (et non 403) quand son existence même est confidentielle : évènement en brouillon
  ou archivé, objets d'un évènement non géré, lieu non géré, compte d'autrui. Le choix 403 / 404
  est fixé par ressource dans la matrice.
- **SEC-05 Champs en lecture selon l'audience.** Une opération = une audience = une classe de
  sortie au schéma **statique** (ARCHITECTURE §3.3) ; aucune représentation ne varie dynamiquement
  selon le rôle. La visibilité de chaque donnée personnelle suit l'annexe B : l'e-mail, le
  téléphone et les notes internes ne sortent que dans les représentations « gestionnaire » ;
  l'animateur ne reçoit que nom, effectif et présence de ses inscrits ; le public ne reçoit jamais
  d'identité autre que le nom affiché des animateurs. Aucune entité Doctrine n'est sérialisée telle
  quelle. Un test statique parcourt l'OpenAPI et échoue si le schéma d'une opération
  non-gestionnaire contient `email`, `phone` ou `internalNotes`.
- **SEC-06 Champs en écriture explicites.** Seuls les champs listés pour l'opération sont acceptés ;
  un champ inconnu ou non autorisé est refusé par une réponse **400** de code `unknown_field` (pas
  d'ignorance silencieuse). Rôles, gestionnaires, propriétaire, états, compteurs, horodatages,
  identifiants de parent ne sont **jamais** modifiables par un champ : ils passent par des
  opérations dédiées (publier, accepter, placer, affecter, donner un rôle…), chacune avec sa règle.
- **SEC-07 Références croisées vérifiées.** Tout identifiant reçu dans une requête (emplacement,
  créneau, poste, activité, plan, lieu…) est vérifié : il existe, l'utilisateur y a droit, **et** il
  appartient au bon parent : un créneau ne peut viser qu'un emplacement actif du lieu de son
  évènement ; un évènement ne peut afficher que les plans publiés de son lieu ; un évènement ne
  peut être rattaché (création, changement de lieu, duplication) qu'à un lieu dont l'auteur est GL
  ou organisateur autorisé (FS ROL-03) ; une séance ne reçoit qu'une activité proposée à cet
  évènement ou une **activité de l'organisation** de cet évènement (FS PROG-05).
- **SEC-21 Cloisonnement lieu ↔ évènements.** Un GE (comme un organisateur autorisé) lit du lieu de
  son évènement : nom, adresse, accès, arbre des emplacements (nom, type, capacité, matériel,
  accessibilité) et plans publiés ; jamais les plans brouillons, les gestionnaires du lieu, les
  organisateurs autorisés ni les autres évènements. Un GL ne lit d'un évènement non géré que : nom
  et dates s'il est publié, sinon la mention « un évènement non publié » sans autre donnée. Toute
  liste de blocage (`has_dependents`), alerte ou avertissement ne nomme que les objets que le
  demandeur a le droit de lire ; les autres sont comptés (« 2 éléments d'un évènement que vous ne
  gérez pas »). L'avertissement entre évènements simultanés (FS PROG-R2) ne donne que « emplacement
  occupé par un autre évènement de … à … », sans nom ni détail.
- **SEC-22 Aucun rattachement sans preuve.** Un objet (activité, fiche bénévole, inscription,
  droit contextuel) n'est rattaché à un compte que (a) par le compte lui-même, ou (b) après que le
  titulaire a suivi un lien envoyé à son adresse et confirmé en étant connecté. La saisie d'un
  e-mail par un gestionnaire ou un animateur ne rattache rien, ne révèle pas l'existence d'un
  compte et n'occupe pas l'unicité de FS INS-04 / BEN-03. Aucun compte n'est créé silencieusement.
  Toute invitation suit FS ROL-04 (réponse identique, acceptation, expiration à 7 jours,
  révocation, aucun texte libre dans l'e-mail). Un compte jamais vérifié n'a prouvé aucune adresse :
  il ne gêne ni une invitation de compte, ni un changement d'e-mail, ni son annulation, et s'efface
  devant la personne qui prouve l'adresse.
- **SEC-25 États et visibilité.** Toute lecture ou écriture publique (page d'évènement, plan,
  image, formulaires INS / PROP / BEN, compteurs) exige un évènement publié ; toute lecture de
  séance ou de créneau exige en plus le programme publié (FS EVT-14) et, pour une séance, la séance
  visible ; sinon 404. Sur un évènement brouillon ou archivé, PA, BE et AN ne lisent que leurs
  propres objets (inscription, candidature, proposition) avec nom et dates de l'évènement.
  L'identifiant d'URL d'un évènement n'est réservé qu'à la publication ; en conflit, la publication
  est refusée (pas d'erreur d'unicité en brouillon).

### Authentification et sessions

- **SEC-04 Mots de passe et comptes.** 12 à 128 caractères ; refus des mots de passe trop faibles
  (score de robustesse local inférieur à 3 sur 4, estimateur zxcvbn) ou compromis (requête par
  préfixe d'empreinte — k-anonymat — avec délai de 2 s ; en cas d'échec du service, le mot de passe
  est accepté s'il passe le score local, et l'échec est journalisé) ; hachage par l'algorithme
  recommandé du framework ; e-mail vérifié obligatoire pour se connecter ; réponses identiques pour
  un compte existant ou non (inscription, réinitialisation, invitations, formulaires publics) ;
  jetons de vérification (24 h), de réinitialisation (1 h) et d'invitation de compte (48 h) à usage
  unique, stockés hachés. **Inscription** : tant que l'adresse n'est pas prouvée, le mot de passe
  (haché), le nom et la langue saisis restent une *tentative* portée par le jeton envoyé, jamais par
  le compte. La vérification exige le lien **et** le mot de passe de la tentative ; un mauvais mot de
  passe laisse le jeton valable, sous les limites de la connexion. La vérification efface toutes les
  autres tentatives. Un lien de réinitialisation tombe au changement d'adresse, et une demande de
  changement d'adresse au changement de mot de passe.
- **SEC-11 Sessions.** Jetons de session opaques (256 bits aléatoires), stockés hachés côté
  serveur, révocables individuellement (FS CPT-05) et révoqués en bloc au changement de mot de
  passe, à la réinitialisation, à la désactivation et à la suppression du compte. Durées
  (annexe A) : inactivité maximale 30 jours (site) / 60 jours (application) ; durée absolue
  90 jours / 180 jours ; compte SA : 12 h d'inactivité / 7 jours. 20 sessions actives au plus par
  compte. Une déconnexion que le serveur n'a pas confirmée est réessayée et **annoncée comme
  inachevée**. Navigateur : cookie `__Host-conventionist` (`HttpOnly`, `Secure`, `SameSite=Lax`,
  `Path=/`, sans `Domain`), jamais lisible par le JavaScript ; la construction web ne stocke aucun
  jeton accessible au JavaScript (test : aucune écriture `localStorage`, `sessionStorage` ou
  IndexedDB contenant le jeton). Application : le jeton reste **côté natif**, jamais exposé au
  JavaScript, conservé dans le répertoire privé de l'application exclu des sauvegardes (mobile) ou
  dans le trousseau du système (bureau) ; un test vérifie son absence du stockage de la vue web ;
  le mécanisme est validé par un prototype du chantier M1a avant d'être figé. Les droits sont relus
  à chaque requête : un retrait de rôle prend effet immédiatement. Les invitations en attente que la
  personne retirée avait envoyées sur l'objet sont révoquées dans la même transaction, et
  l'acceptation revérifie sous verrou que l'auteur a encore le droit d'inviter. Un animateur retiré
  garde son nom sur les séances annulées ou passées, sans lien vers son compte, donc sans accès.
- **SEC-13 CSRF et CORS.** Une requête est authentifiée par cookie **ou** par jeton `Bearer`,
  jamais les deux (400 si les deux sont présents). Par cookie : toute méthode autre que `GET` /
  `HEAD` exige un `Origin` présent et dans la liste, `Content-Type: application/json` (seules les
  opérations d'envoi de fichier acceptent `multipart/form-data`) et l'en-tête
  `X-Conventionist-Client: web` ; `Origin` absent ou `null` = refus. La liste d'origines est exacte
  (pas de motif, pas de reflet), en `https`, et ne contient jamais d'origine Tauri ni `localhost`
  en production ; réponses CORS avec `Vary: Origin` ; `X-Conventionist-Client` figure dans les
  en-têtes CORS autorisés. Par `Bearer` (`X-Conventionist-Client: app`) : aucun en-tête CORS n'est
  nécessaire ni émis. **Aucun `GET` ne modifie d'état** : tout lien reçu par e-mail ouvre une page
  du site qui exige une action explicite (bouton) déclenchant un `POST`. Le jeton d'un lien est
  porté dans le **fragment** d'URL et envoyé à l'API dans le corps. Aucune redirection vers une URL
  fournie par le client hors chemins internes (test : `//hôte`, `/\hôte`, schémas, encodages). Le
  client encode chaque paramètre de chemin et n'ouvre une page que si ses identifiants sont des UUID.
- **SEC-24 Ré-authentification.** Exigent le mot de passe (et le TOTP s'il est actif) saisi depuis
  moins de 10 minutes : changement d'e-mail ou de mot de passe, activation ou retrait du TOTP,
  téléchargement de ses données, suppression de compte, ajout ou retrait de gestionnaire, don ou
  retrait de rôle global, invitation d'un compte, révocation de toutes les sessions, anonymisation d'un évènement
  (FS EVT-13). Le changement d'e-mail ne prend effet qu'après vérification de la nouvelle adresse ;
  l'ancienne reçoit un lien d'annulation valable 7 jours **quoi qu'il arrive ensuite** : il ramène à
  l'adresse qui l'a reçu, annule les demandes en cours et les liens d'annulation plus récents, et
  révoque les sessions ; la réponse est identique que la nouvelle
  adresse ait déjà un compte ou non.
- **SEC-26 Second facteur.** TOTP avec 10 codes de secours à usage unique (stockés hachés),
  **obligatoire pour SA**, proposé à tous (FS CPT-10). Un compte SA sans TOTP actif ne peut
  utiliser aucune opération d'instance (FS §4.2). `ROLE_SUPER_ADMIN` ne se donne qu'à un compte
  existant, vérifié, avec TOTP actif ; une invitation de compte ne donne jamais SA (FS INST-04).
  Les essais de code sont limités comme la connexion (SEC-09). Un code n'est accepté qu'une fois, même
  par des requêtes simultanées (verrou de ligne).
- **SEC-23 Forme canonique des e-mails.** Toute adresse est stockée et comparée sous une forme
  canonique unique : espaces retirés, domaine en minuscules et en punycode, partie locale en
  minuscules, normalisation NFKC, ASCII imprimable uniquement dans la partie locale ;
  254 caractères au plus. L'e-mail est toujours envoyé à l'adresse **stockée**, jamais à celle
  saisie dans la requête. Contrainte d'unicité en base sur cette forme.

### Entrées, sorties, fichiers

- **SEC-08 Contenu saisi.** Les noms sont du texte brut, échappé à l'affichage. Champs mis en
  forme : description d'évènement, description d'activité, mentions légales, politique de
  confidentialité ; **tous les autres sont du texte brut**. Balises admises : `p`, `br`, `strong`,
  `em`, `ul`, `ol`, `li`, `a[href]` ; aucun autre attribut ; `href` en `https:` ou `mailto:` ;
  liens rendus avec `rel="noopener noreferrer nofollow"`, l'hôte de destination étant affiché à
  côté d'un lien dont le texte ressemble à une URL différente. Assainissement **à l'écriture côté
  serveur et au rendu côté client** (même liste blanche ; SEC-20). L'usage de `{@html}` est
  interdit par lint hors du composant unique d'affichage de texte mis en forme. CSP de référence
  du site : `default-src 'self'; script-src 'self' 'sha256-…'` (empreintes générées à la
  construction) `; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: <origine API>;
  connect-src 'self' <origine API>; object-src 'none'; base-uri 'none'; form-action 'self';
  frame-ancestors 'none'`. Aucun `'unsafe-inline'` ni `'unsafe-eval'` en script ; un test de bout
  en bout échoue à la première violation CSP sur tous les parcours. Le guide `CUSTOMIZING.md`
  interdit d'assouplir `script-src` et documente que tout script tiers ajouté au site public
  accède aux sessions. L'injection de HTML par le DOM (`innerHTML`, `insertAdjacentHTML`…) est
  interdite par lint, sauf exception justifiée sur la ligne. Exports CSV : cellules commençant par `=`, `+`, `-`, `@`, tabulation ou
  retour chariot préfixées d'une apostrophe.
- **SEC-10 Fichiers envoyés.** Images seulement (JPEG, PNG, WebP), type vérifié sur le contenu ;
  8 Mo et 6000 × 6000 px au plus, refusés **avant décodage** ; **réencodées** par le serveur à
  4000 px de grand côté au plus (métadonnées et charges cachées supprimées) ; quota de 200 Mo par
  lieu et par évènement ; stockées sous un nom aléatoire hors de toute racine exécutable. Pas de
  SVG. Un fichier est **public si et seulement s'il est** : logo d'instance, couverture d'un
  évènement publié, ou fond d'un plan publié affiché par au moins un évènement publié. Sinon il
  n'est servi qu'aux habilités de l'objet qui le référence, avec `Cache-Control: private,
  no-store`. Les images de l'API sont chargées par la couche réseau (requête authentifiée puis
  `Blob`), jamais par une URL portant un jeton. Dupliquer un lieu ou un plan **copie** le fichier.
  Réponses de fichier : type fixe, `X-Content-Type-Options: nosniff`,
  `Content-Security-Policy: default-src 'none'; sandbox`, `Content-Disposition` explicite. Le serveur
  web ne remplace pas cette CSP par la sienne (`make check-headers`).
- **SEC-16 Génération de documents.** Les PDF de badges sont **dessinés** par une bibliothèque PHP
  pure (aucun rendu HTML, aucun JavaScript, aucun accès réseau, aucun service externe) ; images
  uniquement depuis le stockage local réencodé. Un test génère un badge dont le nom contient
  `<img src=http://canari>`, `<script>` et `@import` et vérifie le texte littéral et zéro requête
  sortante. Plafonds : 500 badges par génération, 2 générations simultanées par instance, délai
  maximal 60 s, 10 générations par heure et par compte. Import CSV : 1 Mo, 2 000 lignes, UTF-8,
  2 colonnes. L'opération est réservée aux gestionnaires de l'évènement.

### Abus et robustesse

- **SEC-09 Limitation de débit** par adresse cliente et par compte, valeurs en annexe A, sur :
  connexion et code TOTP, création de compte, réinitialisation, renvoi de vérification, formulaires
  publics (inscription, candidature, « retrouver mes inscriptions »), invitations, propositions,
  souhaits, demandes de bénévoles et d'annulation, changement d'e-mail, exports, import CSV,
  téléchargement de ses données, génération de PDF, envoi de fichier, essais de jeton de lien. Pot
  de miel sur les formulaires publics. Connexion : **un seul message d'échec** ; les cas « non
  vérifié » et « désactivé » ne sont révélés qu'**après** un mot de passe correct (un compte créé par
  le formulaire public n'a pas de mot de passe avant sa vérification : il répond comme une adresse
  inconnue, sinon s'inscrire puis se connecter révélerait les comptes existants) ; temps de réponse
  constant (hachage factice). Limites de connexion : par couple (compte, adresse) 5 essais par
  15 min ; par compte, uniquement un délai progressif plafonné à 30 s, **jamais de blocage** ; par
  adresse (IPv6 : préfixe /64) 30 par heure. L'adresse cliente vient des seuls proxys déclarés
  dans la configuration (`trusted_proxies`). Message d'erreur neutre, réponse 429 avec
  `Retry-After`. Chaque limite est atteinte puis rétablie par un test (horloge fixée).
- **SEC-14 Intégrité sous concurrence.** Jauge des séances, capacité des créneaux bénévoles,
  unicité des numéros de plan, unicité « une inscription non annulée par personne et par séance »,
  « au plus une séance non annulée par créneau » et non-chevauchement des créneaux sont garantis
  par la base (verrous de ligne et contraintes), pas seulement par une vérification applicative
  préalable. Sont aussi garantis en transaction verrouillée : les invariants « au moins un
  gestionnaire / un SA actif / un animateur », la confirmation contre l'expiration (une
  confirmation tardive retente l'inscription sous verrou et échoue proprement en `session_full`),
  et — en R2 — la promotion de liste d'attente. Effectifs et capacités sont des entiers bornés
  (1 ≤ effectif ≤ taille de groupe ; contraintes `CHECK` en base). Les places restantes publiques
  valent `max(0, jauge − places confirmées)` : les demandes à confirmer retiennent leurs places dans
  le contrôle sous verrou, mais ne se voient pas, car elles diraient si une adresse était déjà
  inscrite ou bloquée (FS INS-04). Les tests de concurrence s'exécutent avec de vraies
  connexions parallèles sur PostgreSQL (ARCHITECTURE §5).
- **SEC-17 Liens signés.** Jeton de 256 bits aléatoires, stocké haché, lié à **un** objet et à
  **un** usage (confirmer / gérer). Confirmation : 15 min (inscription), 7 jours (candidature),
  usage unique. Gestion : jusqu'à la fin de la séance (inscription) ou de l'évènement
  (candidature) ; révoqué à l'annulation, au rattachement à un compte et sur demande (« renvoyer
  un nouveau lien » invalide l'ancien). Le lien de gestion ne montre que l'objet, jamais d'autre
  donnée du même e-mail. Les essais de jeton invalides sont limités à 10 par heure et par adresse
  cliente. Inscriptions et candidatures non confirmées sont supprimées à l'échéance, e-mail
  compris.
- **SEC-29 E-mails vers adresses non vérifiées.** Un e-mail envoyé à une adresse dont la possession
  n'est pas prouvée ne contient **aucun texte saisi par un tiers** (ni nom, ni message), seulement
  le nom de l'évènement et de la séance (ou de l'objet, tronqué à 80 caractères) et le lien. Au
  plus 3 e-mails par heure et 10 par jour vers une même adresse non vérifiée, tous types
  confondus ; plafond global par instance et par heure, configurable (défaut : 500), avec alerte
  aux SA. Chaque e-mail de ce type porte un lien « ne plus recevoir d'e-mail de cette instance »
  (liste de blocage par empreinte d'adresse). Un message = un destinataire. Les noms sont refusés
  s'ils contiennent caractères de contrôle, sauts de ligne, caractères de direction Unicode ou une
  URL (schéma, `www.`, domaine suivi d'un chemin ou d'un port, domaine seul à extension courante).
  Un seul motif pour tout le code : `App\ApiResource\Common\Rules`.
- **SEC-28 Liens et hôtes.** Tous les liens des e-mails sont construits à partir de l'URL publique
  du site configurée, jamais des en-têtes de la requête ; les hôtes acceptés par l'API sont une
  liste fermée (`trusted_hosts`).

### Traçabilité et exploitation

- **SEC-12 Journal d'audit** (qui, quoi, sur quel objet, quand, depuis quelle session) pour :
  connexions et échecs, changements de rôles, invitations, ajouts et retraits de gestionnaires /
  organisateurs autorisés / responsables / co-animateurs, publications, décisions sur propositions
  et candidatures, annulations de séance, exports contenant des données personnelles, générations
  de badges, anonymisations, consultations de coordonnées par un RE, actions d'un SA sur un objet
  qu'il ne gère pas, désactivations et suppressions de compte, échecs du contrôle de mot de passe
  compromis. Le journal ne contient ni mot de passe, ni jeton, ni identifiant saisi lors d'un
  échec pour un compte inexistant (empreinte tronquée seulement) ; les échecs sont agrégés par
  adresse cliente et par heure ; conservation 12 mois ; à la suppression d'un compte, l'acteur est
  remplacé par un pseudonyme stable. Le journal n'est ni modifiable ni supprimable par
  l'interface. Le journal complet est lu par les SA (FS INST-07) ; un **journal de l'évènement**
  (FS EVT-15) est lisible par les GE de cet évènement, un **journal du lieu** (FS LIEU-12) par ses
  GL.
- **SEC-18 Configuration sûre par défaut.** Secrets hors du dépôt ; en-têtes de sécurité (HSTS,
  `nosniff`, `frame-ancestors 'none'`, `Referrer-Policy`) ; toute réponse de `/api` porte
  `Cache-Control: no-store` (sauf fichiers publics : `public, immutable`) ; documentation
  interactive de l'API et GraphQL désactivés en production ; seuls les formats de
  ARCHITECTURE §3.2 sont activés (aucune variante `.html`) ; messages d'erreur sans trace ni
  détail interne ; le port PostgreSQL n'est pas publié par les fichiers `compose` fournis ;
  `/.well-known/security.txt` indique le canal de signalement ; la CI exécute `composer audit`,
  `pnpm audit` (échec sur vulnérabilité élevée) et `cargo audit`. Une application Android publiée ne
  se construit pas si les sauvegardes du système ne sont pas désactivées (`build.rs`).
- **SEC-30 Vérification du déploiement.** La commande `bin/console app:check-deployment`,
  exécutée au démarrage du conteneur de production (**bloquante** : le conteneur ne démarre pas en
  cas d'échec) et par `make check-deploy`, échoue si : un secret a une valeur d'exemple du dépôt
  ou moins de 32 octets ; le mode debug est actif ; l'URL publique du site ou de l'API n'est pas
  en `https` ; le mode démonstration est actif avec un transport d'e-mail réel ; `trusted_hosts`
  est vide, invalide ou accepte un hôte étranger ; des comptes de démonstration existent alors que le
  mode est inactif (contrôle sans effet si la base ne répond pas encore) ; la liste d'origines autorisées contient un motif, `localhost` ou une origine Tauri ;
  site et API ne partagent pas le même domaine enregistrable, ou ce domaine est un suffixe public
  mutualisé (SEC-27). Chaque condition a un test. Aucune autre partie du code ne duplique ces
  vérifications.
- **SEC-27 Déploiement.** Par défaut, **origine unique** : le même serveur sert le site et `/api`.
  Variante séparée : le site et l'API partagent le même domaine enregistrable, qui ne doit pas
  être un suffixe public mutualisé (`*.github.io`, `*.netlify.app`…) ; l'hébergeur du site doit
  pouvoir servir les en-têtes de SEC-18 et la page de repli ; la construction embarque en plus une
  CSP en balise `<meta>` et un script anti-encadrement ; un test de fumée vérifie les en-têtes et
  les attributs du cookie de l'instance déployée (`make check-headers URL=…`).
- **SEC-19 Démonstration.** Le mode démonstration ne s'active que par une variable d'environnement
  lue au démarrage, jamais par un réglage modifiable dans l'interface (FS DEMO-04). L'instance de
  démonstration a sa base, ses fichiers et ses secrets propres ; ses cookies portent le préfixe
  `__Host-` (SEC-11), ce qui l'isole des autres instances du même domaine. Aucun compte SA n'est
  public ; la création de comptes est fermée ; la réinitialisation de mot de passe est désactivée ;
  les formulaires publics n'acceptent que des adresses `@demo.invalid` ; aucun e-mail n'est
  envoyé ; un lien de confirmation n'est renvoyé (champ `demoLink`) qu'à la session qui a soumis
  le formulaire, et ce champ n'existe pas hors du mode démonstration (testé). Les comptes de
  démonstration et les réglages d'instance sont verrouillés (FS DEMO-03). La réinitialisation ne
  peut être déclenchée que par le serveur : aucun point d'API ne l'expose.

### Client et hors ligne

- **SEC-15 Cache local.** Cloisonné par origine d'instance exacte et par compte ; purgé à la
  déconnexion (y compris **hors ligne** : purge locale immédiate du cache et du jeton, révocation
  serveur envoyée au retour du réseau — seule exception à FS HL-04), à la révocation (réponse
  401), au changement de compte et à l'expiration connue de la session, contrôlée
  aussi pendant l'utilisation ; les brouillons et états en mémoire du compte partent avec le cache.
  Une réponse n'entre que dans la partition du compte qui l'a demandée. Les autres onglets suivent un
  changement de compte ; une page où une saisie est en cours est gardée, mais plus rien n'en part.
  Une réponse 401, 403, 404
  ou 410 **supprime** l'entrée en cache de la même URL. Chaque entrée expire au plus tard 7 jours
  après son dernier rafraîchissement. Le cache ne contient jamais de jeton, de mot de passe ni de
  réponse d'authentification ; les réponses d'erreur ne sont pas mises en cache. Ne sont **jamais**
  mis en cache : listes d'utilisateurs, journaux, exports, réponses obtenues par lien signé, et —
  dans un navigateur — toute réponse contenant e-mail, téléphone ou notes d'un tiers (marquée par
  l'API de l'en-tête `X-Offline-Cache: deny`). Activation (FS HL-08) : dans le navigateur, le
  cache des données publiques (partition `anonyme`) est toujours actif, celui des espaces
  connectés seulement après le choix explicite « appareil personnel » à la connexion ; dans
  l'application mobile, il est actif par défaut. Le service worker ne met en cache que les
  fichiers statiques listés à la construction et la page de repli, n'intercepte jamais `/api/*`,
  et se désinscrit si `GET /api/instance` annonce `serviceWorker: off` (coupe-circuit).
- **SEC-20 Instances multiples (application).** (a) Le client **assainit lui-même** tout HTML reçu
  de l'API avant affichage (même liste blanche que SEC-08) ; un test injecte une charge depuis une
  API simulée hostile. (b) Aucune commande native ne renvoie un jeton au JavaScript : la commande
  HTTP native ajoute elle-même le jeton de l'instance **active**, n'accepte que des URL dont
  l'origine est exactement celle de cette instance, ne suit aucune redirection vers une autre
  origine, et refuse tout autre schéma que `https` (l'exception `http` locale n'est compilée que
  dans les constructions de débogage, FS MOB-02). (c) Le logo d'une instance est servi par son
  origine ; nom et logo sont du texte et une image inertes ; l'**hôte** de l'instance est affiché
  en permanence sur l'écran de connexion et dans le sélecteur. (d) CSP de la vue : `script-src
  'self'`, pas d'`eval`, pas de script en ligne ; aucune capacité Tauri accordée à une origine
  distante ; seuls les modules natifs listés en ARCHITECTURE §4.5 sont activés. (e) Cache et
  session sont cloisonnés par origine d'instance exacte (schéma + hôte + port). (f) L'URL saisie
  est normalisée — schéma en minuscules, hôte en punycode, port explicite, chemin de base
  conservé, ni identifiants ni fragment — et seules ses informations publiques sont lues avant
  toute authentification. Un jeton n'est envoyé qu'à l'instance qui l'a émis, et un mot de passe qu'à
  l'instance que montrait le formulaire. (g) Si le coffre du système ne répond pas, l'écran des
  instances le dit.

## 3. Matrice de droits testée

La matrice exécutable est la source de vérité du cloisonnement.

**Forme.** Un fichier par ressource, `backend/tests/Security/matrix/<ressource>.yaml`, propriété du
chantier de la ressource. La matrice est à **trois dimensions** : opération × acteur × **état de
référence** (liste fermée d'états par ressource, définie en tête du fichier : évènement brouillon,
publié, programme non publié, archivé ; séance masquée, annulée, commencée ; proposition envoyée,
retenue, placée, refusée ; candidature à confirmer, en attente, acceptée, refusée ; ouvertures
fermées…). **Toute case vide est un échec** : aucune valeur par défaut implicite, y compris
« refusé ». Chaque ligne cite l'exigence FS qui la justifie.

**Couverture.** Le test parcourt **la table de routage complète de l'application** (toutes routes,
méthodes et formats : fichiers, flux PDF, connexion, déconnexion, contrôleurs hors API Platform
compris), pas seulement l'OpenAPI : chaque couple (route, méthode) doit figurer dans la matrice ou
dans une liste fermée de routes publiques justifiées. Un second test vérifie que l'OpenAPI et le
routeur décrivent le même ensemble d'opérations d'API.

**Acteurs de référence.** Anonyme ; anonyme porteur d'un lien signé valide, d'un lien d'un autre
objet, d'un lien expiré ou révoqué ; compte quelconque ; compte à l'e-mail non vérifié ; AD sans
lien ; AD à la fois GL et non GE ; GL du lieu (y compris vis-à-vis des évènements accueillis) ; GL
d'un autre lieu ; organisateur autorisé du lieu ; GE de l'évènement ; GE d'un autre évènement ; GE
d'un évènement hébergé sur un autre lieu ; RE de l'équipe ; RE d'une autre équipe ; RE lui-même
bénévole ; AN de l'activité (séance placée) ; AN dont la proposition est en attente ou refusée ;
co-animateur validé ; co-animateur invité non accepté ou non validé ; AN d'une autre activité ; BE
accepté affecté à l'équipe du RE ; BE accepté non affecté ; BE en attente ; BE refusé ; BE d'un
autre évènement ; PA propriétaire ; PA tiers ; SA avec TOTP ; SA sans TOTP ; compte désactivé
présentant un jeton émis avant la désactivation ; ancien gestionnaire retiré avec une session
encore ouverte ; session révoquée. Chaque acteur est exercé par les **deux transports** au moins
sur un échantillon, avec les cas CSRF (cookie sans `Origin`, mauvaise origine, sans en-tête
applicatif, cookie + `Bearer`).

**Données d'essai.** Le « monde de la matrice » comporte deux associations **symétriques** (A et
B : lieu, évènement publié, évènement brouillon, équipe, activité, inscriptions, candidatures) afin
que chaque refus inter-associations ait une cible réelle ; une fabrique unique le construit ;
chaque cas s'exécute dans une transaction annulée.

**Vérifications par case.**

- Case autorisée : code de réponse, et comparaison du corps à la **liste exacte des champs
  autorisés** pour cet acteur (récursivement, objets imbriqués et éléments de collection compris) ;
  tout champ supplémentaire fait échouer. Les listes dérivent de l'annexe B.
- Case refusée : code attendu (403 ou 404 selon la ressource), corps sans donnée de l'objet,
  **aucune écriture en base, aucun e-mail émis, aucun fichier créé** (vérifiés) ; une charge
  invalide donne le même refus, jamais 422 (SEC-02).

**Tests ciblés complémentaires** : substitution d'identifiant (IDOR) sur chaque ressource
imbriquée ; champs interdits en écriture (SEC-06) ; références croisées (SEC-07) ; concurrence
(SEC-14) ; énumération de comptes ; brouillons invisibles ; attributs du cookie et en-têtes
(SEC-18) sur l'image construite ; matrice CORS (origine autorisée, refusée, `null`, origine
Tauri) ; violations CSP en bout en bout ; limites de débit, chacune atteinte puis rétablie ; envois
de fichiers piégés (polyglotte, bombe de décompression, SVG renommé) ; canari PDF (SEC-16) ;
injection CSV ; contenu des e-mails (aucun texte tiers vers une adresse non vérifiée, un
destinataire par message) ; instance simulée hostile pour l'application (SEC-20) ; cache : entrée
supprimée sur 403 / 404, expiration, purge à la déconnexion, déconnexion hors ligne (SEC-15) ;
test statique des schémas (SEC-05) ; chaque condition de `app:check-deployment` (SEC-30).

## 4. Revue et gouvernance

- Toute nouvelle opération d'API, tout nouveau champ exposé et tout nouvel écran d'écriture passent
  une relecture de sécurité contre ce document avant fusion.
- La matrice de chaque ressource est rédigée à partir de FS §3.2 et de l'annexe B **avant**
  l'implémentation du chantier correspondant, par un **auteur distinct** de celui du code ; toute
  modification d'un fichier de matrice exige une relecture de sécurité. L'outillage de matrice est
  livré par le chantier C1 ; le chantier C6 ne crée pas la matrice : il la complète et l'audite
  (ARCHITECTURE §6).

## Annexe A — Limites

Tableau unique des valeurs chiffrées (à confirmer par le product owner, FS §6.3). En cas de
divergence entre relectures, la valeur la plus stricte a été retenue, sauf pour les sessions
(arbitrage). Chaque limite de débit est déclarée dans une configuration unique et testée.

| Domaine | Limite | Valeur |
|---|---|---|
| Champs | Noms | 120 caractères |
| Champs | Descriptions (texte mis en forme) | 10 000 caractères |
| Champs | Messages, consignes, motifs, commentaires | 2 000 caractères |
| Champs | Adresse e-mail | 254 caractères |
| Champs | Nom d'objet dans un e-mail d'invitation | tronqué à 80 caractères |
| Mot de passe | Longueur | 12 à 128 caractères ; score local ≥ 3 sur 4 |
| Mot de passe | Contrôle « compromis » | délai 2 s, repli sur le score local |
| Jetons | Vérification d'e-mail | 24 h |
| Jetons | Réinitialisation de mot de passe | 1 h |
| Jetons | Invitation de compte (INST-04) | 48 h, usage unique |
| Jetons | Invitation à un rôle contextuel (ROL-04) | 7 jours |
| Jetons | Annulation d'un changement d'e-mail | 7 jours |
| Jetons | Confirmation d'inscription (rétention des places) | 15 min |
| Jetons | Confirmation de candidature | 7 jours |
| Jetons | Lien de gestion d'une inscription | jusqu'à la fin de la séance |
| Jetons | Lien de gestion d'une candidature | jusqu'à la fin de l'évènement |
| Comptes | Compte non vérifié | supprimé après 7 jours |
| Comptes | Ré-authentification (SEC-24) | valable 10 min |
| Comptes | Codes de secours TOTP | 10, usage unique |
| Sessions | Inactivité maximale | 30 jours (site), 60 jours (application), 12 h (SA) |
| Sessions | Durée absolue | 90 jours (site), 180 jours (application), 7 jours (SA) |
| Sessions | Sessions actives par compte | 20 |
| Débit | Connexion, par couple (compte, adresse) | 5 essais par 15 min |
| Débit | Connexion, par compte | délai progressif plafonné à 30 s, jamais de blocage |
| Débit | Connexion, par adresse (IPv6 : /64) | 30 par heure |
| Débit | Formulaires publics, par adresse | 10 par heure |
| Débit | Inscriptions non confirmées, par adresse | 1 par séance, 3 par évènement |
| Débit | Invitations, par compte | 10 par heure |
| Débit | E-mails vers une adresse non vérifiée | 3 par heure, 10 par jour |
| Débit | E-mails vers adresses non vérifiées, par instance | 500 par heure (configurable), alerte aux SA |
| Débit | Renvoi d'un lien de gestion | 1 par heure, par adresse et par objet |
| Débit | Essais de jeton de lien invalides, par adresse | 10 par heure |
| Débit | Génération de PDF, par compte | 10 par heure |
| Débit | Générations de PDF simultanées, par instance | 2 ; délai maximal 60 s |
| Débit | Exports, import CSV, téléchargement de ses données, changement d'e-mail, par compte | 10 par heure |
| Débit | Envoi d'image, par compte | 60 par heure |
| Débit | Résumé aux gestionnaires (NOTIF-06) | 1 e-mail par heure et par évènement |
| Fichiers | Image envoyée | 8 Mo, 6000 × 6000 px, réencodée à 4000 px au plus |
| Fichiers | Image envoyée en démonstration | 2 Mo |
| Fichiers | Quota | 200 Mo par lieu, 200 Mo par évènement |
| Fichiers | Image envoyée mais jamais utilisée | effacée après 24 h |
| Fichiers | Import CSV de badges | 1 Mo, 2 000 lignes, UTF-8, 2 colonnes |
| Listes | `itemsPerPage` | 30 par défaut, 100 au plus |
| Listes | Séances par jour (lecture publique non paginée) | 500 |
| Plans | Éléments par plan | 500 |
| Plans | Sommets par polygone | 3 à 50 |
| Plans | Numéro d'élément | 1 à 9999 |
| Badges | Badges par génération (vierges compris) | 500 |
| Inscriptions | Taille maximale de groupe | 10 par défaut, plafonnée à la jauge |
| Inscriptions | Places non confirmées par séance | max(2, 20 % de la jauge) |
| Inscriptions | Inscriptions actives par personne et par évènement | 20 |
| Plafonds | Suggestions par proposition | 10 |
| Plafonds | Propositions actives par compte et par évènement | 5 |
| Plafonds | Souhaits actifs par candidature | 50 |
| Plafonds | Activités par compte | 20 |
| Plafonds | Demandes de bénévoles ouvertes par séance | 5 |
| Plafonds | Co-animateurs par activité | 10 |
| Plafonds | Gestionnaires par objet | 20 |
| Bénévolat | Pointage par l'animateur | ± 2 h autour du créneau |
| Bénévolat | Désistement envoyé immédiatement aux gestionnaires | à moins de 24 h du créneau |
| Hors ligne | Délai sans réponse = hors ligne | 8 s |
| Hors ligne | Sonde de retour en ligne | toutes les 30 s |
| Hors ligne | Bandeau | apparaît en 2 s au plus, disparaît en 5 s au plus |
| Hors ligne | Expiration d'une entrée de cache | 7 jours après le dernier rafraîchissement |
| Hors ligne | Préchargement | 300 requêtes ou 30 Mo, images comprises |
| Conservation | Journal d'audit | 12 mois |
| Conservation | Anonymisation automatique d'un évènement | 24 mois après la fin, annonce 30 jours avant |
| Déploiement | Secrets | 32 octets au moins |

## Annexe B — Classification des données personnelles

Lecteurs de chaque donnée. « GE » = gestionnaires de l'évènement concerné ; « RE » = responsables
d'équipe de cet évènement ; « AN » = animateurs validés de la séance concernée ; « soi » = la
personne concernée (compte ou porteur du lien de gestion). SA lit tout (limite assumée, §1), sous
journalisation (SEC-12). Toute donnée absente d'une colonne n'est **jamais** dans les
représentations de ce rôle. La matrice (§3) dérive de ce tableau.

| Donnée | Soi | GE | RE | AN | GL | Autres comptes | Public |
|---|---|---|---|---|---|---|---|
| E-mail du compte | ✔ | — (sauf lignes ci-dessous) | — | — | — | — | — |
| Nom affiché du compte | ✔ | ✔ (gestionnaires, animateurs, bénévoles de l'évènement) | ✔ (bénévoles acceptés) | ✔ (co-animateurs) | ✔ (gestionnaires du lieu) | — | ✔ seulement comme animateur validé d'une séance visible |
| Rôles globaux, état vérifié / désactivé | ✔ | — | — | — | — | — | — |
| Sessions (appareil, date) | ✔ | — | — | — | — | — | — |
| Secret TOTP, codes de secours | — (affichés une fois à l'activation) | — | — | — | — | — | — |
| Adresse saisie d'une invitation en attente | — | ✔ (invitations de l'évènement) | — | ✔ (invitations de son activité) | ✔ (invitations du lieu) | — | — |
| E-mail des gestionnaires d'un évènement | ✔ | ✔ | — | — | — | — | — |
| E-mail des gestionnaires et organisateurs autorisés d'un lieu | ✔ | — | — | — | ✔ | — | — |
| Inscription : nom, effectif | ✔ | ✔ | — | ✔ | — | — | — |
| Inscription : noms des accompagnants | ✔ | ✔ | — | — | — | — | — |
| Inscription : e-mail, contact saisi à la main | ✔ | ✔ | — | — | — | — | — |
| Inscription : présence pointée | ✔ | ✔ | — | ✔ | — | — | — |
| Candidature : nom | ✔ | ✔ | ✔ (acceptés) | ✔ (bénévoles affectés aux créneaux liés à sa séance) | — | — | — |
| Candidature : e-mail, téléphone | ✔ | ✔ | ✔ **seulement** si souhait, libre-service ou pointage sur un poste de son équipe (FS BENO-09), journalisé | — | — | — | — |
| Candidature : compétences, disponibilités | ✔ | ✔ | ✔ (acceptés) | — | — | — | — |
| Candidature : message | ✔ | ✔ | — | — | — | — | — |
| Souhaits et leur état | ✔ | ✔ | ✔ (postes de son équipe) | — | — | — | — |
| Affectations, pointage, heures | ✔ | ✔ | ✔ (acceptés ; écriture : son équipe) | ✔ nom et pointage, créneaux liés à sa séance | — | — | — |
| Notes internes d'une fiche bénévole | **jamais** | ✔ (sauf sur sa propre fiche) | — | — | — | — | — |
| Consignes d'un poste | ✔ si affecté au poste | ✔ | ✔ (son équipe) | — | — | — | — |
| Activité : besoins particuliers, matériel nécessaire | ✔ (animateurs) | ✔ (propositions reçues) | — | — | — | — | — |
| Proposition : message aux organisateurs, suggestions | ✔ (animateurs) | ✔ | — | — | — | — | — |
| Nom d'animateur en texte libre (activité de l'organisation) | — | ✔ | — | — | — | — | ✔ sur une séance visible |
| Entrées de badge (nom, ligne secondaire) | — | ✔ | — | — | — | — | — |
| Journal d'audit complet (dont adresses clientes) | — | — | — | — | — | — | — (SA seul) |
| Journal de l'évènement / du lieu | — | ✔ (évènement) | — | — | ✔ (lieu) | — | — |
| Fichier « mes données » | ✔ | — | — | — | — | — | — |
