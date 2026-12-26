# Conventionist — spécifications fonctionnelles (v3)

Statut : **v3 — amendée après relectures métier, sécurité et QA (2026-12-25)**.

Ce document est la **référence fonctionnelle**. Il remplace les versions v1 et v2 et prime sur
`docs/SPEC.md`, `docs/COMMANDS.md`, `docs/VOLUNTEERS.md`, `docs/SVELTEADMIN.md`,
`docs/INSTANCES.md`, `docs/ENDPOINTS.md` et `docs/TEST-MAPPING.md`, qui décrivent l'état précédent
(parité avec l'application historique, backends locaux TS/Rust, cibles `tauri`/`demo` autonomes) et
ne valent plus que comme archives (le code qu'ils décrivent a été supprimé le 2026-12-26). L'architecture technique est dans `docs/ARCHITECTURE.md`, le
modèle de sécurité et les limites chiffrées dans `docs/SECURITY.md` (annexe A « Limites », annexe B
« Classification des données personnelles »).

Conventionist permet à une association de gérer tout ce qu'il faut pour un évènement se déroulant
dans un lieu découpé en **étages → salles → stands** : programme des activités, propositions des
animateurs, inscriptions du public, planning des bénévoles, badges, plans du lieu, site public.

Identifiants : chaque exigence a un identifiant stable (`CPT-01`, `PROG-07`…). Ne jamais
renuméroter ; ajouter à la fin d'une section. Priorité : **R1** = première version livrable,
**R2** = plus tard (décrit pour ne pas fermer la porte, non développé maintenant).

---

## 1. Périmètre

### 1.1 Dans le périmètre

Lieux et agencement, plans interactifs, évènements, programme (créneaux et séances), propositions
d'activités, inscriptions du public (individuelles et de groupe, avec jauge), bénévolat (postes,
créneaux, candidatures, affectations, couverture, pointage), badges PDF, site public, comptes et
rôles, application mobile avec consultation hors ligne, instance de démonstration.

### 1.2 Hors périmètre (décisions fermes)

- **HP-1 Aucun paiement.** Ni billetterie, ni caution, ni don, ni cashless, ni stockage de moyen de
  paiement. Un évènement peut seulement afficher un **lien externe** (billetterie tierce). Aucune
  exigence ne doit introduire de notion de prix ou de statut de paiement.
- **HP-2 Pas de mode 100 % local.** Les cibles `tauri` et `demo` autonomes (base SQLite embarquée,
  administrateur local implicite) sont abandonnées. Toute donnée vit sur une instance serveur.
- **HP-3 Pas de parité avec l'application historique.** Les URL, libellés et comportements
  historiques ne sont plus une contrainte ; seules les règles reprises ici s'appliquent.
- **HP-4 Pas de contenu multilingue.** L'interface est en français et en anglais ; les contenus
  saisis (descriptions, consignes) sont dans une seule langue, celle de l'organisateur.

### 1.3 Principes d'interface

- **P-1 Une page par tâche, pas par table.** Aucun écran générique « liste / créer / modifier /
  détail ». SvelteAdmin fournit l'en-tête, le menu latéral, la modale de confirmation et les
  notifications. Le fil d'Ariane, le bandeau d'état (hors ligne, démonstration), le sélecteur
  d'évènement et la mise en page pleine largeur (frise, éditeur de plan) sont des composants Carbon
  de Conventionist. Les pages et formulaires sont écrits sur mesure
  (`docs/ARCHITECTURE.md` §4.1).
- **P-2 L'évènement est le point d'entrée de l'organisation.** Programme, propositions,
  inscriptions, bénévolat et badges se gèrent depuis un évènement.
- **P-3 Les entités techniques ne sont pas des écrans.** Étages, salles, stands, créneaux, postes,
  créneaux bénévoles, affectations, éléments de plan s'éditent dans la page de leur parent.
- **P-4 Formulaires courts**, réglages secondaires à part, assistant en étapes pour les créations
  longues, enregistrement explicite, protection contre la perte de modifications.
- **P-5 Un espace par rôle** ; les rôles se cumulent et les espaces s'additionnent.
- **P-6 Mêmes fonctions partout.** Le site web et l'application mobile sont le même code, réactif
  du téléphone à l'écran large. Deux exceptions seulement : le **choix d'instance** (MOB-02,
  MOB-03) n'existe que dans l'application ; les **pages propres à l'instance** (PUB-10) n'existent
  que sur le site web (MOB-01).
- **P-7 Design Carbon** (IBM Carbon Design System, `carbon-components-svelte`) pour le site public
  comme pour les espaces connectés : composants, grille, espacements, thèmes clair et sombre.
- **P-8 Accessibilité** : WCAG 2.2 AA / RGAA sur tous les écrans, plans et impressions compris
  (section 4.12, définition de « terminé » en A11Y-09).
- **P-9 Hors ligne = lecture seule** (section 4.13).

---

## 2. Glossaire

| Terme | Sens |
|---|---|
| Instance | Une installation de Conventionist (API + site), identifiée par son URL de base. |
| Lieu | Lieu d'accueil. Contient des étages, qui contiennent des salles, qui contiennent des stands. |
| Emplacement | Un étage, une salle ou un stand. Tout ce qui se place (créneau, poste, élément de plan) vise un emplacement de n'importe quel niveau. Actif ou désactivé (LIEU-10). |
| Organisateur autorisé | Compte qu'un gestionnaire de lieu a autorisé, par invitation, à créer des évènements sur ce lieu (LIEU-11). |
| Évènement | Une convention, sur un lieu, avec un début et une fin en date-heure et un fuseau horaire. États : `brouillon`, `publié`, `archivé` ; « terminé » se déduit de la date de fin. |
| Programme | Ensemble des séances d'un évènement. Publié **séparément** de l'évènement (EVT-14). |
| Activité | Ce qu'un animateur propose (partie de jeu, concert, enquête…). Indépendante des évènements. |
| Activité de l'organisation | Activité créée par les gestionnaires d'un évènement, rattachée à cet évènement, avec un nom d'animateur en texte libre (PROG-05). |
| Proposition | Demande d'un animateur de faire figurer une activité à un évènement, avec des **suggestions** de créneaux. N'inscrit rien au programme. États : `envoyée`, `retenue`, `placée`, `refusée`, `retirée`. |
| Créneau | Période sur un emplacement d'un évènement. Vide (disponible) ou pourvu d'une séance. |
| Séance | **Objet propre** (PROG-R5) : une activité placée sur un créneau, avec ses réglages et un état `planifiée` ou `annulée`. C'est ce que voit le public et ce à quoi il s'inscrit. |
| Inscription | Réservation de une ou plusieurs places (groupe) à une séance. États : `à confirmer`, `confirmée`, `annulée`, `annulée par l'organisation`. |
| Places prises | Somme des effectifs des inscriptions `confirmée`, et `à confirmer` dont l'échéance n'est pas passée (INS-02). |
| Poste | Mission bénévole d'un évènement (accueil, buvette, sécurité, animation d'une table…), éventuellement localisée sur un emplacement, éventuellement dans une équipe ; « proposé au public » ou « interne » (BENO-R4). |
| Créneau bénévole | Période pendant laquelle un poste a besoin de bénévoles (minimum, maximum). |
| Candidature | Demande d'une personne d'être bénévole à un évènement, avec ses souhaits. États : `à confirmer`, `en attente`, `acceptée`, `refusée`, `retirée`. |
| Disponibilités | Dans une candidature : par jour (montage et démontage compris), une ou plusieurs plages début–fin, plus un commentaire libre. |
| Souhait | Dans une candidature : un créneau bénévole existant choisi, ou une plage horaire proposée sur un poste. États : `à traiter`, `accepté`, `décliné`, `retiré`. |
| Affectation | Un bénévole placé sur un créneau bénévole. États : `affectée`, `présent`, `terminée`, `absent`, `désistée`, `retirée`. Sont **actives** : `affectée`, `présent`, `terminée`. |
| Invitation | Demande adressée à une adresse e-mail de devenir co-gestionnaire, organisateur autorisé, responsable d'équipe, co-animateur ou animateur invité ; le droit n'existe qu'après acceptation (ROL-04). |
| Type de badge | Catégorie imprimable d'un évènement (Bénévole, Animateur, STAFF, Presse…). |
| Plan | Variante de représentation d'un lieu : image de fond + éléments placés, numérotés. |
| Gestionnaire | Compte habilité sur un évènement (gestionnaire d'évènement) ou sur un lieu (gestionnaire de lieu). |

---

## 3. Rôles et cloisonnement

### 3.1 Rôles

| Code | Rôle | Nature | Périmètre |
|---|---|---|---|
| **SA** | Super-administrateur | Global, stocké (`ROLE_SUPER_ADMIN`) | Toute l'instance : comptes, rôles, réglages, tous les lieux et évènements. Second facteur obligatoire (CPT-10). |
| **AD** | Administrateur | Global, stocké (`ROLE_ADMIN`), donné par un SA | Peut **créer** des lieux et des évènements. N'a aucun droit sur ceux des autres. |
| **GL** | Gestionnaire de lieu | Contextuel (liste des gestionnaires du lieu) | Ce lieu : agencement, plans, gestionnaires, organisateurs autorisés. Des évènements accueillis qu'il ne gère pas : lecture bornée (SEC-21). |
| **GE** | Gestionnaire d'évènement | Contextuel (liste des gestionnaires de l'évènement) | Cet évènement : réglages, programme, propositions, inscriptions, bénévolat, badges. Lecture **bornée** du lieu : informations, arbre des emplacements, plans publiés (SEC-21). |
| **RE** | Responsable d'équipe bénévole | Contextuel (équipe d'un évènement) | Postes, créneaux, affectations et pointage de **son** équipe ; lecture restreinte des bénévoles acceptés (BENO-09). |
| **AN** | Animateur | Déduit (co-animateur d'une activité) | Ses activités, ses propositions, ses séances ; inscrits (nom, effectif) et bénévoles (nom) de ses séances. Jamais d'e-mail ni de téléphone. |
| **BE** | Bénévole | Déduit (candidature à un évènement) | Sa candidature, ses souhaits, ses affectations. |
| **PA** | Participant | Déduit (inscriptions) | Ses inscriptions. |
| — | Visiteur anonyme | — | Site public, formulaires publics ; ses propres objets par lien de gestion signé (SEC-17). |

Règles :

- **ROL-01** Les rôles se cumulent. Un droit contextuel ne vaut **que** pour l'objet concerné : être
  GE de l'évènement A ne donne rien sur l'évènement B ; être AN d'une activité ne donne rien sur les
  autres séances du même créneau.
- **ROL-02** Celui qui crée un lieu ou un évènement en devient le premier gestionnaire.
- **ROL-03** Un évènement ne peut être créé que par un AD (ou un SA) sur un lieu dont il est GL
  **ou organisateur autorisé** (LIEU-11). La même règle s'applique à tout **changement de lieu**
  (EVT-09) et à toute **duplication** (EVT-12) : l'auteur doit être GL ou organisateur autorisé du
  lieu cible, ou SA ; sinon le lieu répond 404.
- **ROL-04** Ajouter un co-gestionnaire, un organisateur autorisé, un responsable d'équipe, un
  co-animateur ou un animateur invité crée une **invitation** désignée par une adresse e-mail
  (aucune recherche ni liste de comptes). La réponse est toujours la même, que le compte existe ou
  non. Le droit n'existe qu'après **acceptation** par un compte connecté et vérifié à cette
  adresse, créé au besoin depuis le lien, même si la création publique de comptes est fermée.
  L'invitation expire après 7 jours et est révocable ; la liste des invitations en attente ne
  montre que l'adresse saisie. L'e-mail d'invitation ne contient aucun texte libre autre que le
  nom de l'objet, tronqué à 80 caractères. Tous les gestionnaires de l'objet sont notifiés de
  chaque ajout et retrait. Ajouter ou retirer un gestionnaire exige la ré-authentification
  (SEC-24). Un gestionnaire ajouté depuis moins de 7 jours ne peut pas en retirer un plus ancien.
  Le co-gestionnaire n'obtient pas `ROLE_ADMIN`. Le dernier gestionnaire d'un objet ne peut pas
  être retiré. Plafond : 20 gestionnaires par objet, 10 invitations par heure et par compte.
- **ROL-05** Seul un SA donne ou retire `ROLE_ADMIN` et `ROLE_SUPER_ADMIN`. `ROLE_SUPER_ADMIN` ne
  se donne qu'à un compte existant, vérifié, dont le second facteur est actif. Le dernier SA actif
  ne peut être ni rétrogradé ni désactivé. Personne ne modifie ses propres rôles.
- **ROL-06** Un SA agit comme gestionnaire de tout, mais ses actions sur les objets d'autrui sont
  tracées (SEC-12). Aucune fonction d'usurpation d'identité (« se connecter en tant que ») n'existe.
- **ROL-07** Un compte désactivé ne peut plus se connecter ; ses jetons sont révoqués ; ses droits
  contextuels restent enregistrés mais inopérants.

### 3.2 Matrice de droits

✔ = autorisé ; « soi » = seulement ses propres données ; « éq. » = seulement son équipe ; L = lecture ;
« L bornée » = champs listés en SEC-21.

| Domaine | SA | AD | GL | GE | RE | AN | BE | PA | Anonyme |
|---|---|---|---|---|---|---|---|---|---|
| Comptes, rôles, réglages d'instance | ✔ | — | — | — | — | — | — | — | — |
| Créer un lieu | ✔ | ✔ | — | — | — | — | — | — | — |
| Créer un évènement sur un lieu | ✔ | ✔ si GL ou organisateur autorisé du lieu | — | — | — | — | — | — | — |
| Agencement et plans d'un lieu | ✔ | — | ✔ | L bornée (plans publiés seulement) | — | — | — | — | plans affichés par un évènement publié |
| Gestionnaires et organisateurs autorisés d'un lieu | ✔ | — | ✔ | — | — | — | — | — | — |
| Évènements accueillis par un lieu | ✔ | — | L bornée | — | — | — | — | — | — |
| Réglages, publication, gestionnaires d'un évènement | ✔ | — | — | ✔ | — | — | — | — | — |
| Créneaux et séances | ✔ | — | — | ✔ | — | L ses séances | — | — | programme publié |
| Propositions : décider, placer ; valider les modifications d'activité | ✔ | — | — | ✔ | — | — | — | — | — |
| Activités et propositions : créer, modifier, retirer | ✔ | — | — | L celles reçues | — | soi | — | — | — |
| Inscrits d'une séance : lire | ✔ | — | — | ✔ | — | ses séances (nom, effectif, présence) | — | soi | soi (lien de gestion) |
| Inscrits d'une séance : ajouter sur place, annuler, pointer, ouvrir / fermer les inscriptions | ✔ | — | — | ✔ | — | ses séances, si le réglage de l'évènement le permet (EVT-05) | — | — | — |
| Jauge et réglages d'une séance | ✔ | — | — | ✔ | — | — | — | — | — |
| S'inscrire à une séance | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ (confirmation par e-mail) |
| Équipes, candidatures | ✔ | — | — | ✔ | — | — | soi | — | soi (lien de gestion) |
| Fiches bénévoles | ✔ | — | — | ✔ | L restreinte (BENO-09) | — | soi, sans les notes internes | — | — |
| Postes, créneaux bénévoles, affectations | ✔ | — | — | ✔ | éq. | L bénévoles de ses séances (nom) | — | — | — |
| Pointage des bénévoles | ✔ | — | — | ✔ | éq. | ses séances, marqué « déclaré par l'animateur » (PROP-11) | — | — | — |
| Demander des bénévoles pour une séance | ✔ | — | — | ✔ | — | ses séances | — | — | — |
| Candidater, exprimer des souhaits, se désister | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | soi | ✔ | ✔ (confirmation par e-mail) |
| Badges | ✔ | — | — | ✔ | — | — | — | — | — |
| Journal de l'évènement / du lieu (EVT-15, LIEU-12) | ✔ | — | ✔ son lieu | ✔ son évènement | — | — | — | — | — |

Les exigences détaillées de cloisonnement (refus par défaut, filtrage des listes, champs exposés
par rôle, tests) sont dans `docs/SECURITY.md` ; elles font partie des critères d'acceptation de
**chaque** exigence de ce document. Personne ne lit les notes internes de sa propre fiche bénévole,
quel que soit son rôle.

---

## 4. Exigences fonctionnelles

### 4.1 Comptes et accès (`CPT`)

| Id | Exigence | Rôles | Prio |
|---|---|---|---|
| CPT-01 | **Créer un compte** : nom affiché, e-mail, mot de passe (règles SEC-04). Un e-mail de vérification (valable 24 h) est envoyé ; la page ouverte par ce lien demande le mot de passe choisi à l'inscription, et c'est lui qui prouve que la personne qui vérifie est bien celle qui s'est inscrite. Le compte ne peut pas se connecter avant vérification, avec la même réponse que pour un mauvais mot de passe. La réponse est identique que l'e-mail existe déjà ou non. Un compte non vérifié est supprimé après 7 jours. Si la création publique est fermée (INST-02), seul un lien d'invitation permet de créer un compte. | anonyme | R1 |
| CPT-02 | **Se connecter** par e-mail et mot de passe (puis code TOTP s'il est actif, CPT-10) ; **se déconnecter** (possible hors ligne, HL-04) ; retour à la page d'origine après connexion (chemin interne uniquement : `//hôte`, `/\hôte`, schémas et encodages équivalents sont refusés). Un seul message d'échec (SEC-09). Dans le navigateur, une case « appareil personnel » active le cache hors ligne des espaces connectés (HL-08). | tous | R1 |
| CPT-03 | **Mot de passe oublié** : demande par e-mail, lien à usage unique valable 1 h, réponse identique que le compte existe ou non. La réinitialisation révoque toutes les sessions. | anonyme | R1 |
| CPT-04 | **Mon compte** : modifier nom affiché, langue ; changer d'e-mail (effectif seulement après vérification de la nouvelle adresse ; l'ancienne reçoit un lien d'annulation valable 7 jours ; réponse identique que la nouvelle adresse ait déjà un compte ou non) ; changer de mot de passe. Changement d'e-mail et de mot de passe exigent la ré-authentification (SEC-24). | soi | R1 |
| CPT-05 | **Mes sessions** : liste des appareils connectés (navigateur / application, date), révocation d'une session ou de toutes (ré-authentification pour « toutes »). 20 sessions actives au plus par compte. | soi | R1 |
| CPT-06 | **Mes données** : télécharger ses données (JSON : uniquement les données saisies par ou sur le compte, hors notes internes et hors données d'autres personnes) ; **supprimer son compte**, immédiatement, après ré-authentification (SEC-24). Suppression refusée, avec la liste, si le compte est dernier gestionnaire d'un objet, seul responsable d'une équipe ou **seul animateur d'une séance à venir**. Effets : inscriptions à venir annulées (places libérées), candidatures en cours retirées (BEN-08), propositions non placées retirées, rôles contextuels et invitations retirés, sessions révoquées. Les activités dont il était seul animateur sont conservées pour l'historique avec l'animateur « Compte supprimé » et ne sont plus proposables. Inscriptions et candidatures passées sont anonymisées ; dans les journaux, l'acteur devient un pseudonyme stable (SEC-12). | soi | R1 |
| CPT-07 | **Accueil « Mon espace »** après connexion : prochaines inscriptions, prochains créneaux bénévoles, propositions en attente, invitations à accepter, accès à « Organisation » (AD, GL, GE, RE) et « Instance » (SA) selon les droits. Les objets d'un évènement dépublié ou archivé y restent lisibles, marqués « évènement indisponible » (EVT-11). | tous connectés | R1 |
| CPT-08 | **Compléter une action faite sans compte** : une inscription ou une candidature **confirmée par lien** (INS-03, BEN-02) est rattachée au compte vérifié de même adresse (forme canonique, SEC-23), existant ou créé ensuite, à la vérification initiale ou à un changement d'e-mail vérifié. Rien d'autre n'est jamais rattaché par simple égalité d'adresse (SEC-22). | soi | R1 |
| CPT-09 | Aucun menu, bouton ou lien ne mène à une action que le compte ne peut pas faire ; une URL saisie à la main affiche une page « accès refusé » claire. | tous | R1 |
| CPT-10 | **Second facteur TOTP** avec 10 codes de secours à usage unique : proposé à tous les comptes, **obligatoire pour SA** (un SA sans TOTP actif ne peut utiliser aucune fonction de la section 4.2 et est dirigé vers l'activation). Activer ou retirer le TOTP exige la ré-authentification (SEC-24, SEC-26). | soi | R1 |
| CPT-11 | E-mail d'alerte lors d'une connexion depuis un nouvel appareil. | soi | R2 |

### 4.2 Instance (`INST`) — super-administrateur

| Id | Exigence | Prio |
|---|---|---|
| INST-01 | **Premier démarrage** : le premier SA est créé en ligne de commande sur le serveur (aucun formulaire public d'installation). | R1 |
| INST-02 | **Réglages de l'instance** : nom, logo, e-mail de contact, langue par défaut, texte des mentions légales et de la politique de confidentialité, ouverture ou non de la création de comptes. Fermer la création de comptes n'empêche ni les inscriptions et candidatures sans compte ni les invitations ; l'interface prévient que proposer une activité exigera alors une invitation. Le mode démonstration n'est **pas** un réglage (DEMO-04). | R1 |
| INST-03 | **Utilisateurs** : recherche (nom, e-mail), filtres (rôle, vérifié, désactivé), pagination. | R1 |
| INST-04 | **Inviter** une personne (e-mail, nom, rôle initial « aucun » ou AD — jamais SA) : elle reçoit un lien à usage unique valable 48 h pour définir son mot de passe. Si l'adresse a déjà un compte, aucune invitation ni changement de rôle n'a lieu (réponse identique). | R1 |
| INST-05 | **Fiche de compte** : identité, rôles globaux, objets gérés, équipes dirigées, activités ; actions : donner / retirer AD ou SA (ROL-05, ré-authentification), renvoyer la vérification, forcer une réinitialisation, désactiver / réactiver, révoquer les sessions. | R1 |
| INST-06 | **Supervision** : listes de tous les lieux et évènements, avec accès à leur espace de gestion ; réattribution des gestionnaires d'un objet orphelin. | R1 |
| INST-07 | **Journal d'audit** (SEC-12) : consultation simple — liste paginée, filtres par période, type d'action et acteur. Pas d'export ni de recherche plein texte en R1. | R1 |
| INST-08 | **Informations d'instance publiques** : nom, logo, version de l'API, version minimale du client, langues, indicateur « démonstration », ouverture de la création de comptes ; c'est ce que lit l'application mobile en se connectant à une URL (MOB-02). | R1 |
| INST-09 | **Installation** : une instance complète (API, site, base) s'installe par une procédure documentée en une commande sur un serveur avec Docker ; la mise à jour applique les migrations sans perte de données. PostgreSQL est requis : l'hébergement PHP mutualisé sans PostgreSQL n'est pas pris en charge (DEC-09). Une commande de vérification du déploiement bloque le démarrage en production si la configuration est dangereuse (SEC-30). | R1 |
| INST-10 | **Types d'activité modifiables** par le SA (en R1 la liste est fixe, PROP-02). | R2 |

### 4.3 Lieux et agencement (`LIEU`)

| Id | Exigence | Rôles | Prio |
|---|---|---|---|
| LIEU-01 | **Mes lieux** : cartes (nom, ville, nombre d'emplacements, nombre d'évènements accueillis). Des évènements qu'il ne gère pas, le GL ne voit que nom et dates s'ils sont publiés, sinon la mention « un évènement non publié » (SEC-21). | GL, SA | R1 |
| LIEU-02 | **Créer un lieu** (assistant) : nom, adresse ; étape facultative **« co-gestionnaires »** (invitations, ROL-04) ; ouvre l'agencement. | AD, SA | R1 |
| LIEU-03 | **Informations** : nom, adresse, coordonnées, informations d'accès et d'accessibilité (texte brut). | GL, SA | R1 |
| LIEU-04 | **Agencement** : arbre étages → salles → stands sur une seule page ; ajouter, renommer, réordonner (boutons monter / descendre et glisser-déposer), déplacer un stand vers une autre salle, supprimer. L'ordre défini ici est l'ordre d'affichage partout. Déplacer un emplacement est refusé s'il crée un chevauchement de créneaux (PROG-R2) dans un évènement non archivé ; le refus liste les créneaux lisibles par le demandeur et compte les autres (SEC-21). | GL, SA | R1 |
| LIEU-05 | **Réglages d'un emplacement** (panneau latéral dans LIEU-04) : capacité indicative, matériel disponible (nom, quantité), notes d'accessibilité. | GL, SA | R1 |
| LIEU-06 | **Suppression protégée** : supprimer un emplacement utilisé (créneau, poste ou élément de plan d'un évènement **non archivé**, ou élément de plan) est refusé avec la liste de ce qui le référence, bornée à ce que le demandeur peut lire (SEC-21). Un emplacement inutilisé se supprime avec ses enfants inutilisés après confirmation. Un emplacement qui n'est plus référencé que par des évènements archivés est **désactivé** (LIEU-10), pas supprimé. | GL, SA | R1 |
| LIEU-07 | **Gestionnaires du lieu** (ROL-04) : invitations, liste, retrait. | GL, SA | R1 |
| LIEU-08 | **Dupliquer un lieu** (agencement et plans, fichiers copiés, sans les évènements). Réservé aux comptes à la fois GL de la source et AD, et aux SA ; l'auteur devient seul gestionnaire de la copie ; gestionnaires et organisateurs autorisés de la source ne sont pas copiés. | GL + AD, SA | R1 |
| LIEU-09 | **Supprimer un lieu** : refusé tant qu'un évènement l'utilise (le refus compte les évènements sans les nommer s'ils ne sont pas lisibles par le demandeur). | GL, SA | R1 |
| LIEU-10 | **Désactiver / réactiver un emplacement** : désactivé, il n'est plus proposé pour de nouveaux créneaux, postes ou éléments de plan, mais reste affiché dans les évènements et plans existants. | GL, SA | R1 |
| LIEU-11 | **Organisateurs autorisés** : le GL invite (ROL-04) des comptes autorisés à créer des évènements sur ce lieu ; liste, invitations en attente, retrait. Le retrait n'affecte pas les évènements déjà créés. Un organisateur autorisé n'obtient **aucun** droit sur le lieu au-delà de la lecture bornée du GE (SEC-21). | GL, SA | R1 |
| LIEU-12 | **Journal du lieu** : ajouts et retraits de gestionnaires et d'organisateurs autorisés, publications de plans, duplications (SEC-12) ; liste paginée. | GL, SA | R1 |

### 4.4 Plans du lieu (`PLAN`)

Un lieu a autant de **plans** (variantes) que nécessaire : un plan général, un plan par étage, un
plan par salle… Chaque plan choisit quels emplacements il montre.

| Id | Exigence | Rôles | Prio |
|---|---|---|---|
| PLAN-01 | **Liste des plans** d'un lieu : vignette, nom, nombre d'éléments, publié ou non ; créer, dupliquer (le fichier d'image est copié), renommer, réordonner, supprimer. | GL, SA | R1 |
| PLAN-02 | **Créer un plan** : nom, image d'arrière-plan (JPEG, PNG ou WebP ; limites en SECURITY annexe A ; SEC-10), et optionnellement un emplacement « sujet » (plan de tel étage / telle salle) qui préremplit la liste des emplacements à placer avec ses descendants. | GL, SA | R1 |
| PLAN-03 | **Éditeur** : l'image en fond, à côté l'arbre des emplacements actifs du lieu avec pour chacun « placé / non placé ». Placer un emplacement = le choisir puis poser soit un **marqueur** (un clic), soit un **polygone** (clics successifs, fermeture sur le premier point ou par « Terminer » ; 3 à 50 sommets). Un emplacement apparaît au plus une fois par plan ; 500 éléments au plus par plan. Étages, salles et stands sont tous plaçables. | GL, SA | R1 |
| PLAN-04 | **Modifier un élément** : déplacer un marqueur, déplacer un polygone ou ses sommets, ajouter / retirer un sommet, retirer du plan, masquer le libellé. | GL, SA | R1 |
| PLAN-05 | **Édition au clavier et au toucher** : chaque élément est sélectionnable dans la liste, déplaçable aux flèches (pas fin : 0,1 % de l'image ; pas large : 1 %), supprimable ; sur écran tactile, appui pour poser, glisser pour déplacer, zoom par pincement. Aucune action n'exige la souris. | GL, SA | R1 |
| PLAN-06 | **Numérotation automatique** : à la création d'un élément, il reçoit le plus petit numéro libre du plan. | — | R1 |
| PLAN-07 | **« Renuméroter les éléments »** : recalcule tous les numéros de 1 à N. Algorithme (implémenté une seule fois, côté serveur) : (1) point d'ancrage d'un élément = le point du marqueur, ou le centre de la boîte englobante du polygone ; (2) les éléments placés forment une forêt : le parent d'un élément est son plus proche ancêtre (agencement) placé sur ce plan ; (3) numérotation en parcours préfixe (un conteneur avant son contenu) ; (4) entre frères ou racines : d'abord l'ordre d'agencement de leur étage, puis la bande horizontale `floor(y × 20)` (bandes de 5 % de la hauteur de l'image), puis `x` croissant, puis l'ordre d'agencement, puis l'identifiant. Un **aperçu « ancien → nouveau »** de chaque élément modifié est montré avant validation (appel `dryRun`, qui n'écrit rien). Critères : le résultat est une permutation de 1..N ; renuméroter deux fois ne change rien ; le résultat ne dépend pas de l'ordre de création ; un plan de référence des données d'exemple a une numérotation attendue écrite dans le test. | GL, SA | R1 |
| PLAN-08 | **Numéro manuel** : le gestionnaire peut saisir le numéro d'un élément (entier de 1 à 9999). Un doublon est **impossible** : la saisie d'un numéro déjà pris propose « échanger avec l'élément n° X » ou annule ; le serveur refuse tout enregistrement contenant un doublon (SEC-14). Tests : échange 3 ↔ 7, renumérotation complète, deux échanges concurrents sans doublon. | GL, SA | R1 |
| PLAN-09 | **Légende** : liste de tous les éléments visibles, triée par numéro, avec nom complet (étage › salle › stand) et type ; affichée à côté du plan dans l'éditeur, sur le site et à l'export. Un clic dans la légende met l'élément en évidence, et inversement. | tous | R1 |
| PLAN-10 | **Export PNG** du plan avec ses numéros **et** sa légende, dessiné par le navigateur. Grand côté ≥ 3508 px et petit côté ≥ 2480 px (A4 à 300 ppp), orientation selon l'image. Numéros en pastille : chiffres ≥ 42 px de haut (10 pt à 300 ppp), contraste ≥ 4,5:1 avec la pastille, liseré de 4 px contrasté avec le fond. Légende en corps ≥ 33 px (8 pt), sur plusieurs colonnes si besoin. Options : légende **« à droite »** ou en **« fichier séparé »** (second PNG de mêmes dimensions). Nom de fichier `plan-{slug}-{nom}.png`. Si l'appareil ne peut pas produire cette taille de canevas, repli automatique à 150 ppp (1754 × 1240 px au moins) avec un message qui le dit. **Impression** par le navigateur : seuls le plan et la légende sont visibles, le plan tient sur une page, aucune ligne de légende n'est coupée. Critères : un test décode le PNG téléchargé (dimensions, N pastilles sur le plan de référence, comparaison d'image avec tolérance) ; la fonction de mise en page est pure et testée unitairement ; capture en média `print`. | GL, GE, SA | R1 |
| PLAN-11 | **Publication** : un plan est brouillon ou publié. Chaque évènement choisit, parmi les plans publiés de son lieu, ceux qu'il affiche et dans quel ordre (EVT-07). Un plan n'est **public** que s'il est affiché par un évènement publié (SEC-10). Dépublier ou supprimer un plan affiché par un évènement non archivé est refusé (liste bornée, SEC-21). Les modifications enregistrées d'un plan publié sont visibles immédiatement ; l'éditeur le rappelle. | GL (publier), GE (choisir) | R1 |
| PLAN-12 | **Plan interactif public** : sur la page de l'évènement, chaque élément est un lien vers le **programme de cet emplacement** pour tout l'évènement (PUB-05), sous-emplacements compris. Survol et focus affichent le nom ; la légende offre les mêmes liens (alternative accessible obligatoire). | tous | R1 |
| PLAN-13 | **Cohérence** : si un emplacement est renommé, le plan suit ; s'il est supprimé (LIEU-06 l'interdit tant qu'il est sur un plan), le gestionnaire doit d'abord le retirer du plan — la liste de blocage indique les plans concernés. Remplacer l'image de fond conserve les éléments (coordonnées relatives) et avertit si les proportions changent de plus de 1 %. | GL, SA | R1 |
| PLAN-14 | Sur un plan interactif public, indiquer **ce qui s'y passe maintenant** (séance en cours par emplacement). | tous | R2 |
| PLAN-15 | **Cible d'un élément** au choix : programme de l'emplacement (défaut) ou un autre plan (étage → plan de l'étage). | GL, SA | R2 |
| PLAN-16 | **Annuler / rétablir** pendant la session d'édition ; **changer la forme** d'un élément (marqueur ↔ polygone). | GL, SA | R2 |
| PLAN-17 | Export PNG : disposition de la légende **« en dessous »**. | GL, GE, SA | R2 |

### 4.5 Évènements (`EVT`)

États d'un évènement : `brouillon` → `publié` ⇄ `brouillon` (dépublier) ; `archivé` (réversible).
« Terminé » est déduit de la date de fin : un évènement terminé reste public, inscriptions,
propositions et candidatures closes.

| Id | Exigence | Rôles | Prio |
|---|---|---|---|
| EVT-01 | **Mes évènements** : à venir, brouillons, passés, archivés ; pour chacun, ce qui attend une action (propositions, candidatures, créneaux bénévoles en manque, demandes). | GE, SA | R1 |
| EVT-02 | **Créer un évènement** (assistant) : nom et description ; **début et fin en date-heure** et **fuseau horaire** ; lieu (ROL-03) ; ouvertures (propositions, inscriptions, candidatures) ; étape facultative **« co-gestionnaires »** (invitations, ROL-04). Créé en brouillon. | AD, SA | R1 |
| EVT-03 | **Tableau de bord de l'évènement** : états de publication (évènement, programme), compteurs (créneaux vides / pourvus, propositions à traiter, places prises / jauge, couverture bénévole, candidatures en attente, demandes d'annulation et de bénévoles ouvertes, modifications d'activité à valider), alertes (EVT-10), raccourcis. | GE, SA | R1 |
| EVT-04 | **Informations** : nom ; adresse publique (identifiant d'URL modifiable, avec avertissement si l'évènement est publié ; **réservé seulement à la publication** — en conflit, la publication est refusée, jamais d'erreur d'unicité en brouillon, SEC-25) ; description (texte mis en forme sûr) ; début, fin ; fuseau (**non modifiable une fois l'évènement publié** ; avant, le changement conserve les heures locales et le dit) ; lien externe de billetterie (HP-1) ; image de couverture ; **e-mail de contact public**, affiché sur PUB-02 et utilisé comme adresse de réponse des e-mails de l'évènement. | GE, SA | R1 |
| EVT-05 | **Ouvertures et réglages** : propositions d'activités (avec date limite facultative) ; inscriptions du public (avec date d'ouverture facultative) ; candidatures bénévoles (avec date limite facultative) ; « **les animateurs gèrent les inscriptions de leurs séances** » (oui par défaut, PROP-10) ; « **un compte est exigé pour s'inscrire** » (non par défaut) ; plafond de places simultanées par personne sur des séances qui se chevauchent (défaut : taille maximale de groupe, INS-11). | GE, SA | R1 |
| EVT-06 | **Publier / dépublier l'évènement** avec liste de contrôle (lieu choisi, dates cohérentes, description renseignée, adresse publique libre) et **aperçu** de la page publique réservé aux gestionnaires tant que l'évènement est en brouillon. Un brouillon est invisible du public, y compris par URL directe (404). Dépublier un évènement ayant des inscriptions ou des candidatures demande confirmation ; elles sont conservées et marquées « évènement indisponible » dans « Mon espace ». | GE, SA | R1 |
| EVT-07 | **Plans affichés** : choisir et ordonner les plans publiés du lieu (PLAN-11). | GE, SA | R1 |
| EVT-08 | **Gestionnaires de l'évènement** (ROL-04) : invitations, liste, retrait. | GE, SA | R1 |
| EVT-09 | **Modifier les dates ou le lieu** quand le programme existe. Dates : refusé si des **créneaux du programme** sortiraient des nouvelles dates (le message les liste) ; les créneaux bénévoles ne bloquent pas — ceux situés à plus de 7 jours des nouvelles dates sont listés en avertissement. Lieu : refusé tant qu'existent des créneaux, des postes localisés ou des plans affichés ; l'auteur doit satisfaire ROL-03 sur le lieu cible. | GE, SA | R1 |
| EVT-10 | **Alertes d'organisation**, calculées par le serveur sur les séances non annulées et les créneaux bénévoles non terminés, chacune avec un code stable et ses sujets : `shift_understaffed` (manque > 0, BENO-04) ; `host_overlap` (un même compte anime deux séances dont les horaires se recoupent strictement). Les données d'exemple contiennent exactement un cas de chaque code ; un test compare la liste complète. | GE, SA | R1 |
| EVT-11 | **Supprimer un évènement** : possible seulement en brouillon et sans inscription, candidature **ni proposition** ; sinon **archiver**. Un évènement `archivé` est invisible du public, en lecture seule pour ses gestionnaires, toujours lisible par les intéressés dans « Mon espace » (leurs propres objets, nom et dates de l'évènement) ; un GE peut le désarchiver. | GE, SA | R1 |
| EVT-12 | **Dupliquer vers une nouvelle édition** (réglages, créneaux vides, équipes, postes, créneaux bénévoles, types de badges, décalés aux nouvelles dates). Réservé aux comptes à la fois GE de la source et AD (ou SA), sous la règle ROL-03 ; l'auteur devient seul gestionnaire de la copie. | GE + AD, SA | R2 |
| EVT-13 | **Purge des données personnelles** : après la fin de l'évènement, un gestionnaire peut **anonymiser** inscriptions et candidatures (noms, e-mails, téléphones, accompagnants, messages, disponibilités, notes remplacés ; compteurs conservés) après confirmation et ré-authentification. À défaut, l'anonymisation est **automatique 24 mois après la fin**, annoncée aux gestionnaires 30 jours avant. | GE, SA | R1 |
| EVT-14 | **Publier le programme** séparément de l'évènement. Tant qu'il n'est pas publié, la page publique affiche « Programme à venir » ; aucune séance et aucun créneau n'est exposé par l'API publique, et les plans affichés n'offrent aucun lien vers le programme (PLAN-12) ; les appels « Proposer une activité » et « Devenir bénévole » fonctionnent. Liste de contrôle : au moins une séance visible. Dépublier le programme est possible, avec avertissement et confirmation s'il existe des inscriptions (conservées). | GE, SA | R1 |
| EVT-15 | **Journal de l'évènement** : ajouts et retraits de gestionnaires et responsables, publications, exports, générations de badges, anonymisations, consultations de coordonnées par un RE (SEC-12) ; liste paginée. | GE, SA | R1 |
| EVT-16 | **Reporter ou annuler un évènement entier** : décaler tous les créneaux de N jours, ou annuler toutes les séances avec une notification unique. | GE, SA | R2 |
| EVT-17 | **Bilan après évènement** : fréquentation, absences, heures bénévoles, attestation de bénévolat. | GE, SA | R2 |
| EVT-18 | **Alertes complémentaires** : `volunteer_hosting_conflict` (affectation active d'un bénévole recoupant une séance qu'il anime), `session_without_reachable_host` (aucun animateur ayant un compte actif à l'e-mail vérifié), `capacity_exceeded` (jauge > capacité indicative de l'emplacement), `volunteer_long_shift` (bénévole affecté plus de X heures d'affilée). | GE, SA | R2 |
| EVT-19 | Rappel aux gestionnaires 12 mois après la fin pour anonymiser (EVT-13). | GE, SA | R2 |

### 4.6 Programme : créneaux et séances (`PROG`)

Règles communes :

- **PROG-R1** Un créneau vise **un emplacement de n'importe quel niveau** : un stand (animation
  précise), une salle entière (concert), un étage entier (jeu d'enquête).
- **PROG-R2** Chaque créneau porte l'option **« occupe tout l'emplacement »** (cochée par défaut).
  Deux créneaux d'un même évènement **se chevauchent** s'ils se recoupent dans le temps et que
  (a) ils visent le même emplacement, ou (b) l'un vise un ancêtre de l'autre **et** le créneau de
  l'ancêtre occupe tout l'emplacement. Un créneau qui n'occupe pas tout son emplacement (jeu
  d'enquête sur un étage) cohabite avec les créneaux des sous-emplacements. Un chevauchement est
  refusé. Des créneaux adjacents (fin = début) ne se chevauchent pas. Entre deux évènements
  simultanés sur un même lieu : simple avertissement « emplacement occupé par un autre évènement
  de … à … », sans nom ni détail (SEC-21).
- **PROG-R3** Un créneau est inclus entre le début et la fin de l'évènement et a une durée
  positive.
- **PROG-R4** Les heures sont celles du fuseau de l'évènement, affichées telles quelles à tous
  (RT-01).
- **PROG-R5** Une **séance** est un objet propre (créneau, activité, réglages, état `planifiée` ou
  `annulée`). Un créneau porte au plus une séance non annulée. Inscriptions, liens des créneaux
  bénévoles et demandes référencent la séance, jamais le créneau. Déplacer une séance change son
  créneau et conserve ses inscriptions. Une séance annulée garde la trace de l'horaire et de
  l'emplacement qu'elle avait. Une séance commencée ou passée n'est ni déplaçable ni annulable.
- **PROG-R6** Une séance porte une **copie figée** des champs publics de son activité (nom,
  description, type, public visé) et de la liste de ses animateurs, prise au placement (PROP-14).

| Id | Exigence | Rôles | Prio |
|---|---|---|---|
| PROG-01 | **Planning** : frise par emplacement (arbre repliable étages / salles / stands), un jour à la fois, navigation entre les jours, filtres (vides, pourvus, emplacement) ; bascule vers une **vue liste** chronologique équivalente (accessible, utilisable sur téléphone). | GE, SA | R1 |
| PROG-02 | **Créer un créneau** : par sélection dans la frise ou par formulaire — emplacement (actif), début, fin, « occupe tout l'emplacement » (PROG-R2), matériel disponible, « proposable » (visible des animateurs comme créneau suggérable). | GE, SA | R1 |
| PROG-03 | **Créer des créneaux en série** : plusieurs emplacements × jours × plage horaire × durée (+ pause) ; aperçu avant création ; les créneaux en conflit sont listés et ignorés. | GE, SA | R1 |
| PROG-04 | **Modifier un créneau** (emplacement, horaires, options) par formulaire. Si le créneau porte une séance avec des inscrits ou des créneaux bénévoles liés, la confirmation indique combien de personnes sont concernées et suit PROG-08 (créneaux bénévoles liés, case « Prévenir », motif). | GE, SA | R1 |
| PROG-05 | **Placer une activité** sur un créneau vide : depuis une proposition (PROP-07), ou par **création rapide d'une activité de l'organisation**, rattachée à l'évènement et gérée par ses gestionnaires : nom, description, type, **nom d'animateur affiché (texte libre)**. Optionnellement, **inviter un animateur par e-mail** (ROL-04) : il devient animateur de l'activité à l'acceptation. Les gestionnaires ne sont pas animateurs de ces activités (ni badge Animateur, ni alerte `host_overlap`). Le placement crée une séance. | GE, SA | R1 |
| PROG-06 | **Réglages d'une séance** : visible ou masquée du public ; **accès** `libre` (aucune inscription, affiché « Entrée libre ») ou `sur inscription` (inscriptions **ouvertes ou fermées**) ; **jauge** (nombre maximal de personnes, vide = illimité) ; taille maximale d'un groupe par inscription (défaut : 10, plafonnée à la jauge) ; message aux inscrits (texte brut). À la création : visible, accès `sur inscription`, inscriptions **fermées**, jauge = effectif maximal conseillé de l'activité. Fermer les inscriptions conserve les inscrits. Masquer une séance ayant des inscrits demande confirmation et la laisse visible de ses inscrits. Action groupée « ouvrir les inscriptions de la sélection ». | GE, SA | R1 |
| PROG-07 | **Baisser la jauge** sous le nombre de places déjà prises est refusé ; le message donne le nombre de places prises. | GE, SA | R1 |
| PROG-08 | **Déplacer une séance** vers un autre créneau vide ; ses inscriptions sont conservées. Si des créneaux bénévoles sont liés, la confirmation propose pour chacun : *décaler du même écart* (refusé, avec la liste, si cela crée un chevauchement pour un bénévole affecté), *laisser tel quel*, *retirer le lien*. Case « Prévenir les personnes concernées » (cochée) et champ « motif » repris dans l'e-mail (NOTIF-04). Les bénévoles ne sont prévenus que si leur propre créneau change. | GE, SA | R1 |
| PROG-09 | **Annuler une séance** (motif facultatif, repris dans l'e-mail et affiché sur la séance annulée) : la séance passe à `annulée`, son créneau redevient vide (ou est supprimé, au choix) ; les inscriptions passent à « annulée par l'organisation » et les inscrits sont prévenus ; la séance reste visible « annulée » sur le site jusqu'à la fin de l'évènement. | GE, SA | R1 |
| PROG-10 | **Supprimer un créneau vide** ; un créneau pourvu doit d'abord voir sa séance annulée (PROG-09) ou déplacée. | GE, SA | R1 |
| PROG-11 | **Export du programme** : CSV et impression (par jour, par emplacement) ; **feuilles de pointage des inscrits** imprimables par séance, en lot (repli quand le réseau manque, HL-04). | GE, SA | R1 |
| PROG-12 | Export iCalendar du programme public et de « mon programme ». | tous | R2 |
| PROG-13 | **Échanger** deux séances de créneau. | GE, SA | R2 |
| PROG-14 | Modifier un créneau par **glisser / redimensionner** dans la frise, avec confirmation. | GE, SA | R2 |

### 4.7 Activités et propositions — espace de l'animateur (`PROP`)

Les animateurs **proposent librement** leur activité à un évènement et **suggèrent** des créneaux.
Rien n'entre au programme sans décision d'un gestionnaire.

Cycle de vie d'une proposition : `envoyée` → `retenue` (acceptée, à placer) → `placée` (au moins
une séance planifiée) ; `refusée` ; `retirée`. Transitions du gestionnaire : `envoyée` → `retenue` ;
`envoyée` ou `retenue` → `refusée` ; `refusée` → `envoyée` (« remettre en attente ») ; `retenue` →
`placée` automatiquement à la première séance ; `placée` → `retenue` si toutes ses séances sont
annulées. Transitions de l'animateur : modifier tant qu'`envoyée` ; retirer tant qu'`envoyée` ou
`retenue`. Une seule proposition non retirée par activité et par évènement. Après la date limite
(EVT-05), aucune nouvelle proposition ; les existantes restent modifiables.

| Id | Exigence | Rôles | Prio |
|---|---|---|---|
| PROP-01 | **Mes activités** : liste avec, pour chacune, ses propositions et ses séances par évènement. | AN | R1 |
| PROP-02 | **Créer / modifier une activité** : nom, description (texte mis en forme sûr), type (**liste fixe traduite** : jeu de rôle, jeu de société, concert, conférence, atelier, autre), durée habituelle, effectif conseillé (minimum, maximum), public visé (texte), matériel nécessaire, besoins particuliers. 20 activités au plus par compte. Les effets d'une modification sur les séances existantes suivent PROP-14. | AN | R1 |
| PROP-03 | **Co-animateurs** : inviter par e-mail (ROL-04), retirer ; le dernier animateur ne peut pas se retirer ; 10 co-animateurs au plus par activité. Un co-animateur ajouté après le placement d'une séance n'y apparaît qu'après validation (PROP-14). | AN | R1 |
| PROP-04 | **Proposer une activité à un évènement publié** ouvert aux propositions (EVT-05, SEC-25) : choisir l'activité (ou la créer dans le même formulaire), indiquer le **nombre de séances souhaitées**, puis ajouter zéro à 10 **suggestions** — soit un créneau « proposable » existant, soit une plage libre (jour, début, fin, emplacement souhaité facultatif) — et un message aux organisateurs. Sans aucune suggestion, la proposition signifie « placez-moi où vous voulez ». Le formulaire est consultable sans compte ; à l'envoi, l'utilisateur non connecté crée un compte ou se connecte, et sa saisie est conservée localement puis restaurée après vérification. 5 propositions actives au plus par compte et par évènement. | tout compte (devient AN) | R1 |
| PROP-05 | **Suivre ses propositions** : état (cycle ci-dessus), séances obtenues, message de l'organisation. | AN | R1 |
| PROP-06 | **Modifier ou retirer une proposition** selon le cycle ci-dessus ; une fois `placée`, se retirer d'une séance passe par une **demande d'annulation** (PROP-13). | AN | R1 |
| PROP-07 | **Traiter les propositions** (gestionnaire) : file des propositions `envoyée` et `retenue`, avec l'activité, l'animateur, le nombre de séances souhaitées, ses suggestions affichées **sur le planning** (surimpression, avec indication des conflits). Actions : *retenir* sans placer (« vous êtes retenu, horaire à venir »), *placer* sur un créneau vide existant, *créer un créneau* à partir d'une suggestion puis y placer l'activité, placer plusieurs fois (activité répétée), *refuser* avec message facultatif, *remettre en attente*. | GE, SA | R1 |
| PROP-08 | Les suggestions sont **indicatives** : elles ne réservent rien, ne bloquent aucun créneau, et plusieurs propositions peuvent suggérer la même plage. | — | R1 |
| PROP-09 | **Page « Ma séance »** : horaire, emplacement (avec plan), matériel disponible face au matériel nécessaire, état des inscriptions (places prises / jauge), bénévoles prévus, lien public. | AN, GE | R1 |
| PROP-10 | **Inscrits de ma séance** : nom et effectif de chaque inscription, total, liste imprimable. Si le réglage de l'évènement le permet (EVT-05, oui par défaut), l'animateur peut sur ses séances : **ajouter une inscription sur place** (nom, effectif, dans la limite de la jauge — sans forçage), **annuler une inscription** (motif facultatif, l'inscrit est prévenu), **pointer la présence**, **ouvrir ou fermer les inscriptions**. Il ne modifie ni la jauge ni les autres réglages. L'animateur ne voit **jamais** l'e-mail ni le téléphone des inscrits. | AN, GE | R1 |
| PROP-11 | **Bénévoles de ma séance** : voir les bénévoles affectés aux créneaux bénévoles liés à la séance (nom seulement), pointer leur arrivée / départ — pointage marqué **« déclaré par l'animateur »**, accepté seulement à ± 2 h autour du créneau, corrigeable par GE et RE ; **demander** des bénévoles (nombre, consignes ; 5 demandes ouvertes au plus par séance) — la demande apparaît chez les gestionnaires, qui créent ou non le créneau bénévole (BENO-11). L'animateur n'affecte jamais un bénévole. | AN | R1 |
| PROP-12 | **Supprimer une activité** : refusé tant qu'elle a une proposition non retirée ou une séance. | AN | R1 |
| PROP-13 | **Demande d'annulation d'une séance** par l'animateur (motif) : états `ouverte`, `acceptée` (déclenche PROG-09), `refusée` ; listée au tableau de bord (EVT-03) ; l'animateur est notifié de la décision (NOTIF-09). | AN (demander), GE, SA (décider) | R1 |
| PROP-14 | **Copie figée et validation** : au placement, la séance garde une copie des champs publics de l'activité (nom, description, type, public visé) et de la liste des animateurs (PROG-R6). Toute modification ultérieure de ces champs par l'animateur crée une **demande de mise à jour** par évènement non terminé concerné, notifiée aux gestionnaires (NOTIF-06) ; elle n'est visible du public qu'après **validation par un GE** de cet évènement (accepter / refuser). Un co-animateur ajouté après le placement n'apparaît sur le site et dans les badges, et n'accède aux inscrits, qu'après validation du GE. Les évènements terminés gardent définitivement leur copie. | AN (demander), GE, SA (valider) | R1 |
| PROP-15 | **Message relayé** de l'animateur à ses inscrits, sans exposer les adresses. | AN | R2 |

### 4.8 Inscriptions du public (`INS`)

Cycle de vie : `à confirmer` (sans compte, 15 minutes) → `confirmée` → `annulée` ou `annulée par
l'organisation`. Une inscription `à confirmer` arrivée à échéance est supprimée, e-mail compris.

| Id | Exigence | Rôles | Prio |
|---|---|---|---|
| INS-01 | **S'inscrire à une séance** depuis le site public quand : l'évènement est publié, **le programme est publié**, la séance est **visible**, d'accès `sur inscription`, ni annulée ni commencée, et les inscriptions de l'évènement et de la séance sont ouvertes ; sinon 404 ou refus (SEC-25). Formulaire : nom de l'inscription, **nombre de personnes** (entier de 1 à la taille maximale de groupe), noms des accompagnants facultatifs. | tous | R1 |
| INS-02 | **Jauge bloquante** : places prises = somme des effectifs des inscriptions `confirmée`, et `à confirmer` dont l'échéance n'est pas passée (calculé à la lecture, indépendamment de la tâche de nettoyage). Une inscription est refusée si elle ferait dépasser la jauge ; le public voit les places restantes = max(0, jauge − effectifs `confirmée`) : les places retenues par une demande `à confirmer` ne sont pas montrées, une inscription peut donc être refusée alors qu'il semble rester une place ; le gestionnaire voit le compte exact ; deux inscriptions simultanées ne peuvent jamais dépasser la jauge (SEC-14). Une séance pleine affiche « complet ». | — | R1 |
| INS-03 | **Inscription sans compte** (si l'évènement ne l'interdit pas, EVT-05) : e-mail obligatoire ; l'inscription est créée `à confirmer`, les places sont retenues **15 minutes** ; le lien envoyé par e-mail ouvre une page qui affiche le contenu soumis et un bouton « Confirmer » (aucun lien ne confirme par simple ouverture, SEC-13). Une confirmation tardive retente l'inscription et échoue proprement si la séance est pleine. La réponse à l'écran est la même que l'e-mail corresponde ou non à un compte ou à une inscription existante. Limitation de débit et pot de miel anti-robots (SEC-09), anti-blocage (INS-11). | anonyme | R1 |
| INS-04 | **Une inscription non annulée par personne et par séance** (compte ou e-mail canonique). Connecté : s'inscrire de nouveau renvoie vers la modification de sa propre inscription. Sans session : la réponse à l'écran est identique qu'une inscription existe ou non ; l'accès à l'existante ne passe que par le **lien de gestion**, renvoyé à l'adresse (au plus 1 envoi par heure, par adresse et par inscription) ; une tentative sur une adresse ayant une demande non confirmée la remplace. Une réinscription est possible après annulation. Un ajout manuel par un gestionnaire n'occupe pas cette unicité (SEC-22). | — | R1 |
| INS-05 | **Chevauchement** : s'inscrire à deux séances qui se recoupent est signalé avant validation. | PA | R2 |
| INS-06 | **Mes inscriptions** : par évènement, chronologiques, avec lieu, horaire, état (confirmée, à confirmer, annulée, annulée par l'organisation). | PA | R1 |
| INS-07 | **Modifier** (nom, nombre de personnes — entier ≥ 1, dans la limite des places restantes et de la taille de groupe) ou **annuler** une inscription jusqu'au début de la séance. Sans compte : par le lien de gestion signé reçu par e-mail (SEC-17), qui ne montre que cette inscription. | PA, anonyme (lien) | R1 |
| INS-08 | **Inscriptions d'un évènement** (gestionnaire) : par séance, places prises / jauge, recherche par nom, **ajout manuel** (nom, effectif, contact facultatif — peut dépasser la jauge après confirmation explicite ; les places restantes valent alors 0 ; la saisie d'un e-mail ne rattache rien à un compte), annulation (motif facultatif, repris dans l'e-mail), pointage, export CSV. | GE, SA | R1 |
| INS-09 | **Liste d'attente** quand une séance est pleine, avec promotion automatique à la libération d'une place. | — | R2 |
| INS-10 | **« Retrouver mes inscriptions »** : saisir son e-mail pour recevoir les liens de gestion de ses inscriptions à venir (réponse identique que l'adresse soit connue ou non ; débit limité, SEC-29). | anonyme | R1 |
| INS-11 | **Anti-blocage de la jauge** : par séance, les places retenues par des inscriptions `à confirmer` ne dépassent jamais le plus grand de 2 places ou 20 % de la jauge ; au-delà, la demande est refusée (« réessayez dans quelques minutes »). Par adresse cliente : 1 demande non confirmée par séance, 3 par évènement. Par compte et par e-mail : au plus N places simultanées sur des séances qui se chevauchent (réglage EVT-05) et 20 inscriptions actives par évènement. | — | R1 |
| INS-12 | **Inscriptions par personne** (gestionnaire) : vue regroupant les inscriptions d'un évènement par compte ou e-mail, avec **annulation groupée** et **blocage** d'une adresse ou d'un compte pour cet évènement. | GE, SA | R1 |

### 4.9 Bénévolat — organisation (`BENO`)

Le planning bénévole est **souvent lié** au programme mais n'en **dépend pas**.

- **BENO-R1** Un **poste** a un nom, une description publique, des consignes, des compétences
  souhaitées (texte libre), une équipe facultative et un emplacement facultatif de **n'importe
  quel niveau** (étage, salle, stand) ou un lieu en texte libre (« parking », « itinérant »).
- **BENO-R2** Un **créneau bénévole** appartient à un poste ; ses horaires sont libres : avant,
  pendant ou après une séance, et même hors des dates de l'évènement (montage, démontage). Il peut
  porter un **lien indicatif** vers une séance (« en renfort de… ») : ce lien n'impose ni horaire ni
  emplacement, et disparaît sans supprimer le créneau si la séance est annulée (les gestionnaires
  en sont avertis).
- **BENO-R3** Besoin d'un créneau : minimum (entier ≥ 0) et maximum (entier ≥ minimum ; **vide =
  pas de plafond**, même convention que la jauge).
- **BENO-R4** Un poste est **« proposé au public »** ou **« interne »** (défaut : interne). Le
  formulaire public ne montre que les postes proposés : nom, description publique, horaires des
  créneaux ; jamais besoins minimum / maximum, effectif affecté ni consignes. Les consignes ne
  sont lues que par les GE, les RE de l'équipe et les bénévoles **affectés** au poste.
- **BENO-R5** États : candidature `à confirmer` (sans compte, 7 jours, puis supprimée) → `en
  attente` → `acceptée` ou `refusée` ; `retirée`. Affectation `affectée` → `présent` (arrivée
  pointée) → `terminée` (départ pointé) ; `absent` ; `désistée` (par le bénévole) ; `retirée` (par
  un gestionnaire). Souhait `à traiter`, `accepté`, `décliné`, `retiré` ; il repasse `à traiter` si
  son affectation est retirée par un gestionnaire, et devient `décliné` si son créneau est supprimé.

| Id | Exigence | Rôles | Prio |
|---|---|---|---|
| BENO-01 | **Équipes et postes** sur un même écran : équipes (nom, description, couleur, responsables par invitation, ROL-04) et postes (BENO-R1, BENO-R4) ; les postes sans équipe sont regroupés à part. Un RE ne peut ni créer un poste hors de son équipe ni changer l'équipe d'un poste. | GE, SA ; postes de son équipe : RE | R1 |
| BENO-02 | **Planning bénévole** : frise par poste (regroupés par équipe), jours de montage / démontage compris ; créer, modifier, déplacer, dupliquer un créneau bénévole ; création en série (plage × durée) ; option « ouvert au libre-service ». Vue liste équivalente (A11Y-05). | GE, RE (éq.), SA | R1 |
| BENO-03 | **Créer un créneau bénévole à partir d'une séance** : générer un créneau sur un poste, lié à la séance, avec une marge avant / après (ex. 15 min avant, 15 min après). | GE, RE (éq.), SA | R1 |
| BENO-04 | **Couverture** — l'écran qui répond à « avons-nous assez de monde ? ». Pour un créneau bénévole : `pourvus` = nombre d'affectations actives ; `manque` = max(0, minimum − pourvus) ; statut `en manque` (pourvus < minimum), `suffisant` (≥ minimum et sous le maximum), `complet` (= maximum). Vue en **tranches de 30 minutes** : par poste, besoin = somme des minimums des créneaux couvrant la tranche, pourvus = somme de leurs affectations actives. **Heures à pourvoir** = Σ manque × durée du créneau, en heures à 2 décimales. Liste « créneaux en manque » : triée par début croissant puis manque décroissant, créneaux terminés exclus. Filtres par équipe et par jour. Les données d'exemple ont un tableau de résultats attendus, vérifié par test. | GE, RE (éq.), SA | R1 |
| BENO-05 | **Candidatures** : file des candidatures `en attente` avec compétences, disponibilités et souhaits ; accepter, refuser (message facultatif), remettre en attente. Refuser ou remettre en attente une candidature `acceptée` retire ses affectations non pointées après confirmation ; le bénévole est prévenu. Une candidature refusée ou retirée peut être renvoyée tant que les candidatures sont ouvertes. | GE, SA | R1 |
| BENO-06 | **Traiter les souhaits** d'un bénévole accepté : pour un créneau existant choisi → affecter ; pour une **plage proposée** → *créer un créneau* sur ce poste à ces horaires et l'y affecter, *ajuster* un créneau existant (l'allonger, le décaler), *affecter à un créneau voisin*, ou *décliner* le souhait. États en BENO-R5. | GE, RE (éq.), SA | R1 |
| BENO-07 | **Affecter** un bénévole à un créneau depuis le planning ou la fiche : contrôles (candidature `acceptée`, pas de chevauchement avec ses autres affectations actives, capacité, plages de disponibilité déclarées — ce dernier forçable), chacun expliqué. Retirer une affectation. | GE, RE (éq.), SA | R1 |
| BENO-08 | **Ajouter un bénévole à la main** (nom, e-mail et téléphone facultatifs, compétences). La saisie d'un e-mail ne rattache rien et ne révèle pas l'existence d'un compte (SEC-22). Sans e-mail : fiche gérée uniquement par les gestionnaires, planning individuel imprimable. Avec e-mail : la personne reçoit une notification avec un lien pour **accepter le rattachement** à son compte ou **demander la suppression** de sa fiche. | GE, SA | R1 |
| BENO-09 | **Fiche bénévole** : coordonnées, statut, compétences, disponibilités, souhaits, affectations, heures prévues / faites, notes internes (jamais visibles du bénévole, ni de quiconque sur sa propre fiche). **RE** : nom, compétences, disponibilités et affectations de tous les bénévoles acceptés de l'évènement ; e-mail et téléphone **uniquement** des bénévoles ayant, sur un poste de son équipe, un souhait, une affectation prise en libre-service ou une affectation pointée ; jamais les notes internes. Chaque consultation de coordonnées par un RE est journalisée (EVT-15). | GE, SA ; RE restreint | R1 |
| BENO-10 | **Jour J** : vue « maintenant » des créneaux en cours et à venir ; pointer arrivée, départ, absence en un geste ; pensée pour le téléphone (A11Y-07). Le pointage exige une connexion (HL-04). | GE, RE (éq.), SA | R1 |
| BENO-11 | **Demandes des animateurs** (PROP-11) : liste, transformer en créneau bénévole ou décliner ; l'animateur est notifié (NOTIF-09). | GE, SA | R1 |
| BENO-12 | **Exports** : bénévoles, affectations, planning par bénévole et par poste (CSV, impression) ; **feuilles de pointage** imprimables par poste et par jour (repli quand le réseau manque). | GE, SA | R1 |
| BENO-13 | **Liste d'attente** d'un créneau complet et promotion automatique lorsqu'une place se libère. | — | R2 |
| BENO-14 | Messages groupés aux bénévoles (équipe, poste, non-affectés) et rappel la veille. | GE, RE | R2 |
| BENO-15 | Créer des créneaux bénévoles **en lot** à partir d'une sélection de séances. | GE, RE (éq.), SA | R2 |
| BENO-16 | **Champs personnalisés** du formulaire bénévole (majeur ou mineur, repas, taille de t-shirt), charte à accepter. | GE, SA | R2 |
| BENO-17 | Poste dont les **plages proposées sont acceptées d'office** (sans décision d'un gestionnaire). | GE, SA | R2 |

### 4.10 Bénévolat — espace du bénévole (`BEN`)

| Id | Exigence | Rôles | Prio |
|---|---|---|---|
| BEN-01 | **Formulaire public de candidature** d'un évènement **publié** ouvert aux candidatures (SEC-25) : identité (nom, e-mail, téléphone facultatif), compétences (texte libre), **disponibilités** (par jour, plages début–fin, commentaire), message ; puis **souhaits**, poste par poste parmi les postes **proposés au public** (BENO-R4) : cocher des **créneaux existants** (un créneau lié à une séance affiche « en renfort de ‹activité› »), et / ou **proposer une autre plage** sur ce poste (début, fin, commentaire — par exemple 1 h 30 là où des créneaux d'1 h sont prévus). Choix supplémentaire : « Peu importe, placez-moi où il y a besoin ». Les souhaits sont facultatifs ; 50 souhaits actifs au plus par candidature. | tous | R1 |
| BEN-02 | **Candidature sans compte** : confirmée par lien e-mail (page avec bouton, comme INS-03 ; délai : 7 jours, puis suppression) ; rattachée au compte vérifié de même adresse (CPT-08). Chaque e-mail au bénévole sans compte contient un **lien de gestion signé** (SEC-17) ouvrant sa page « Mon bénévolat » : lecture, modification des souhaits, désistement. | anonyme | R1 |
| BEN-03 | **Une candidature par personne et par évènement** (hors `refusée` et `retirée`, qui peuvent être renvoyées). Connecté : revenir sur le formulaire permet de la modifier. Sans session : réponse identique qu'une candidature existe ou non ; accès à l'existante uniquement par le lien de gestion, renvoyé à l'adresse (1 envoi par heure au plus) ; une demande non confirmée est remplacée. | — | R1 |
| BEN-04 | **Mon bénévolat** : statut de la candidature, souhaits et leur état, affectations à venir (poste, lieu avec plan, consignes des postes où il est affecté), heures prévues / faites. | BE | R1 |
| BEN-05 | **Modifier ses coordonnées, compétences, disponibilités et souhaits** : ajouter ou retirer un souhait tant qu'il n'est pas traité. Un changement de nom après acceptation est signalé aux GE et marque le badge « à vérifier » (BADGE-02). | BE | R1 |
| BEN-06 | **Libre-service** : un bénévole accepté **ayant un compte** peut s'inscrire directement sur un créneau « ouvert au libre-service » (mêmes contrôles que BENO-07, non forçables) ; un créneau au maximum affiche « complet ». | BE | R1 |
| BEN-07 | **Proposer une plage après coup** : depuis « Mon bénévolat », proposer une plage sur un poste proposé au public (souhait de type plage), y compris sur un poste sans aucun créneau défini (buvette, entrée…). La plage reste une proposition jusqu'à décision d'un gestionnaire (BENO-06). | BE | R1 |
| BEN-08 | **Se désister** d'une affectation (impossible une fois pointé) ; **retirer sa candidature** (ses affectations non pointées passent à `désistée`). Les gestionnaires sont prévenus (NOTIF-06). | BE | R1 |
| BEN-09 | Les souhaits et propositions sont **indicatifs** : seule une affectation engage ; un bénévole n'est jamais affecté sur une plage proposée sans décision d'un gestionnaire ou d'un responsable. | — | R1 |

### 4.11 Badges (`BADGE`)

| Id | Exigence | Rôles | Prio |
|---|---|---|---|
| BADGE-01 | **Types de badge** d'un évènement : nom interne, **libellé imprimé** (« BÉNÉVOLE », « STAFF », « SÉCURITÉ », « INFOS », « PRESSE »…), couleur d'accent, modèle. Créer, modifier, dupliquer, supprimer autant de types que nécessaire. | GE, SA | R1 |
| BADGE-02 | Deux types sont **fournis et alimentés automatiquement** : **Bénévole** (candidatures `acceptée` ; nom imprimé = nom de la candidature ; ligne secondaire = équipe ou poste principal) et **Animateur** (animateurs **validés** des séances non annulées, PROP-14 ; nom imprimé = nom affiché du compte, ou nom d'animateur en texte libre d'une activité de l'organisation ; ligne secondaire = nom de l'activité), avec un modèle visuellement distinct. Leurs entrées sont **persistantes**, identifiées par (type, bénévole) ou (type, animateur) ; le recalcul, fait à chaque ouverture de la liste et à chaque génération, ajoute les nouvelles et marque « à retirer » celles qui ne sont plus éligibles, sans les supprimer. Une entrée dont le nom a changé après acceptation est marquée « à vérifier » (BEN-05). | GE, SA | R1 |
| BADGE-03 | **Listes libres** : pour tout autre type, le gestionnaire compose la liste à la main — ajouter une ligne (nom, ligne secondaire facultative), coller plusieurs noms (un par ligne), importer un CSV (1 Mo, 2 000 lignes, UTF-8, 2 colonnes au plus), ou **ajouter depuis** les bénévoles / animateurs / gestionnaires filtrés (équipe, poste) — ajout ponctuel, la liste n'est pas dynamique. Modifier, retirer, dédoublonner. | GE, SA | R1 |
| BADGE-04 | **Modèle** : nom de l'évènement, logo ou image (facultatif), nom de la personne, ligne secondaire, bandeau du type dans sa couleur ; format de badge au choix : **86 × 54 mm** ou **A6** ; recto seul. Nom : corps de départ 28 pt, réduit par pas de 1 pt jusqu'à 14 pt pour tenir sur une ligne, puis 2 lignes à 14 pt, puis troncature avec « … ». Ligne secondaire : 11 pt, 1 ligne, tronquée. Texte du bandeau : contraste ≥ 4,5:1 (noir ou blanc choisi automatiquement). | GE, SA | R1 |
| BADGE-05 | **Générer le PDF** d'un type entier, d'une sélection de personnes ou d'une seule (réimpression) : planche A4 portrait ; 86 × 54 mm : 2 × 5 = 10 badges par page ; A6 : 2 × 1 = 2 par page (réduit de façon à laisser 5 mm pour les traits de coupe) ; traits de coupe de 0,2 mm hors de la zone du badge ; police libre embarquée. **500 badges au plus par génération** (au-delà : générer par sélections). **Aperçu** de la première page dans la page, sans greffon ni cadre. Critères vérifiés par test : nombre de pages = ⌈N / badges par page⌉ ; pages de 210 × 297 mm ; toutes les polices embarquées ; chaque nom extrait tel quel du PDF, y compris « Zoé Ÿann-Noëlle Œuvrard » et un nom de 60 caractères ; la boîte de chaque nom est contenue dans le rectangle de son badge. | GE, SA | R1 |
| BADGE-06 | **Badges vierges** : générer N badges sans nom d'un type (inscriptions de dernière minute), N ≤ 500. | GE, SA | R1 |
| BADGE-07 | **Suivi d'impression** : date de dernière génération par badge ; filtre « jamais imprimés » pour n'imprimer que les nouveaux. (Les entrées de badge sont déjà persistantes en R1, BADGE-02.) | GE, SA | R2 |
| BADGE-08 | Code QR par badge et pointage par scan. | GE | R2 |
| BADGE-09 | Format de badge **A7** (2 × 3 = 6 par page). | GE, SA | R2 |

### 4.12 Site public (`PUB`) et accessibilité

Le site public est une partie **distincte et extensible** du frontend : qui installe sa propre
instance peut ajouter ses pages (présentation de l'association, partenaires…) en créant de
nouvelles routes Svelte, sans toucher aux espaces connectés (`docs/ARCHITECTURE.md` §4.2).

| Id | Exigence | Prio |
|---|---|---|
| PUB-01 | **Accueil** : évènements publiés à venir (nom, dates, lieu, résumé), puis évènements publiés terminés. Les évènements archivés n'y figurent pas. | R1 |
| PUB-02 | **Page d'un évènement** : présentation, dates, lieu et accès, e-mail de contact public, lien de billetterie externe, appels à l'action selon les ouvertures (« Proposer une activité », « Devenir bénévole »), plans affichés, puis programme s'il est publié, sinon « Programme à venir » (EVT-14). | R1 |
| PUB-03 | **Chronologie** : le programme est présenté **jour par jour**. Évènement d'un jour : pas d'onglets. Plusieurs jours : onglets (motif ARIA « tabs », flèches gauche / droite) dont l'état est dans l'URL (`?day=AAAA-MM-JJ`). Jour par défaut : le jour courant dans le fuseau de l'évènement pendant l'évènement, le premier jour avant, le dernier après. Structure : `h2` = jour en toutes lettres, `h3` = heure de début, `ul` de séances ; nom accessible d'une séance = « HH:MM–HH:MM, nom, type, emplacement complet, places restantes, complet ou entrée libre » ; état « annulée » visible. Une séance passant minuit figure au jour de son début. Séances masquées absentes. Lecture non paginée, bornée à 500 séances par jour (exception à RT-08). Critères : 0 violation axe ; nombre et ordre des éléments conformes aux données d'exemple ; parcours clavier complet ; réagencement à 320 px sans défilement horizontal. | R1 |
| PUB-04 | **Filtres** du programme : type d'activité, emplacement, « avec places disponibles », recherche par nom ; l'état des filtres est dans l'URL (partageable). | R1 |
| PUB-05 | **Programme d'un emplacement** : toutes les séances d'un étage, d'une salle ou d'un stand (sous-emplacements compris) sur toute la durée de l'évènement, jour par jour ; il inclut les séances des ancêtres qui n'occupent pas tout leur emplacement (PROG-R2), marquées « dans toute la salle » ou « dans tout l'étage ». C'est la cible des plans interactifs (PLAN-12). | R1 |
| PUB-06 | **Page d'une séance** : description de l'activité (copie validée, PROP-14), animateurs (nom affiché seulement), horaire, emplacement avec sa position sur le plan, places restantes ou « Entrée libre », bouton d'inscription (INS-01), motif si annulée. | R1 |
| PUB-07 | **Pendant l'évènement** : repère « en ce moment » et « à suivre » en tête du jour courant. | R1 |
| PUB-08 | **Mon programme** : pour un compte connecté, ses inscriptions, séances animées et créneaux bénévoles réunis dans une même chronologie. | R1 |
| PUB-09 | **Pages légales** de l'instance (mentions, confidentialité) et page de contact, alimentées par INST-02. | R1 |
| PUB-10 | **Pages propres à l'instance** : possibilité documentée d'ajouter des pages et des entrées de menu au site public (site web uniquement, MOB-01). Le guide rappelle que tout script tiers ajouté au site accède aux sessions (SEC-08). | R1 |
| PUB-11 | **Langue** : français et anglais, choisie dans l'URL (`/fr/…`, `/en/…`), mémorisée, modifiable depuis toute page en restant sur la même page. Une URL sans préfixe de langue redirige vers la même page dans la langue du compte, sinon celle du navigateur, sinon celle de l'instance. | R1 |
| PUB-12 | Titre et métadonnées de partage servis sans JavaScript pour les pages d'évènement (en R1, limite assumée : les pages publiques ne sont pas indexables sans JavaScript). | R2 |

Accessibilité (toutes les pages, `A11Y`) :

| Id | Exigence |
|---|---|
| A11Y-01 | Navigation complète au clavier, ordre de focus logique, focus toujours visible, lien d'évitement. |
| A11Y-02 | Structure sémantique : un seul `h1`, titres hiérarchisés, régions nommées, listes, vrais boutons et liens. |
| A11Y-03 | Contrastes AA dans les deux thèmes ; aucune information portée par la seule couleur (états, types, numéros de plan). |
| A11Y-04 | Formulaires : libellés visibles, aides, erreurs reliées au champ et annoncées, récapitulatif d'erreurs focalisé, pas de perte de saisie après erreur. |
| A11Y-05 | Frises, plans et glisser-déposer ont **toujours** une alternative équivalente en liste et au clavier (PROG-01, BENO-02, PLAN-05, PLAN-12, LIEU-04). |
| A11Y-06 | Changements dynamiques annoncés (régions live) : enregistrement, erreurs, passage hors ligne. |
| A11Y-07 | Cibles ≥ 24 × 24 px CSS partout (WCAG 2.5.8) ; ≥ 44 × 44 px pour les actions des vues pensées pour le téléphone (Jour J et pointage BENO-10, pointage des inscrits PROP-10, inscription publique INS-01, candidature BEN-01). Zoom 200 % et réagencement à 320 px sans perte, respect de « réduire les animations ». |
| A11Y-08 | Documents produits (PDF de badges, PNG de plans) lisibles : tailles minimales et contrastes chiffrés (BADGE-04, PLAN-10), texte réel dans les PDF. |
| A11Y-09 | **Définition de « terminé »** : 0 violation axe (règles WCAG 2.0 à 2.2, niveaux A et AA) sur chaque route, dans les deux thèmes ; les exclusions sont listées avec justification dans `frontend/e2e/a11y-exclusions.ts` ; un test clavier par parcours (ordre de tabulation, piège à focus des modales, lien d'évitement) ; une grille manuelle RGAA sur 8 pages témoins, tenue par le chantier Q1. |

### 4.13 Application mobile et hors ligne (`MOB`, `HL`)

**Définition observable** : l'application est **hors ligne** quand `navigator.onLine` est faux, ou
quand une requête n'obtient aucune réponse HTTP (erreur réseau ou délai de 8 s). Une réponse 4xx ou
5xx n'est pas un état hors ligne. **Retour en ligne** : évènement `online` du navigateur ou sonde
`GET /api/instance` réussie (émise toutes les 30 s tant que l'application est hors ligne).

| Id | Exigence | Prio |
|---|---|---|
| MOB-01 | L'application mobile et le site web offrent les **mêmes fonctions**, à deux exceptions près : le choix d'instance (MOB-02, MOB-03), propre à l'application ; les **pages propres à l'instance** (PUB-10), disponibles sur le site web uniquement — l'application affiche un lien « Site de l'instance ». Dans l'application, nom, logo et menu viennent d'INST-08, jamais de la configuration du site d'une instance. **Android est vérifié en R1** ; l'application de bureau (Tauri) est construite mais non testée en R1. | R1 |
| MOB-02 | **Choisir son instance** : au premier lancement, saisir l'**URL de base** d'une instance Conventionist ; l'application lit les informations publiques de l'instance (INST-08), vérifie la compatibilité de version et affiche nom, logo et **hôte** (affiché en permanence sur l'écran de connexion et dans le sélecteur, SEC-20). HTTPS obligatoire ; HTTP en clair accepté uniquement dans une construction de débogage, pour `localhost`, `10.0.2.2` et les adresses privées. | R1 |
| MOB-03 | **Plusieurs instances** : en enregistrer plusieurs, passer de l'une à l'autre, en retirer ; sessions et caches sont **séparés par instance** (origine exacte : schéma + hôte + port). | R1 |
| MOB-04 | **Incompatibilité** : si l'instance exige une version plus récente de l'application (ou l'inverse), un message clair le dit ; aucune requête de modification n'est tentée. | R1 |
| MOB-05 | **Fichiers** : tout export (PDF, PNG, CSV) s'enregistre ou se partage depuis l'application par la feuille de partage du système (service natif) ; dans le navigateur, c'est un téléchargement. | R1 |
| MOB-06 | Les liens des e-mails pointent toujours vers le **site web** de l'instance. | R1 |
| MOB-07 | **iOS** : application construite et vérifiée (nécessite un poste macOS ; en R1, le moteur WebKit des tests de navigateur sert d'approximation). | R2 |
| HL-01 | **Réseau d'abord** : en ligne, chaque lecture émet une requête réseau ; une réponse 200 crée ou remplace une entrée de cache (instance, compte ou `anonyme`, URL avec paramètres triés) horodatée, sous réserve de HL-07 et HL-08. | R1 |
| HL-02 | **Repli sur le cache** : hors ligne, une lecture présente en cache est rendue à l'identique ; une lecture absente affiche le composant « non disponible hors ligne » (`data-testid="offline-unavailable"`), sans exception non gérée en console. Les entrées non rafraîchies depuis plus de 7 jours sont supprimées au démarrage. | R1 |
| HL-03 | **Bandeau d'avertissement** (`role="status"`) : il apparaît en 2 s au plus après le passage hors ligne, sur toutes les pages ; il dit que l'appareil n'est pas connecté et que les informations peuvent être incomplètes ou anciennes, et affiche la date la plus ancienne des entrées de cache utilisées par la page ; il disparaît en 5 s au plus après le retour, et les lectures de la page sont réémises. | R1 |
| HL-04 | **Aucune modification hors ligne** : aucune requête autre que `GET` ne quitte l'appareil (vérifié sur le trafic) ; la couche réseau rejette l'appel (`OfflineError`) sans appeler le transport ; tout contrôle d'écriture est désactivé et relié à une explication ; une saisie en cours est conservée ; aucune écriture n'est mise en file d'attente. **Seule exception** : « Se déconnecter » reste possible hors ligne — purge locale immédiate du jeton et du cache, révocation côté serveur envoyée au prochain retour en ligne. | R1 |
| HL-05 | **Préchargement**. (a) **Tout visiteur**, connecté ou non : ouvrir la page d'un évènement met en cache son programme complet (tous les jours, pages de séance) et ses plans affichés **avec leurs images**. (b) **Compte connecté** (après connexion et à chaque retour du réseau) : liste fermée de lectures, pour chaque évènement non terminé où le compte a une inscription, une candidature, une séance ou un rôle de gestion — évènement, arbre des emplacements, séances jour par jour, plans affichés avec images ; plus mes inscriptions, mon bénévolat, mes séances. (c) **GE et RE** : planning bénévole, inscrits par séance, affectations du jour (dans la limite de HL-07). Plafond : 300 requêtes ou 30 Mo, images comprises. Fin signalée par `data-preload="done"`. | R1 |
| HL-06 | **Même comportement dans le navigateur** : le site web installé ou simplement ouvert fonctionne hors ligne de la même façon (interface et données en cache) ; mêmes tests exécutés dans Chromium et Firefox ; le rechargement d'une URL profonde hors ligne réussit. | R1 |
| HL-07 | **Confidentialité du cache** (SEC-15) : cloisonné par instance et par compte ; une réponse 401, 403, 404 ou 410 supprime l'entrée de la même URL ; après déconnexion, révocation (401), expiration connue de la session ou changement de compte, la partition du compte ne contient plus aucune entrée (inspectée par test) ; la partition `anonyme` (données publiques) est conservée. Ne sont **jamais** mis en cache : listes d'utilisateurs, journaux, exports, réponses obtenues par lien signé, et — dans un navigateur — toute réponse contenant e-mail, téléphone ou notes d'un tiers. | R1 |
| HL-08 | **Activation du cache** : dans le **navigateur**, le cache des données publiques (programme, plans) est toujours actif ; le cache des **espaces connectés** ne s'active qu'après le choix explicite « appareil personnel » à la connexion (défaut : désactivé). Dans l'**application mobile**, il est actif par défaut. | R1 |

### 4.14 Notifications par e-mail (`NOTIF`)

Uniquement des e-mails transactionnels, dans la langue du destinataire ; pour un destinataire sans
compte, la langue de la page au moment de l'envoi du formulaire. Tous les liens pointent vers le
site web de l'instance (MOB-06) et ouvrent une page exigeant une action explicite (SEC-13). Un
e-mail envoyé à une adresse dont la possession n'est pas prouvée ne contient aucun texte saisi par
un tiers et respecte les plafonds de SEC-29.

| Id | Déclencheur | Destinataire | Prio |
|---|---|---|---|
| NOTIF-01 | Vérification d'e-mail, réinitialisation, invitation de compte, changement d'e-mail (avec lien d'annulation à l'ancienne adresse) ou de mot de passe, activation ou retrait du TOTP | le compte | R1 |
| NOTIF-02 | Confirmation d'inscription (avec lien de gestion) ; confirmation de candidature (avec lien de gestion) ; renvoi de liens de gestion (INS-10) | l'inscrit / le candidat | R1 |
| NOTIF-03 | Proposition retenue, placée (avec séances), refusée | les animateurs | R1 |
| NOTIF-04 | Séance déplacée ou annulée (avec motif), si « Prévenir » est coché | inscrits, animateurs ; bénévoles dont le créneau change | R1 |
| NOTIF-05 | Candidature acceptée / refusée / remise en attente ; affectation créée, modifiée, retirée ; souhait décliné | le bénévole | R1 |
| NOTIF-06 | Nouvelle proposition, proposition retirée, nouvelle candidature, désistement, demande d'annulation, demande de bénévoles, modification d'activité à valider (résumé groupé, au plus un e-mail par heure et par évènement). Un désistement à moins de 24 h du créneau est envoyé immédiatement, hors résumé. | les gestionnaires | R1 |
| NOTIF-07 | Invitation à devenir gestionnaire, organisateur autorisé, responsable d'équipe, co-animateur ou animateur invité (à l'invité) ; ajout ou retrait effectif d'un gestionnaire (à tous les gestionnaires de l'objet) | les comptes concernés | R1 |
| NOTIF-08 | Rappel la veille (inscrits, bénévoles) | — | R2 |
| NOTIF-09 | Inscription annulée ou modifiée par un gestionnaire ou un animateur → l'inscrit. Demande d'annulation, demande de bénévoles ou demande de mise à jour d'activité traitée → l'animateur. Fiche bénévole créée à la main avec e-mail (BENO-08) → la personne. Compte désactivé ou supprimé → le compte. | selon le cas | R1 |

### 4.15 Démonstration (`DEMO`)

| Id | Exigence | Prio |
|---|---|---|
| DEMO-01 | **Jeu de données d'exemple** chargeable en une commande en environnement local, similaire aux données d'exemple de l'application historique : comptes de chaque rôle, deux lieux agencés avec plans, un évènement à venir complet (programme, propositions dans chaque état, inscriptions, bénévolat, badges, exactement un cas de chaque alerte EVT-10) et un évènement en brouillon. Dates relatives à une **date de référence** (par défaut le jour du chargement, RT-09). | R1 |
| DEMO-02 | **Instance de démonstration** (`demo.conventionist.app`) : mêmes données, **réinitialisées toutes les 24 h** par une tâche planifiée du serveur ; un bandeau le signale et indique l'heure de la prochaine réinitialisation ; les comptes de démonstration — **un par rôle hors SA** (AD, GL, GE, RE, AN, BE, PA) — sont affichés sur la page de connexion. Aucun compte SA n'est public. | R1 |
| DEMO-03 | En mode démonstration : aucun e-mail réel n'est envoyé ; un lien de confirmation n'est affiché à l'écran **qu'à la session qui a soumis le formulaire** (champ présent dans la réponse seulement en mode démonstration ; un test vérifie son absence hors de ce mode) ; la **création de comptes est fermée** et la réinitialisation de mot de passe désactivée ; les formulaires publics n'acceptent que des adresses du domaine réservé `@demo.invalid` ; les comptes de démonstration ne peuvent ni changer e-mail, mot de passe ou nom, ni activer le TOTP, ni révoquer les sessions des autres, ni supprimer le compte, ni retirer un autre compte de démonstration d'une liste de gestionnaires ; les réglages d'instance et textes légaux sont en lecture seule ; les fichiers envoyés sont limités à 2 Mo et supprimés à la réinitialisation. | R1 |
| DEMO-04 | Le mode démonstration ne s'active **que par une variable d'environnement** lue au démarrage, jamais par un réglage de l'interface ; la vérification de déploiement (SEC-30) bloque un mode démonstration associé à un transport d'e-mail réel (SEC-19). | R1 |

---

## 5. Règles transverses

- **RT-01 Dates et heures** : chaque évènement a un fuseau horaire ; toutes ses heures sont saisies
  et affichées dans ce fuseau, quel que soit celui de l'appareil. Quand le fuseau de l'appareil
  diffère, les pages le rappellent. Les instants sont stockés en UTC et échangés avec le décalage
  du fuseau de l'évènement. Une heure locale inexistante (passage à l'heure d'été) est refusée ;
  pour une heure ambiguë (heure répétée), l'interface demande de choisir l'occurrence ; les durées
  et chevauchements sont calculés en temps réel. Test sur un évènement à cheval sur un changement
  d'heure.
- **RT-02 Texte saisi** : seuls quatre champs acceptent une mise en forme limitée (paragraphes,
  gras, italique, listes, liens) : description d'évènement, description d'activité, mentions
  légales, politique de confidentialité ; **tous les autres champs sont du texte brut** (SEC-08).
  Les noms sont refusés s'ils contiennent un caractère de contrôle, un saut de ligne, un caractère
  de direction Unicode ou une URL (SEC-29).
- **RT-03 Suppressions** : jamais de suppression en cascade silencieuse ; soit l'objet est libre et
  la confirmation le nomme, soit le refus liste ce qui bloque (dans la limite de ce que le
  demandeur peut lire, SEC-21).
- **RT-04 Concurrence** : si deux personnes modifient le même objet, la seconde est prévenue que
  l'objet a changé et doit recharger (verrou optimiste : chaque modification transmet la `version`
  lue ; une version périmée est refusée avec la version courante) ; rien n'est écrasé
  silencieusement.
- **RT-05 Retours** : toute action aboutie est confirmée (notification), toute erreur explique quoi
  faire ; états de chargement et états vides explicites sur chaque écran.
- **RT-06 Listes** : recherche, tri, filtres et page courante vivent dans l'URL ; les listes
  affichent le nombre total de résultats.
- **RT-07 Données personnelles** : chaque formulaire public indique à quoi servent les données et
  renvoie à la politique de confidentialité ; aucune donnée de contact n'est visible au-delà de ce
  que prévoient la matrice 3.2 et la classification de `docs/SECURITY.md` (annexe B).
- **RT-08 Limites** : longueurs maximales sur tous les champs, taille maximale des fichiers,
  pagination obligatoire des listes (30 par page par défaut, 100 au plus), plafonds par envoi
  (10 suggestions, 50 souhaits) et plafonds cumulés (5 propositions actives par compte et par
  évènement, 50 souhaits actifs par candidature, 20 activités par compte, 5 demandes de bénévoles
  ouvertes par séance, 10 co-animateurs par activité, 20 gestionnaires par objet). Toutes les
  valeurs sont dans le tableau unique de `docs/SECURITY.md`, annexe A.
- **RT-09 Horloge** : le chargement des données d'exemple accepte une date de référence
  (`--reference-date`). En environnement de test, l'heure du serveur est une horloge fixée et les
  tests de navigateur fixent l'horloge du client ; aucune règle métier ne lit l'heure système
  directement.

---

## 6. Décisions

### 6.1 Décisions prises (v2, maintenues ou modifiées en v3)

| Id | Décision | Raison | v3 |
|---|---|---|---|
| DEC-01 | `ROLE_ADMIN` donne seulement le droit de **créer** lieux et évènements ; la gestion est toujours contextuelle (GL, GE). | Cloisonnement strict entre associations d'une même instance. | **Maintenue.** Pour le cas mono-association, une étape « co-gestionnaires » est ajoutée aux assistants de création (LIEU-02, EVT-02). Pas de réglage « administrateurs ajoutés d'office ». |
| DEC-02 | Un **créneau** porte au plus une activité ; les propositions sont un objet séparé avec des suggestions. Il n'y a plus de propositions concurrentes « sur » un créneau. | Correspond à « les gestionnaires placent les activités dans le planning ». | Précisée par DEC-11. |
| DEC-03 | Proposer une activité **exige un compte** ; s'inscrire à une séance et candidater comme bénévole restent possibles sans compte, avec **confirmation par e-mail**. Plus de création silencieuse de compte. | Supprime l'usurpation par simple saisie d'un e-mail et les comptes fantômes. | Complétée par DEC-13 (invitations) et PROP-04 (saisie conservée). |
| DEC-04 | La **jauge est bloquante** ; la liste d'attente du public est en R2. | Demande explicite « limite maximum de personnes ». | Complétée par DEC-27. |
| DEC-05 | Une **plage proposée** par un bénévole reste une proposition jusqu'à décision d'un gestionnaire. | Même logique que pour les animateurs ; garde la maîtrise du planning. | Maintenue (BENO-17 en R2). |
| DEC-06 | L'animateur ne voit jamais les coordonnées de ses inscrits ; il demande des bénévoles mais ne les affecte pas. | Minimisation des données, cloisonnement. | **Modifiée** : l'animateur gère désormais les inscriptions de ses séances — ajout sur place, annulation, pointage, ouverture / fermeture (PROP-10), selon un réglage d'évènement (oui par défaut). Son pointage des bénévoles est marqué « déclaré par l'animateur ». |
| DEC-07 | Les **URL ne sont plus traduites** : préfixe de langue (`/fr/…`, `/en/…`) puis chemins identiques. | Simplifie l'ajout de pages par les instances ; la parité historique est abandonnée. | Complétée : URL sans préfixe redirigée (PUB-11). |
| DEC-08 | Les **PDF de badges** sont produits par le serveur ; l'**export PNG** des plans est produit par le navigateur. | Rendu d'impression fiable et testable côté serveur ; le plan est déjà dessiné côté client. | Précisée : PDF dessinés par une bibliothèque PHP pure, sans HTML ; PNG dessiné sur un canevas 2D, repli à 150 ppp (PLAN-10). |
| DEC-09 | Base de données **PostgreSQL** uniquement. | Verrous fiables pour la jauge, un seul moteur à tester ; image Docker fournie. | Maintenue ; l'hébergement mutualisé sans PostgreSQL n'est pas pris en charge (INST-09). |
| DEC-10 | Chevauchement de créneaux **hiérarchique** (PROG-R2), bloquant dans un évènement ; entre deux évènements simultanés sur un même lieu, simple avertissement. | Activités sur salle ou étage entier. | **Modifiée** : le blocage hiérarchique dépend de l'option « occupe tout l'emplacement » du créneau (cochée par défaut) ; l'avertissement entre évènements ne donne aucun détail. |

### 6.2 Nouvelles décisions (v3)

| Id | Décision | Raison |
|---|---|---|
| DEC-11 | La **séance est une entité propre**, distincte du créneau (PROG-R5). | Une séance annulée doit rester visible avec ses inscriptions alors que son créneau redevient libre ; une séance déplacée garde ses inscrits. |
| DEC-12 | La **publication du programme** est séparée de celle de l'évènement (EVT-14). | Les appels à animateurs et bénévoles précèdent le programme de plusieurs mois. |
| DEC-13 | Tout ajout de co-gestionnaire, organisateur autorisé, responsable, co-animateur ou animateur invité passe par une **invitation acceptée** ; aucun rattachement à un compte sans preuve (ROL-04, SEC-22). | Supprime l'oracle d'existence de compte, l'ajout sans consentement et les comptes fantômes. |
| DEC-14 | **Lieu d'un tiers** : un GL autorise par invitation des comptes à créer des évènements sur son lieu (LIEU-11) ; le GE n'a qu'une lecture bornée du lieu ; changement de lieu et duplication suivent la même règle (ROL-03). | Une association accueillie par un lieu tiers doit pouvoir créer son évènement sans gérer le lieu. |
| DEC-15 | La séance porte une **copie figée** des champs publics de l'activité ; toute modification ultérieure est validée par un GE (PROP-14). | Le contenu public ne doit pas changer après modération. |
| DEC-16 | **TOTP** obligatoire pour les SA, proposé à tous, dès R1 ; ré-authentification pour les actions sensibles (CPT-10, SEC-24, SEC-26). | Un seul mot de passe volé ne doit pas donner toute l'instance. |
| DEC-17 | **Démonstration** : aucun compte SA public, création de comptes fermée, mode activé seulement par variable d'environnement, liens de confirmation visibles de la seule session émettrice (DEMO-02 à DEMO-04). | Empêche le vandalisme et la prise de comptes sur l'instance de démonstration. |
| DEC-18 | **Mobile** : mêmes fonctions sauf pages propres à l'instance et choix d'instance ; Android vérifié en R1, iOS en R2, bureau construit mais non testé en R1 ; plusieurs instances restent en R1 (MOB-01, MOB-03, MOB-07). | iOS n'est ni constructible ni testable sans poste macOS ; l'existant gère déjà plusieurs instances. |
| DEC-19 | **Cache hors ligne** : données publiques toujours en cache ; espaces connectés en cache par choix « appareil personnel » dans le navigateur, par défaut dans l'application (HL-08) ; déconnexion possible hors ligne (HL-04). | Protège les données de tiers sur un poste partagé sans priver le visiteur du programme hors ligne. |
| DEC-20 | **API** : réponses JSON-LD (Hydra), instants stockés en UTC et échangés avec le décalage du fuseau de l'évènement, pas de `PATCH`, une opération = une audience (`docs/ARCHITECTURE.md` §3.2). | Pagination avec total, heures non ambiguës, contrat décrit statiquement. |
| DEC-21 | **Déploiement** : origine unique par défaut (site et API), variante séparée limitée au même domaine enregistrable (`docs/ARCHITECTURE.md` §3.6, SEC-27). | Cookie de session sûr, en-têtes de sécurité maîtrisés. |
| DEC-22 | **Purge RGPD** : anonymisation manuelle en R1, automatique 24 mois après la fin de l'évènement (EVT-13) ; règles complètes de suppression de compte (CPT-06). | Ne pas conserver indéfiniment les coordonnées. |
| DEC-23 | **Reportés en R2** : liste d'attente bénévole (BENO-13), annuler / rétablir et changement de forme (PLAN-16), légende « en dessous » (PLAN-17), échange de séances (PROG-13), glisser / redimensionner (PROG-14), suivi d'impression (BADGE-07), format A7 (BADGE-09), génération en lot (BENO-15), signalement de chevauchement (INS-05), alertes complémentaires (EVT-18), confort (EVT-16, EVT-17, BENO-16, PROP-15, PLAN-15). | Réduire R1 à ce que la demande exige. |
| DEC-24 | **Accessibilité** : cibles ≥ 24 px partout, ≥ 44 px sur les vues pensées pour le téléphone (A11Y-07) ; « terminé » défini par A11Y-09. | 44 px partout est inatteignable avec Carbon sans surcharger le design system ; 24 px est le critère AA. |
| DEC-25 | **Types d'activité** : liste fixe traduite en R1, modifiable par le SA en R2 (INST-10). | Aucun écran de gestion n'est demandé en R1. |
| DEC-26 | Les **postes bénévoles sont « internes » par défaut** ; seuls les postes « proposés au public » figurent dans le formulaire public (BENO-R4). | Ne pas exposer le dispositif (sécurité, caisse) ni ses trous. |
| DEC-27 | **Anti-blocage de la jauge** : retenue de 15 minutes, part des places non confirmées plafonnée, plafonds par personne, outils de nettoyage, option « compte exigé » (INS-11, INS-12, EVT-05). | Sans paiement ni CAPTCHA, le blocage ne peut pas être rendu impossible ; il est rendu coûteux et réparable. |
| DEC-28 | Le rôle **RE reste en R1**, avec un périmètre resserré (BENO-01, BENO-09). | Arbitrage : ne pas repousser ; le resserrement évite l'aspiration des coordonnées. |

### 6.3 Points à confirmer par le product owner

Arbitrages pris par défaut pendant l'intégration des relectures ; chacun peut être revu sans
remettre en cause le modèle.

1. **DEC-01** : l'administrateur ne gère que ce dont il est gestionnaire (écart avec « l'admin gère
   les évènements et leur contenu ») ; l'étape « co-gestionnaires » suffit-elle ?
2. **DEC-05** : le bénévole « propose » une plage au lieu de « créer » un créneau.
3. **DEC-06** : l'animateur gère les inscriptions de ses séances mais n'affecte pas de bénévoles.
4. **DEC-10 / PROG-R2** : option « occupe tout l'emplacement » cochée par défaut.
5. **DEC-14** : parcours « organisateurs autorisés » pour un évènement sur le lieu d'un tiers.
6. **DEC-26** : postes « internes » par défaut (le relecteur métier proposait « visibles par
   défaut » ; la version la plus stricte a été retenue).
7. **DEC-27** : retenue des places ramenée de 30 à **15 minutes** ; le blocage de jauge reste
   possible pour un attaquant déterminé.
8. **HL-07 / HL-08** : dans le navigateur, même sur un « appareil personnel », les réponses
   contenant les coordonnées de tiers ne sont pas mises en cache ; les gestionnaires qui en ont
   besoin hors ligne utilisent l'application mobile ou les feuilles imprimables.
9. **EVT-13** : anonymisation automatique à 24 mois (délai et principe).
10. **Valeurs de l'annexe A « Limites »** de `docs/SECURITY.md` (durées de session, tailles, débits).
11. **Portée du SA** : sur une instance partagée entre associations, le SA lit tout (limite assumée,
    `docs/SECURITY.md` §1).
12. **PUB-12** : pages publiques non indexables sans JavaScript en R1.
13. **DEMO-03** : formulaires publics de la démonstration limités aux adresses `@demo.invalid`.
14. **SvelteAdmin** : publier ou figer la branche Svelte 5 (décision du propriétaire du dépôt
    SvelteAdmin, `docs/ARCHITECTURE.md` §4.1).
