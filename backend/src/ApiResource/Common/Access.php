<?php

declare(strict_types=1);

namespace App\ApiResource\Common;

/**
 * Règles d'accès des opérations (SEC-01, SEC-02) : une constante par attribut de voter.
 *
 * Convention (docs/API-CONTRACT.md §2) : le sujet passé au voter est l'**identifiant** de la
 * variable d'URI `{id}` (chaîne UUID). Le voter charge l'objet réel et remonte lui-même la chaîne
 * de propriété ; il accepte aussi l'entité déjà chargée, pour les appels faits depuis un provider
 * ou un processor. `SUBJECTS` donne l'entité désignée par `{id}` pour chaque attribut.
 *
 * Fichier généré avec le contrat : toute nouvelle règle s'ajoute ici et dans docs/API-CONTRACT.md.
 */
final class Access
{
    /**
     * Règle par défaut de chaque ressource : refus. Elle ne sert qu'à l'opération technique
     * « non exposée » qu'API Platform ajoute aux ressources sans lecture unitaire (toujours 404) ;
     * toute opération réelle déclare sa propre règle.
     */
    public const string DENY = 'false';

    /** Tout le monde, sans session (`PUBLIC_ACCESS`). Les conditions d'état (évènement publié, programme publié, séance visible : SEC-25) sont vérifiées par le provider, qui répond 404. */
    public const string PUBLIC = "is_granted('PUBLIC_ACCESS')";

    /** Tout compte connecté à l'e-mail vérifié (`ROLE_USER`). La collection est filtrée à la source sur le compte (SEC-03). */
    public const string USER = "is_granted('ROLE_USER')";

    /** Fichier public (SEC-10 : logo d'instance, couverture d'un évènement publié, fond d'un plan publié affiché par un évènement publié) : tout le monde ; sinon les habilités de l'objet qui le référence. */
    public const string FILE_READ = "is_granted('FILE_READ', request.attributes.get('id'))";

    /** AD, SA (LIEU-02). */
    public const string VENUE_CREATE = "is_granted('VENUE_CREATE')";

    /** GL du lieu, SA. */
    public const string VENUE_MANAGE = "is_granted('VENUE_MANAGE', request.attributes.get('id'))";

    /** Compte à la fois GL du lieu et AD ; SA (LIEU-08). */
    public const string VENUE_DUPLICATE = "is_granted('VENUE_DUPLICATE', request.attributes.get('id'))";

    /** GL, organisateur autorisé du lieu, GE d'un évènement du lieu, SA — lecture bornée (SEC-21). */
    public const string VENUE_READ = "is_granted('VENUE_READ', request.attributes.get('id'))";

    /** GL du lieu, SA ; ancienneté et dernier gestionnaire (ROL-04) vérifiés par le processor. */
    public const string VENUE_MANAGER_REMOVE = "is_granted('VENUE_MANAGER_REMOVE', request.attributes.get('id')) and is_granted('RECENT_AUTH')";

    /** GL du lieu, SA. */
    public const string VENUE_ORGANIZER_REMOVE = "is_granted('VENUE_ORGANIZER_REMOVE', request.attributes.get('id'))";

    /** GL du lieu de l'emplacement, SA. */
    public const string LOCATION_MANAGE = "is_granted('LOCATION_MANAGE', request.attributes.get('id'))";

    /** GL du lieu du plan, SA. */
    public const string MAP_MANAGE = "is_granted('MAP_MANAGE', request.attributes.get('id'))";

    /** GL du lieu, SA ; si le plan est publié : organisateur autorisé et GE d'un évènement du lieu (SEC-21). */
    public const string MAP_READ = "is_granted('MAP_READ', request.attributes.get('id'))";

    /** GL du lieu du plan, SA. */
    public const string MAP_ELEMENT_MANAGE = "is_granted('MAP_ELEMENT_MANAGE', request.attributes.get('id'))";

    /** AD, SA. Le lieu cible est vérifié par le processor : l'auteur doit en être GL ou organisateur autorisé, ou SA ; sinon 404 (ROL-03, SEC-07). */
    public const string EVENT_CREATE = "is_granted('EVENT_CREATE')";

    /** GE de l'évènement, SA — écriture ; refusée sur un évènement archivé (lecture seule, EVT-11), sauf `unarchiveEvent`. */
    public const string EVENT_MANAGE = "is_granted('EVENT_MANAGE', request.attributes.get('id'))";

