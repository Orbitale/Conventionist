<?php

declare(strict_types=1);

namespace App\Security\Voter\Proposal;

use App\Entity\SessionCancellationRequest;
use App\Entity\User;
use App\Security\Voter\ObjectVoter;
use App\State\Event\EventAccess;

/**
 * `CANCELLATION_REQUEST_DECIDE` (PROP-13) : gestionnaire de l'évènement ; super-administrateur.
 * Sur un évènement archivé, plus aucune écriture (EVT-11).
 *
 * @extends ObjectVoter<SessionCancellationRequest>
 */
final class CancellationRequestVoter extends ObjectVoter
{
    public const string DECIDE = 'CANCELLATION_REQUEST_DECIDE';

    public function __construct(private readonly EventAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::DECIDE];
    }

    protected function subjectClass(): string
    {
        return SessionCancellationRequest::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        return null !== $user && $this->access->allowsWrite($subject->session->event) && $this->access->isManager($subject->session->event, $user);
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return $this->access->allowsWrite($subject->session->event);
    }
}
