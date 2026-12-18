<?php

declare(strict_types=1);

namespace App\Security\Voter\Registration;

use App\Entity\RegistrationBlock;
use App\Entity\User;
use App\Security\Voter\ObjectVoter;
use App\State\Event\EventAccess;

/**
 * `REGISTRATION_BLOCK_MANAGE` (INS-12) : gestionnaire de l'évènement ; super-administrateur.
 * Sur un évènement archivé, plus aucune écriture (EVT-11).
 *
 * @extends ObjectVoter<RegistrationBlock>
 */
final class RegistrationBlockVoter extends ObjectVoter
{
    public const string MANAGE = 'REGISTRATION_BLOCK_MANAGE';

    public function __construct(private readonly EventAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::MANAGE];
    }

    protected function subjectClass(): string
    {
        return RegistrationBlock::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        return null !== $user && $this->access->allowsWrite($subject->event) && $this->access->isManager($subject->event, $user);
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return $this->access->allowsWrite($subject->event);
    }
}