    /** GE de l'évènement, SA — lecture, y compris archivé. */
    public const string EVENT_READ = "is_granted('EVENT_READ', request.attributes.get('id'))";

    /** Compte ayant un lien avec l'évènement : GE, RE, animateur d'une séance ou auteur d'une proposition, bénévole, inscrit ; SA. */
    public const string EVENT_ACCESS = "is_granted('EVENT_ACCESS', request.attributes.get('id'))";

    /** GE de l'évènement, SA ; ancienneté et dernier gestionnaire (ROL-04) vérifiés par le processor. */
    public const string EVENT_MANAGER_REMOVE = "is_granted('EVENT_MANAGER_REMOVE', request.attributes.get('id')) and is_granted('RECENT_AUTH')";

    /** GE de l'évènement, SA ; évènement terminé (EVT-13). */
    public const string EVENT_ANONYMIZE = "is_granted('EVENT_ANONYMIZE', request.attributes.get('id')) and is_granted('RECENT_AUTH')";

    /** GE de l'évènement du créneau, SA. */
    public const string TIME_SLOT_MANAGE = "is_granted('TIME_SLOT_MANAGE', request.attributes.get('id'))";

    /** GE de l'évènement de la séance, SA. */
    public const string SESSION_MANAGE = "is_granted('SESSION_MANAGE', request.attributes.get('id'))";

    /** Animateur validé de la séance (`SessionHost`), GE de son évènement, SA. */
    public const string SESSION_HOST = "is_granted('SESSION_HOST', request.attributes.get('id'))";

    /** GE, SA ; animateur validé de la séance si le réglage « les animateurs gèrent les inscriptions » est actif (EVT-05, PROP-10). */
    public const string SESSION_ATTENDEES_MANAGE = "is_granted('SESSION_ATTENDEES_MANAGE', request.attributes.get('id'))";

    /** GE de l'évènement propriétaire de l'activité de l'organisation, SA. */
    public const string ORGANIZATION_ACTIVITY_MANAGE = "is_granted('ORGANIZATION_ACTIVITY_MANAGE', request.attributes.get('id'))";

    /** Tout compte vérifié, sur un évènement publié (sinon 404) ; l'ouverture aux propositions et les plafonds sont vérifiés par le processor (PROP-04, SEC-25). */
    public const string EVENT_PROPOSE = "is_granted('EVENT_PROPOSE', request.attributes.get('id'))";

    /** Animateur de l'activité (`ActivityHost`). */
    public const string ACTIVITY_HOST = "is_granted('ACTIVITY_HOST', request.attributes.get('id'))";

    /** Animateur de la même activité (y compris soi-même) ; le dernier animateur ne peut pas être retiré. */
    public const string ACTIVITY_HOST_REMOVE = "is_granted('ACTIVITY_HOST_REMOVE', request.attributes.get('id'))";

    /** GE de l'évènement de la demande, SA. */
    public const string ACTIVITY_UPDATE_DECIDE = "is_granted('ACTIVITY_UPDATE_DECIDE', request.attributes.get('id'))";

    /** Animateur de l'activité proposée. */
    public const string PROPOSAL_OWN = "is_granted('PROPOSAL_OWN', request.attributes.get('id'))";

    /** GE de l'évènement de la proposition, SA. */
    public const string PROPOSAL_DECIDE = "is_granted('PROPOSAL_DECIDE', request.attributes.get('id'))";

    /** GE de l'évènement de la séance, SA. */
    public const string CANCELLATION_REQUEST_DECIDE = "is_granted('CANCELLATION_REQUEST_DECIDE', request.attributes.get('id'))";

    /** Compte titulaire de l'inscription, quel que soit l'état de l'évènement (SEC-25). */
    public const string REGISTRATION_OWN = "is_granted('REGISTRATION_OWN', request.attributes.get('id'))";

    /** GE de l'évènement de la séance, SA. */
    public const string REGISTRATION_MANAGE = "is_granted('REGISTRATION_MANAGE', request.attributes.get('id'))";

    /** GE, SA ; animateur validé de la séance si le réglage EVT-05 est actif. */
    public const string ATTENDEE_MANAGE = "is_granted('ATTENDEE_MANAGE', request.attributes.get('id'))";

    /** GE de l'évènement, SA. */
    public const string REGISTRATION_BLOCK_MANAGE = "is_granted('REGISTRATION_BLOCK_MANAGE', request.attributes.get('id'))";

