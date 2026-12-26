# Gestion des bénévoles

> **Archive.** Ce document décrit une version de Conventionist dont le code a été supprimé du dépôt
> (dernier état : commit `bef2e56`). Il ne décrit pas l'application actuelle : voir
> `docs/FUNCTIONAL-SPECS.md`, `docs/ARCHITECTURE.md` et `docs/API-CONTRACT.md`.

Ce document a trois parties :

- **A.** l'inventaire des fonctionnalités de gestion de bénévoles relevées sur
  [Volunteo](https://volunteo.com/fr/features) et [Vorg](https://vorg.fr/) (lu le 2026-12-16) ;
- **B.** la liste des fonctionnalités retenues pour un salon du jeu, avec leur statut dans
  Conventionist ;
- **C.** la spécification fonctionnelle et technique implémentée. Les commandes elles-mêmes sont
  décrites dans `docs/COMMANDS.md` §12.

Principe directeur : **rien de l'existant ne change**. Les lieux, étages, salles, stands, créneaux
d'activités (`time_slots`), programmations et inscriptions du public fonctionnent exactement comme
avant ; les tables et commandes existantes ne sont pas modifiées. La gestion des bénévoles est un
module **ajouté**, rattaché à l'évènement, qui **réutilise** les lieux (un poste peut se tenir sur un
stand) et les créneaux d'activités (un créneau bénévole peut servir à animer un créneau d'activité).
Le seul changement sur une table existante est une colonne ajoutée à `events`, désactivée par défaut.

---

## A. Inventaire des deux produits

| Thème | Volunteo | Vorg |
|---|---|---|
| Recrutement | lien public + QR code + formulaire personnalisé ; candidatures triées par équipe souhaitée et disponibilités ; import/export CSV/Excel ; saisie par l'organisateur | formulaire en ligne, PDF ou saisie par l'organisation ; formulaires personnalisés ; suivi des inscriptions en temps réel ; plusieurs comptes gestionnaires |
| Profil bénévole | coordonnées, compétences (permis, langues, secourisme), équipes souhaitées, disponibilités | coordonnées, disponibilités, préférences, compétences (langues, diplômes, permis) |
| Organisation | équipes → postes, responsables d'équipe sans accès au reste de l'évènement, sous-équipes par site ou par jour, taux de remplissage par équipe | postes / missions (accueil, buvette, animation…), équipes par phase (montage, exploitation, démontage) |
| Créneaux | besoin en bénévoles heure par heure par poste ; montage / exploitation / démontage | planification visuelle des créneaux, rotations et pauses, planification sur une saison |
| Affectation | manuelle par les responsables, refus si hors disponibilités, aucun chevauchement possible | manuelle, « sans chevauchement ni doublon », prise en compte des souhaits, équilibrage de la charge (annoncé) |
| Libre-service | le bénévole choisit ses créneaux, remplaçants et liste d'attente, premier remplaçant promu et prévenu automatiquement, confirmation par un responsable | le bénévole met à jour ses disponibilités et voit ses missions, sa fiche de mission et sa localisation |
| Espace bénévole | prochain créneau, horaires, documents, avantages, agenda sur téléphone | missions, planning, consignes de sécurité, cartographie |
| Communication | e-mails à une équipe, un poste, aux non-affectés ou à tous, modèles réutilisables | fiche de mission par e-mail, rappel automatique la veille, récapitulatif, communication ciblée |
| Présence | pointage arrivée / départ (scan de badge ou page du poste), heures effectuées vs prévues, présents / absents en direct | fiche de présence, suivi des missions par les référents en temps réel |
| Badges et avantages | badges avec photo et QR code, repas / boissons / t-shirts décomptés au scan | dotations, repas sur place ou à emporter, tour de cou |
| Documents | publipostage (convocations, attestations, feuilles de route) | documents réglementaires, planning, fiche de présence |
| Groupes partenaires | lien d'inscription et responsables propres à une association partenaire | — |
| Éditions | nouvelle édition reprenant équipes, postes et horaires décalés | réutilisation du paramétrage d'une édition à l'autre |
| Tableaux de bord et exports | remplissage par équipe / poste, tout écran exportable en CSV/Excel | tableau de bord personnalisable, exports et rapports |
| Divers | RGPD, hébergement en France, accessibilité RGAA | billetterie / cashless, multi-sites, cartographie |

