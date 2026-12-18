<?php

declare(strict_types=1);

namespace App\Domain\Activity;

use App\Entity\Activity;
use App\Entity\ActivityUpdateRequest;
use App\Entity\Enum\ActivityType;
use App\Entity\Session;

/**
 * Champs publics d'une activité, figés dans chaque séance au placement (PROG-R6, PROP-14) : nom,
 * description, type, public visé. Les autres champs de l'activité ne sont jamais publiés.
 */
final readonly class PublicContent
{
    public function __construct(public string $name, public ActivityType $type, public ?string $description, public ?string $audience)
    {
    }

    public static function ofActivity(Activity $activity): self
    {
        return new self($activity->name, $activity->type, $activity->description, $activity->audience);
    }

    public static function ofSession(Session $session): self
    {
        return new self($session->title, $session->activityType, $session->description, $session->audience);
    }

    /**
     * Contenu proposé par une demande de nature `content` ; nul pour un ajout d'animateur.
     */
    public static function ofRequest(ActivityUpdateRequest $request): ?self
    {
        return null === $request->name || null === $request->activityType ? null : new self($request->name, $request->activityType, $request->description, $request->audience);
    }

    public function equals(self $other): bool
    {
        return $this->name === $other->name && $this->type === $other->type && $this->description === $other->description && $this->audience === $other->audience;
    }

    public function applyTo(Session $session): void
    {
        $session->title = $this->name;
        $session->activityType = $this->type;
        $session->description = $this->description;
        $session->audience = $this->audience;
    }
}