    /** GE de l'évènement, SA ; RE d'une équipe de l'évènement — la collection est alors restreinte à ce qu'il peut lire (son équipe pour postes, créneaux, souhaits ; bénévoles acceptés). */
    public const string EVENT_VOLUNTEERS_READ = "is_granted('EVENT_VOLUNTEERS_READ', request.attributes.get('id'))";

    /** GE de l'évènement de l'équipe, SA. */
    public const string VOLUNTEER_TEAM_MANAGE = "is_granted('VOLUNTEER_TEAM_MANAGE', request.attributes.get('id'))";

    /** GE de l'évènement de l'équipe, SA. */
    public const string TEAM_LEAD_REMOVE = "is_granted('TEAM_LEAD_REMOVE', request.attributes.get('id'))";

    /** GE, SA ; RE seulement pour un poste de son équipe (vérifié par le processor, BENO-01). */
    public const string VOLUNTEER_POST_CREATE = "is_granted('VOLUNTEER_POST_CREATE', request.attributes.get('id'))";

    /** GE, SA ; RE de l'équipe du poste (sans pouvoir en changer l'équipe). */
    public const string VOLUNTEER_POST_MANAGE = "is_granted('VOLUNTEER_POST_MANAGE', request.attributes.get('id'))";

    /** GE, SA ; RE de l'équipe du poste du créneau. */
    public const string VOLUNTEER_SHIFT_MANAGE = "is_granted('VOLUNTEER_SHIFT_MANAGE', request.attributes.get('id'))";

    /** GE de l'évènement de la candidature, SA. */
    public const string VOLUNTEER_MANAGE = "is_granted('VOLUNTEER_MANAGE', request.attributes.get('id'))";

    /** GE, SA ; RE seulement si le bénévole a, sur un poste de son équipe, un souhait, une affectation en libre-service ou une affectation pointée (BENO-09) ; consultation journalisée. */
    public const string VOLUNTEER_CONTACT_READ = "is_granted('VOLUNTEER_CONTACT_READ', request.attributes.get('id'))";

    /** GE, SA ; RE de l'équipe du poste du souhait. */
    public const string SHIFT_WISH_DECIDE = "is_granted('SHIFT_WISH_DECIDE', request.attributes.get('id'))";

    /** GE, SA ; RE de l'équipe du poste de l'affectation. */
    public const string SHIFT_ASSIGNMENT_MANAGE = "is_granted('SHIFT_ASSIGNMENT_MANAGE', request.attributes.get('id'))";

    /** Animateur validé de la séance liée au créneau, à ± 2 h du créneau (PROP-11) ; GE, RE de l'équipe, SA. */
    public const string SHIFT_ASSIGNMENT_HOST_CHECK = "is_granted('SHIFT_ASSIGNMENT_HOST_CHECK', request.attributes.get('id'))";

    /** GE de l'évènement de la séance, SA. */
    public const string VOLUNTEER_REQUEST_DECIDE = "is_granted('VOLUNTEER_REQUEST_DECIDE', request.attributes.get('id'))";

    /** Compte titulaire de la candidature, quel que soit l'état de l'évènement. */
    public const string VOLUNTEER_OWN = "is_granted('VOLUNTEER_OWN', request.attributes.get('id'))";

    /** Compte titulaire de la candidature du souhait. */
    public const string SHIFT_WISH_OWN = "is_granted('SHIFT_WISH_OWN', request.attributes.get('id'))";

    /** Compte titulaire de la candidature de l'affectation. */
    public const string SHIFT_ASSIGNMENT_OWN = "is_granted('SHIFT_ASSIGNMENT_OWN', request.attributes.get('id'))";

    /** GE de l'évènement du type de badge, SA. */
    public const string BADGE_TYPE_MANAGE = "is_granted('BADGE_TYPE_MANAGE', request.attributes.get('id'))";

    /** GE de l'évènement de l'entrée, SA. */
    public const string BADGE_ENTRY_MANAGE = "is_granted('BADGE_ENTRY_MANAGE', request.attributes.get('id'))";

