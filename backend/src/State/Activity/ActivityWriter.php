<?php

declare(strict_types=1);

namespace App\State\Activity;

use App\ApiResource\Activity\ActivityInput;
use App\ApiResource\Activity\UpdateActivityInput;
use App\Domain\Activity\ActivityLimits;
use App\Entity\Activity;
use App\Entity\ActivityHost;
use App\Entity\User;
use App\Security\Http\ApiProblemException;
use App\State\Event\Api;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

/**
 * Création et modification des champs d'une activité (PROP-02). La création sert aussi à
 * `submitProposal`, qui crée l'activité dans le même envoi (PROP-04). Dans une transaction.
 */
final readonly class ActivityWriter
{
    public function __construct(
        private EntityManagerInterface $em,
        private ActivityReader $activities,
        private Locks $locks,
        private ClockInterface $clock,
        #[Autowire(service: 'html_sanitizer.sanitizer.app.rich_text_sanitizer')]
        private HtmlSanitizerInterface $sanitizer,
    ) {
    }

    /**
     * @throws ApiProblemException 409 `activity_limit` au-delà de 20 activités
     */
    public function create(User $author, ActivityInput $input): Activity
    {
        $this->locks->key('activities:'.$author->getId()->toRfc4122());
        if (!ActivityLimits::canCreate(\count($this->activities->activitiesOf($author)))) {
            throw ApiProblemException::conflict('activity_limit', '20 activités au plus par compte.', ['limit' => ActivityLimits::ACTIVITIES_PER_ACCOUNT]);
        }
        $now = $this->clock->now();
        $activity = new Activity(Api::name($input->name), $input->type, $now);
        $this->fill($activity, $input);
        $this->em->persist($activity);
        $this->em->persist(new ActivityHost($activity, $author, $now));
        $this->em->flush();

        return $activity;
    }

    public function fill(Activity $activity, ActivityInput|UpdateActivityInput $input): void
    {
        $activity->name = Api::name($input->name);
        $activity->type = $input->type;
        $activity->description = $this->richText($input->description);
        $activity->usualDurationMinutes = $input->usualDurationMinutes;
        $activity->minParticipants = $input->minParticipants;
        $activity->maxParticipants = $input->maxParticipants;
        $activity->audience = self::text($input->audience);
        $activity->requiredEquipment = self::text($input->requiredEquipment);
        $activity->specialNeeds = self::text($input->specialNeeds);
    }

    public static function text(?string $value): ?string
    {
        return null === $value || '' === trim($value) ? null : trim($value);
    }

    private function richText(?string $html): ?string
    {
        return null === $html ? null : self::text($this->sanitizer->sanitize($html));
    }
}
