<?php

declare(strict_types=1);

namespace App\Domain\Badge;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Uid\Uuid;

/**
 * Personne à qui faire un badge, avec l'objet qui l'identifie : sa candidature, son compte, ou
 * l'activité de l'organisation pour un animateur en texte libre. Exactement un des trois.
 */
#[Exclude]
final readonly class BadgePerson
{
    private function __construct(
        public string $key,
        public string $name,
        public ?string $secondaryLine,
        public ?Uuid $volunteerId = null,
        public ?Uuid $userId = null,
        public ?Uuid $activityId = null,
    ) {
    }

    public static function volunteer(Uuid $id, string $name, ?string $secondaryLine): self
    {
        return new self(self::key('volunteer', $id->toRfc4122()), $name, $secondaryLine, volunteerId: $id);
    }

    public static function account(Uuid $id, string $name, ?string $secondaryLine): self
    {
        return new self(self::key('user', $id->toRfc4122()), $name, $secondaryLine, userId: $id);
    }

    public static function activity(Uuid $id, string $name, ?string $secondaryLine): self
    {
        return new self(self::key('activity', $id->toRfc4122()), $name, $secondaryLine, activityId: $id);
    }

    public static function key(string $kind, string $id): string
    {
        return $kind.':'.$id;
    }
}