Spécificités « salon » relevées : permanences de 2 à 3 h sur de nombreux points, badges imprimés la
veille, document avec plan et consignes de sécurité par bénévole (Volunteo, page « salon »). Aucun
des deux sites ne cite les salons du jeu.

## B. Fonctionnalités pour un salon du jeu

Missions typiques d'un salon du jeu : accueil / billetterie, vestiaire, ludothèque (prêt de jeux),
animation de tables (démonstration, initiation, tournoi, jeu de rôle), espace enfants, buvette,
sécurité, montage et démontage, tombola. L'animation de tables est le lien direct avec l'existant :
une table de jeu est un **stand** (`booth`), une partie programmée est un **créneau d'activité**
(`time_slot`) avec sa programmation acceptée ; un créneau bénévole peut donc être rattaché à ce stand
et à ce créneau.

Légende : ✅ implémenté, ⏳ prévu plus tard (non implémenté).

| # | Fonctionnalité | Statut |
|---|---|---|
| V-01 | Ouvrir ou fermer les inscriptions bénévoles par évènement (`allow_volunteer_registration`, fermé par défaut) | ✅ |
| V-02 | Équipes par évènement (nom, description, couleur), avec des **responsables d'équipe** (comptes utilisateurs) qui gèrent leur équipe sans gérer l'évènement | ✅ |
| V-03 | Postes / missions par équipe (nom, consignes, compétences souhaitées), localisés en option sur un **stand** du lieu de l'évènement | ✅ |
| V-04 | Créneaux bénévoles par poste : début, fin, besoin (minimum) et capacité (maximum), ouvert ou non au libre-service ; en dehors des dates de l'évènement autorisé (montage, démontage) | ✅ |
| V-05 | Rattacher un créneau bénévole à un **créneau d'activité** existant (animer une partie programmée) | ✅ |
| V-06 | Candidature publique depuis la page de l'évènement : nom, e-mail (visiteur anonyme : même règles que les autres formulaires publics), téléphone, compétences, équipes souhaitées, disponibilités, message | ✅ |
| V-07 | Saisie d'un bénévole par l'organisateur (sans compte nécessaire) ; rattachement automatique au compte portant la même adresse e-mail | ✅ |
| V-08 | Statut de candidature : en attente, acceptée, refusée, désistée | ✅ |
| V-09 | Affectation manuelle par l'organisateur ou le responsable d'équipe, avec contrôles : bénévole accepté, pas de chevauchement, capacité, disponibilités (contrôle forçable) | ✅ |
| V-10 | Libre-service : le bénévole accepté s'inscrit sur les créneaux ouverts, liste d'attente quand le créneau est complet, désistement | ✅ |
| V-11 | Promotion automatique du premier de la liste d'attente quand une place se libère | ✅ |
| V-12 | Pointage arrivée / départ, absence, heures effectuées comparées aux heures prévues | ✅ |
| V-13 | Tableau de bord du bénévolat : remplissage par équipe, poste et créneau (manque / complet), bénévoles acceptés sans affectation, candidatures en attente | ✅ |
| V-14 | Planning chronologique des créneaux bénévoles (une ligne par poste) | ✅ |
| V-15 | Espace « Mon bénévolat » : statut, créneaux, créneaux ouverts, désistement | ✅ |
| V-16 | Export CSV des bénévoles et des affectations | ✅ |
| V-17 | Recherche et filtres de la liste des bénévoles (statut, équipe souhaitée, texte) | ✅ |
| V-18 | E-mails ciblés (équipe, poste, non affectés, tous) et modèles | ⏳ |
| V-19 | Rappel automatique la veille, notification de promotion depuis la liste d'attente | ⏳ |
| V-20 | Badges imprimables avec QR code, pointage par scan | ⏳ |
| V-21 | Avantages et dotations (repas, boissons, t-shirt) décomptés par jour de présence | ⏳ |
| V-22 | Documents par bénévole (convocation, attestation, plan, consignes) | ⏳ |
| V-23 | Groupes partenaires (association avec son lien d'inscription et ses responsables) | ⏳ |
| V-24 | Duplication vers une nouvelle édition (équipes, postes, créneaux décalés) | ⏳ |
| V-25 | Import CSV/Excel de bénévoles | ⏳ |
| V-26 | Affectation automatique / équilibrage de la charge, échange de créneaux | ⏳ |

---

## C. Spécification

### C.1 Modèle de données (migration `database/migrations/0004-volunteers.sql`)

Conventions de `0001-init.sql` (UUID TEXT, datetimes `YYYY-MM-DD HH:MM:SS`, booléens 0/1, JSON en
TEXT). Les relations sans `ON DELETE` empêchent la suppression d'un parent qui a des enfants, comme
ailleurs.

```sql
ALTER TABLE events ADD COLUMN allow_volunteer_registration INTEGER NOT NULL DEFAULT 0;

CREATE TABLE volunteer_teams (
    id          TEXT NOT NULL PRIMARY KEY,
    event_id    TEXT NOT NULL REFERENCES events (id),
    name        TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    color       TEXT          DEFAULT NULL,      -- `#rrggbb` ou NULL
    created_at  TEXT NOT NULL,
    updated_at  TEXT NOT NULL
);
CREATE INDEX volunteer_teams_event_id ON volunteer_teams (event_id);

