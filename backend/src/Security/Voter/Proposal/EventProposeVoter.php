<?php

declare(strict_types=1);

namespace App\Security\Voter\Proposal;

use App\Domain\Event\EventLifecycle;
use App\Entity\Activity;
use App\Entity\Event;
use App\Entity\User;
use App\Security\Voter\ObjectVoter;
use App\State\Activity\ActivityReader;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Uid\Uuid;

/**
 * `EVENT_PROPOSE` (PROP-04, SEC-25) : tout compte vérifié, sur un évènement **publié** — sinon 404,
 * même pour ses gestionnaires. L'ouverture des propositions et les plafonds sont des 409 du
 * processor.
 *
 * SEC-02, SEC-07 : l'activité désignée dans le corps (`activityId`) est autorisée ici, **avant**
 * toute validation : celle d'autrui, ou une activité de l'organisation, « n'existe pas » (404).
 *
 * @extends ObjectVoter<Event>
 */
final class EventProposeVoter extends ObjectVoter
{
    public const string PROPOSE = 'EVENT_PROPOSE';

    public function __construct(
        private readonly ActivityReader $activities,
        private readonly EntityManagerInterface $em,
        private readonly RequestStack $requests,
    ) {
    }

    protected function attributes(): array
    {
        return [self::PROPOSE];
    }

    protected function subjectClass(): string
    {
        return Event::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        return null !== $user && EventLifecycle::isPublic($subject->status) && $this->ownsProposedActivity($user);
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return false;
    }

    private function ownsProposedActivity(User $user): bool
    {
        $request = $this->requests->getMainRequest();
        if (null === $request || $request->isMethodSafe()) {
            return true;
        }
        $body = json_decode($request->getContent(), true);
        $activityId = \is_array($body) ? ($body['activityId'] ?? null) : null;
        if (!\is_string($activityId) || !Uuid::isValid($activityId)) {
            // Absent ou mal formé : laissé à la validation.
            return true;
        }
        $activity = $this->em->find(Activity::class, Uuid::fromString($activityId));

        return null !== $activity && null === $activity->organizerEvent && $this->activities->isHost($activity, $user);
    }
}