    /**
     * Attributs dont l'audience est « gestionnaire » (GL, GE, SA) : seules les classes de sortie de
     * ces opérations peuvent contenir `email`, `phone` ou `internalNotes` (SEC-05, annexe B).
     */
    public const array MANAGER = [
        'VENUE_CREATE',
        'VENUE_MANAGE',
        'VENUE_DUPLICATE',
        'VENUE_MANAGER_REMOVE',
        'VENUE_ORGANIZER_REMOVE',
        'LOCATION_MANAGE',
        'MAP_MANAGE',
        'MAP_ELEMENT_MANAGE',
        'EVENT_CREATE',
        'EVENT_MANAGE',
        'EVENT_READ',
        'EVENT_MANAGER_REMOVE',
        'EVENT_ANONYMIZE',
        'TIME_SLOT_MANAGE',
        'SESSION_MANAGE',
        'ORGANIZATION_ACTIVITY_MANAGE',
        'ACTIVITY_UPDATE_DECIDE',
        'PROPOSAL_DECIDE',
        'CANCELLATION_REQUEST_DECIDE',
        'REGISTRATION_MANAGE',
        'REGISTRATION_BLOCK_MANAGE',
        'VOLUNTEER_TEAM_MANAGE',
        'TEAM_LEAD_REMOVE',
        'VOLUNTEER_MANAGE',
        'VOLUNTEER_REQUEST_DECIDE',
        'BADGE_TYPE_MANAGE',
        'BADGE_ENTRY_MANAGE',
    ];

    /**
     * Entité désignée par la variable d'URI `{id}` pour chaque attribut à sujet.
     */
    public const array SUBJECTS = [
        'FILE_READ' => 'StoredFile',
        'VENUE_MANAGE' => 'Venue',
        'VENUE_DUPLICATE' => 'Venue',
        'VENUE_READ' => 'Venue',
        'VENUE_MANAGER_REMOVE' => 'VenueManager',
        'VENUE_ORGANIZER_REMOVE' => 'VenueAuthorizedOrganizer',
        'LOCATION_MANAGE' => 'Location',
        'MAP_MANAGE' => 'VenueMap',
        'MAP_READ' => 'VenueMap',
        'MAP_ELEMENT_MANAGE' => 'MapElement',
        'EVENT_MANAGE' => 'Event',
        'EVENT_READ' => 'Event',
        'EVENT_ACCESS' => 'Event',
        'EVENT_MANAGER_REMOVE' => 'EventManager',
        'EVENT_ANONYMIZE' => 'Event',
        'TIME_SLOT_MANAGE' => 'TimeSlot',
        'SESSION_MANAGE' => 'Session',
        'SESSION_HOST' => 'Session',
        'SESSION_ATTENDEES_MANAGE' => 'Session',
        'ORGANIZATION_ACTIVITY_MANAGE' => 'Activity',
        'EVENT_PROPOSE' => 'Event',
        'ACTIVITY_HOST' => 'Activity',
        'ACTIVITY_HOST_REMOVE' => 'ActivityHost',
        'ACTIVITY_UPDATE_DECIDE' => 'ActivityUpdateRequest',
        'PROPOSAL_OWN' => 'Proposal',
        'PROPOSAL_DECIDE' => 'Proposal',
        'CANCELLATION_REQUEST_DECIDE' => 'SessionCancellationRequest',
        'REGISTRATION_OWN' => 'Registration',
        'REGISTRATION_MANAGE' => 'Registration',
        'ATTENDEE_MANAGE' => 'Registration',
        'REGISTRATION_BLOCK_MANAGE' => 'RegistrationBlock',
        'EVENT_VOLUNTEERS_READ' => 'Event',
        'VOLUNTEER_TEAM_MANAGE' => 'VolunteerTeam',
        'TEAM_LEAD_REMOVE' => 'TeamLead',
        'VOLUNTEER_POST_CREATE' => 'Event',
        'VOLUNTEER_POST_MANAGE' => 'VolunteerPost',
        'VOLUNTEER_SHIFT_MANAGE' => 'VolunteerShift',
        'VOLUNTEER_MANAGE' => 'Volunteer',
        'VOLUNTEER_CONTACT_READ' => 'Volunteer',
        'SHIFT_WISH_DECIDE' => 'ShiftWish',
        'SHIFT_ASSIGNMENT_MANAGE' => 'ShiftAssignment',
        'SHIFT_ASSIGNMENT_HOST_CHECK' => 'ShiftAssignment',
        'VOLUNTEER_REQUEST_DECIDE' => 'VolunteerRequest',
        'VOLUNTEER_OWN' => 'Volunteer',
        'SHIFT_WISH_OWN' => 'ShiftWish',
        'SHIFT_ASSIGNMENT_OWN' => 'ShiftAssignment',
        'BADGE_TYPE_MANAGE' => 'BadgeType',
        'BADGE_ENTRY_MANAGE' => 'BadgeEntry',
    ];
}