CREATE TABLE volunteer_team_leads (
    team_id TEXT NOT NULL REFERENCES volunteer_teams (id) ON DELETE CASCADE,
    user_id TEXT NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    PRIMARY KEY (team_id, user_id)
);
CREATE INDEX volunteer_team_leads_user_id ON volunteer_team_leads (user_id);

CREATE TABLE volunteer_posts (
    id              TEXT NOT NULL PRIMARY KEY,
    team_id         TEXT NOT NULL REFERENCES volunteer_teams (id),
    name            TEXT NOT NULL,
    instructions    TEXT NOT NULL DEFAULT '',
    required_skills TEXT NOT NULL DEFAULT '[]',  -- tableau JSON de chaînes
    booth_id        TEXT          DEFAULT NULL REFERENCES booths (id),
    created_at      TEXT NOT NULL,
    updated_at      TEXT NOT NULL
);
CREATE INDEX volunteer_posts_team_id ON volunteer_posts (team_id);
CREATE INDEX volunteer_posts_booth_id ON volunteer_posts (booth_id);

CREATE TABLE volunteer_shifts (
    id              TEXT    NOT NULL PRIMARY KEY,
    post_id         TEXT    NOT NULL REFERENCES volunteer_posts (id),
    time_slot_id    TEXT             DEFAULT NULL REFERENCES time_slots (id),
    starts_at       TEXT    NOT NULL,
    ends_at         TEXT    NOT NULL,
    min_volunteers  INTEGER NOT NULL DEFAULT 1,
    max_volunteers  INTEGER          DEFAULT NULL, -- NULL = min_volunteers
    is_open         INTEGER NOT NULL DEFAULT 1,    -- libre-service autorisé
    created_at      TEXT    NOT NULL,
    updated_at      TEXT    NOT NULL
);
CREATE INDEX volunteer_shifts_post_id ON volunteer_shifts (post_id);
CREATE INDEX volunteer_shifts_time_slot_id ON volunteer_shifts (time_slot_id);

