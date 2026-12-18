<?php

declare(strict_types=1);

namespace App\Domain\Event;

use App\Entity\Enum\EventStatus;

/**
 * États d'un évènement (FS §4.5) : `brouillon` → `publié` ⇄ `brouillon` ; `archivé`, réversible.
 * « Terminé » se déduit de la date de fin : un évènement terminé reste public, ouvertures closes.
 * Le programme se publie séparément (EVT-14) : une séance n'est publique que si l'évènement **et**
 * le programme sont publiés (SEC-25).
 */
final class EventLifecycle
{
    public const string UPCOMING = 'upcoming';
    public const string DRAFT = 'draft';
    public const string PAST = 'past';
    public const string ARCHIVED = 'archived';

    public static function isFinished(\DateTimeImmutable $endsAt, \DateTimeImmutable $now): bool
    {
        return $now >= $endsAt;
    }

    public static function isPublic(EventStatus $status): bool
    {
        return EventStatus::Published === $status;
    }

    public static function isSchedulePublic(EventStatus $status, bool $schedulePublished): bool
    {
        return self::isPublic($status) && $schedulePublished;
    }

    /** Lecture seule pour ses gestionnaires (EVT-11). */
    public static function isReadOnly(EventStatus $status): bool
    {
        return EventStatus::Archived === $status;
    }

    public static function canPublish(EventStatus $status): bool
    {
        return EventStatus::Draft === $status;
    }

    public static function canUnpublish(EventStatus $status): bool
    {
        return EventStatus::Published === $status;
    }

    public static function canArchive(EventStatus $status): bool
    {
        return EventStatus::Archived !== $status;
    }

    public static function canUnarchive(EventStatus $status): bool
    {
        return EventStatus::Archived === $status;
    }

    /** Suppression : brouillon seulement (EVT-11) ; les dépendances sont vérifiées à part. */
    public static function canDelete(EventStatus $status): bool
    {
        return EventStatus::Draft === $status;
    }

    /**
     * Un évènement désarchivé revient en brouillon : il n'est jamais republié sans action explicite.
     */
    public static function afterUnarchive(): EventStatus
    {
        return EventStatus::Draft;
    }

    /**
     * Rubrique de « Mes évènements » (EVT-01) : à venir, brouillons, passés, archivés.
     *
     * @return self::UPCOMING|self::DRAFT|self::PAST|self::ARCHIVED
     */
    public static function scope(EventStatus $status, \DateTimeImmutable $endsAt, \DateTimeImmutable $now): string
    {
        return match ($status) {
            EventStatus::Archived => self::ARCHIVED,
            EventStatus::Draft => self::DRAFT,
            EventStatus::Published => self::isFinished($endsAt, $now) ? self::PAST : self::UPCOMING,
        };
    }

    /**
     * Ouverture effective d'un appel (propositions, candidatures) : réglage actif, date limite non
     * dépassée, évènement non terminé (EVT-05).
     */
    public static function isOpenUntil(bool $setting, ?\DateTimeImmutable $deadline, \DateTimeImmutable $endsAt, \DateTimeImmutable $now): bool
    {
        return $setting && !self::isFinished($endsAt, $now) && (null === $deadline || $now <= $deadline);
    }

    /**
     * Ouverture effective des inscriptions : réglage actif, date d'ouverture atteinte, évènement
     * non terminé (EVT-05).
     */
    public static function isOpenFrom(bool $setting, ?\DateTimeImmutable $opensAt, \DateTimeImmutable $endsAt, \DateTimeImmutable $now): bool
    {
        return $setting && !self::isFinished($endsAt, $now) && (null === $opensAt || $now >= $opensAt);
    }
}
