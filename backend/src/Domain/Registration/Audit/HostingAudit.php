<?php

declare(strict_types=1);

namespace App\Domain\Registration\Audit;

use App\Domain\Event\Audit\EventAudit;
use App\Entity\Activity;
use App\Entity\ActivityUpdateRequest;
use App\Entity\Event;
use App\Entity\Proposal;
use App\Entity\Registration;
use App\Entity\RegistrationBlock;
use App\Entity\SessionCancellationRequest;
use App\Entity\User;
use App\Security\Audit\AuditLogger;

/**
 * Journal des activités, des propositions et des inscriptions (SEC-12), rattaché à l'évènement
 * concerné (EVT-15). Codes : `activity.activity.deleted`, `activity.host.removed`,
 * `activity.update.{accepted,declined}`, `proposal.proposal.{shortlisted,declined,reopened,placed}`,
 * `proposal.cancellation.{accepted,declined}`, `registration.registration.{added,cancelled}`,
 * `registration.registrant.cancelled`, `registration.block.{added,removed}`,
 * `event.registrations.exported`.
 */
final readonly class HostingAudit
{
    public function __construct(private AuditLogger $audit)
    {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function log(string $action, Activity|ActivityUpdateRequest|Event|Proposal|Registration|RegistrationBlock|SessionCancellationRequest $object, array $data = [], ?Event $scope = null, ?User $actor = null): void
    {
        $subject = match (true) {
            $object instanceof Activity => new Ref\Activity($object->id),
            $object instanceof ActivityUpdateRequest => new Ref\ActivityUpdateRequest($object->id),
            $object instanceof Event => EventAudit::scope($object),
            $object instanceof Proposal => new Ref\Proposal($object->id),
            $object instanceof Registration => new Ref\Registration($object->id),
            $object instanceof RegistrationBlock => new Ref\RegistrationBlock($object->id),
            $object instanceof SessionCancellationRequest => new Ref\SessionCancellationRequest($object->id),
        };
        $this->audit->log($action, $subject, $data, null === $scope ? null : EventAudit::scope($scope), $actor);
    }
}