CREATE TABLE volunteers (
    id         TEXT NOT NULL PRIMARY KEY,
    event_id   TEXT NOT NULL REFERENCES events (id),
    user_id    TEXT          DEFAULT NULL REFERENCES users (id),
    name       TEXT NOT NULL,
    email      TEXT          DEFAULT NULL,
    phone      TEXT          DEFAULT NULL,
    skills     TEXT NOT NULL DEFAULT '[]',        -- tableau JSON de chaînes
    message    TEXT NOT NULL DEFAULT '',          -- écrit par le bénévole
    notes      TEXT NOT NULL DEFAULT '',          -- notes internes de l'organisation
    status     TEXT NOT NULL DEFAULT 'pending'
        CHECK (status IN ('pending', 'accepted', 'rejected', 'withdrawn')),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX volunteers_event_id ON volunteers (event_id);
CREATE UNIQUE INDEX volunteers_event_user_unique ON volunteers (event_id, user_id); -- NULLs distincts

CREATE TABLE volunteer_team_preferences (
    volunteer_id TEXT NOT NULL REFERENCES volunteers (id) ON DELETE CASCADE,
    team_id      TEXT NOT NULL REFERENCES volunteer_teams (id) ON DELETE CASCADE,
    PRIMARY KEY (volunteer_id, team_id)
);

CREATE TABLE volunteer_availabilities (
    id           TEXT NOT NULL PRIMARY KEY,
    volunteer_id TEXT NOT NULL REFERENCES volunteers (id) ON DELETE CASCADE,
    starts_at    TEXT NOT NULL,
    ends_at      TEXT NOT NULL
);
CREATE INDEX volunteer_availabilities_volunteer_id ON volunteer_availabilities (volunteer_id);

CREATE TABLE volunteer_assignments (
    id             TEXT NOT NULL PRIMARY KEY,
    shift_id       TEXT NOT NULL REFERENCES volunteer_shifts (id),
    volunteer_id   TEXT NOT NULL REFERENCES volunteers (id) ON DELETE CASCADE,
    status         TEXT NOT NULL DEFAULT 'confirmed'
        CHECK (status IN ('confirmed', 'waitlisted')),
    checked_in_at  TEXT          DEFAULT NULL,
    checked_out_at TEXT          DEFAULT NULL,
    no_show        INTEGER NOT NULL DEFAULT 0,
    created_at     TEXT NOT NULL,
    updated_at     TEXT NOT NULL
);
CREATE UNIQUE INDEX volunteer_assignments_unique ON volunteer_assignments (shift_id, volunteer_id);
CREATE INDEX volunteer_assignments_volunteer_id ON volunteer_assignments (volunteer_id);
```

`EventPayload` gagne `allow_volunteer_registration` (booléen, **défaut `false`** quand il est omis,
BR-051) et `Event` l'expose. `delete_event` bloque aussi sur `volunteer_team` et `volunteer`
(`blocking` dans cet ordre après `time_slot`). `delete_booth` bloque aussi sur `volunteer_post` et
`delete_time_slot` sur `volunteer_shift`. Les fixtures de démo (`demo.json`) gagnent un jeu de
bénévolat sur l'évènement « TDC » (équipes Accueil, Ludothèque, Animation, Buvette, Montage ; postes
dont un sur un stand ; créneaux dont un rattaché à un créneau d'activité ; quelques bénévoles dans
chaque statut, des affectations, une liste d'attente et un pointage).

### C.2 Droits

Nouvelles permissions dans `permissions.ts` / `permissions.rs` et dans la matrice partagée
`tests/contract/permissions.json` :

| Permission | Sujet (`creator_ids`) | Règle |
|---|---|---|
| `volunteering.manage` | créateurs de l'évènement | admin ou créateur : réglages, équipes (et leurs responsables), candidatures, suppression d'équipes |
| `volunteer_team.manage` | créateurs de l'évènement **+ responsables de l'équipe** | admin, créateur ou responsable : postes, créneaux, affectations, pointage de cette équipe |
| `volunteer.view` | créateurs de l'évènement + responsables de **toutes** les équipes de l'évènement | admin, créateur, ou responsable d'une équipe de l'évènement : voir la liste des bénévoles (pour affecter) |

Le bénévole agit sur **sa** candidature (`volunteers.user_id = utilisateur courant`) sans
permission particulière. Dans les cibles locales (tauri, demo), l'utilisateur courant est
l'administrateur local : tout est permis, comme pour le reste de l'application ; le changement
d'utilisateur (prévu dans Tauri) fonctionne avec les mêmes règles que le web.

### C.3 Règles métier (`BR-V-xx`)

- **BR-V-01** Créneau : `starts_at < ends_at` (mêmes violations que BR-006). Pas de contrainte par
  rapport aux dates de l'évènement (montage la veille, démontage le lendemain).
- **BR-V-02** `min_volunteers` entier ≥ 0 ; `max_volunteers` `null` ou entier ≥ `min_volunteers`
  (`validators.max_below_min` sur `max_volunteers`) ; capacité effective = `max_volunteers ??
  min_volunteers`. Une capacité de 0 n'accepte personne.
- **BR-V-03** `booth_id` d'un poste : stand du lieu de l'évènement (`validators.booth_not_in_venue`).
  `time_slot_id` d'un créneau : créneau d'activité du même évènement (`validators.time_slot_not_in_event`).
- **BR-V-04** Couleur : `null` ou `#rrggbb` (`validators.color_invalid`). Compétences et équipes
  souhaitées : chaînes sans espaces de début et de fin, vides retirées, doublons retirés (comparaison insensible à la
  casse pour les compétences, première écriture conservée), ≤ 255 caractères chacune
  (`validators.too_long`), au plus 50 éléments ; les équipes doivent appartenir à l'évènement
  (`validators.not_found` sur `team_ids`).
- **BR-V-05** Disponibilités : liste de `{ starts_at, ends_at }`, chacune avec `starts_at < ends_at`
  (violation `validators.availability_invalid` sur `availabilities`) ; liste vide = disponible tout
  le temps.
- **BR-V-06** Une seule candidature par compte et par évènement (index unique) : candidater une
  deuxième fois → `conflict` `errors.volunteer_already_registered`.
- **BR-V-07** Candidature publique (`register_volunteer`) : évènement publié **et**
  `allow_volunteer_registration` (sinon `conflict` `event.error.cannot_register_volunteer`).
  Identité : mêmes règles que `register_attendee` (COMMANDS §7, « qui agit ») — utilisateur du
  contexte sinon e-mail du visiteur (création de compte sans mot de passe, `email_requires_login`
  pour un compte existant). `name` requis, `email` du bénévole = e-mail du compte. Statut `pending`.
- **BR-V-08** Saisie par l'organisateur (`create_volunteer`) : `name` requis, `email` optionnel (règles
  strictes BR-055) ; si l'e-mail correspond (sans casse) à un compte **qui n'a pas déjà une
  candidature sur cet évènement**, `user_id` = ce compte. Statut au choix (défaut `accepted`).
