<?php

declare(strict_types=1);

namespace App\State\Schedule;

use App\ApiResource\Schedule\MyScheduleItem;
use App\Entity\Event;
use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * **Point d'extension de « Mon programme »** (`listMySchedule`, PUB-08). Chaque domaine apporte les
 * éléments du compte : C3a les séances animées (`hosting`), C4 les inscriptions (`registration`)
 * et les créneaux bénévoles (`volunteering`). Toute classe qui implémente cette interface est
 * enregistrée automatiquement ; le provider réunit, trie par début puis pagine.
 *
 * Règles communes (SEC-03, SEC-25) : uniquement les objets **du compte** ; aucun nom de tiers ;
 * instants dans le fuseau de l'évènement (`$instant->setTimezone(new \DateTimeZone($event->timezone))`) ;
 * `id` = identifiant de l'objet propre (inscription, séance animée, affectation).
 */
#[AutoconfigureTag('app.my_schedule_contributor')]
interface MyScheduleContributor
{
    /**
     * @param Event|null $event restreint à cet évènement (`?eventId=`), sinon tous
     *
     * @return iterable<MyScheduleItem>
     */
    public function items(User $user, ?Event $event): iterable;
}