- **BR-V-09** Affectation par l'organisateur ou le responsable (`assign_volunteer`), contrôles dans
  l'ordre, chacun en `conflict` :
  1. bénévole du même évènement que le créneau → sinon `errors.volunteer_wrong_event` ;
  2. déjà affecté ou en attente sur ce créneau → `errors.volunteer_already_assigned` ;
  3. statut `accepted` → sinon `errors.volunteer_not_accepted` ;
  4. aucun chevauchement avec une autre affectation **confirmée** du bénévole
     (`a.starts_at < b.ends_at AND a.ends_at > b.starts_at`) → `errors.volunteer_overlap` ;
  5. capacité : nombre d'affectations confirmées < capacité → sinon `errors.volunteer_shift_full` ;
  6. disponibilités déclarées : le créneau doit être entièrement contenu dans **une**
     disponibilité → sinon `errors.volunteer_unavailable`, **sauf** si `force: true`.
  Résultat : affectation `confirmed`.
- **BR-V-10** Libre-service (`sign_up_volunteer_shift`) : la candidature de l'utilisateur courant sur
  l'évènement du créneau doit exister (`not_found` sinon) et être acceptée
  (`errors.volunteer_not_accepted`) ; le créneau doit être ouvert (`is_open`, sinon
  `errors.volunteer_shift_closed`) ; puis règles 2, 4 et 6 de BR-V-09 (jamais forcées). Créneau
  complet → affectation `waitlisted` (pas d'erreur).
- **BR-V-11** Désistement (`withdraw_volunteer_shift`, par le bénévole) ou retrait
  (`unassign_volunteer`, par l'organisateur) : l'affectation est supprimée ; si elle était
  `confirmed`, la **première** affectation `waitlisted` du créneau (ordre `created_at`, puis `id`)
  dont le bénévole n'a pas de chevauchement confirmé est promue `confirmed`. Une affectation déjà
  pointée (`checked_in_at` non nul) ne peut pas être retirée par le bénévole
  (`errors.volunteer_already_checked_in`).
- **BR-V-12** Pointage (`check_in_volunteer`, `check_out_volunteer`, `mark_volunteer_no_show`) :
  uniquement sur une affectation `confirmed` (sinon `conflict` `errors.volunteer_not_confirmed`).
  Arrivée : `checked_in_at` = maintenant, `no_show` = 0. Départ : exige une arrivée
  (`errors.volunteer_not_checked_in`), `checked_out_at` = maintenant (ou l'heure donnée en
  paramètre optionnel `at`, ≥ arrivée). Absence : efface arrivée et départ, `no_show` = 1.
  `reset_volunteer_attendance` remet les trois à zéro.
- **BR-V-13** Changer le statut d'une candidature en `rejected` ou `withdrawn` supprime ses
  affectations **non pointées** et applique la promotion BR-V-11 à chaque créneau libéré. Un
  bénévole peut se désister de sa candidature (`withdraw_volunteer_application`) : même effet.
- **BR-V-14** Heures : prévues = somme des durées des créneaux confirmés ; effectuées = somme de
  `checked_out_at − checked_in_at` des affectations pointées des deux côtés. En minutes entières.
- **BR-V-15** Remplissage d'un créneau : `confirmed_count`, `waitlisted_count`, `capacity`, `status` =
  `understaffed` si `confirmed < min_volunteers`, `full` si `confirmed ≥ capacity`, sinon `ok`.
  Poste et équipe : sommes des créneaux (`needed` = Σ min, `capacity` = Σ capacité,
  `confirmed` = Σ confirmés) et nombre de créneaux en manque.
- **BR-V-16** Suppressions : équipe avec postes → `conflict` `errors.delete_has_dependents`
  (`blocking: [{kind: 'volunteer_post'}]`) ; poste avec créneaux → `volunteer_shift` ; créneau avec
  affectations → `volunteer_assignment` ; un bénévole se supprime avec ses affectations,
  disponibilités et préférences (cascade), sauf s'il a une affectation pointée
  (`blocking: [{kind: 'volunteer_assignment'}]`).

### C.4 Interface

- **Back-office** (SvelteAdmin) : cruds « Équipes bénévoles », « Postes », « Créneaux bénévoles »,
  « Bénévoles » filtrables par évènement ; case « Ouvrir les inscriptions bénévoles » dans le
  formulaire d'évènement ; page **Bénévolat** d'un évènement (`/{locale}/admin/volunteering/{eventId}`)
  avec onglets : tableau de bord (V-13), planning chronologique (V-14, même composant de
  calendrier que le calendrier des activités, une ligne par poste), affectation et pointage par
  créneau, candidatures, exports CSV (V-16).
- **Site public** : bouton « Devenir bénévole » sur la page de l'évènement quand les inscriptions
  sont ouvertes ; formulaire de candidature (`/fr/benevolat/{slug}`, `/en/volunteering/{slug}`) ;
  espace « Mon bénévolat » (`/fr/benevolat/{slug}/mon-espace`, `/en/volunteering/{slug}/me`).
- Traductions dans `translations/{fr,en}.json` uniquement.
