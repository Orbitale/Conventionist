<?php

declare(strict_types=1);

namespace App\State\Activity;

use App\Entity\Activity;
use App\Entity\Event;
use App\Entity\Proposal;
use App\Entity\Registration;
use App\Entity\Session;
use App\State\Event\Api;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Verrous de base (SEC-14) des activités, propositions et inscriptions. À prendre dans une
 * transaction ouverte, **avant** de lire ce qui sert à décider, et toujours dans cet ordre :
 * évènement → clés (adresse cliente, personne) → activité → séance. Un verrou pris relit l'entité.
 */
final readonly class Locks
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * Verrou **partagé** : les inscriptions d'un évènement avancent ensemble, mais attendent un
     * placement, un déplacement, une annulation ou un changement de réglages (`SessionPlacement`).
     */
    public function sharedEvent(Event $event): void
    {
        $this->row('SELECT id FROM event WHERE id = :id FOR SHARE', $event->id->toRfc4122());
        $this->em->refresh($event);
    }

    public function activity(Activity $activity): void
    {
        $this->row('SELECT id FROM activity WHERE id = :id FOR UPDATE', $activity->id->toRfc4122());
        $this->em->refresh($activity);
    }

    public function session(Session $session): void
    {
        $this->row('SELECT id FROM session WHERE id = :id FOR UPDATE', $session->id->toRfc4122());
        $this->em->refresh($session);
    }

    /**
     * Sérialise tout ce qui porte sur une même clé (« personne:<adresse> », « client:<empreinte> »)
     * jusqu'à la fin de la transaction, même quand aucune ligne n'existe encore.
     */
    public function key(string $key): void
    {
        $this->assertTransaction();
        $this->em->getConnection()->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', ['key' => 'conventionist:'.$key]);
    }

    /**
     * Fait avancer la version d'un objet dont seules des lignes filles ont changé (RT-04), après
     * écriture de ses propres champs. Sans effet si Doctrine l'a déjà incrémentée.
     *
     * @param int $before version lue avant la modification
     */
    public function touch(Proposal|Registration $object, int $before): void
    {
        $this->em->flush();
        if ($object->version !== $before) {
            return;
        }
        $table = $object instanceof Proposal ? 'proposal' : 'registration';
        $updated = $this->em->getConnection()->executeStatement("UPDATE $table SET version = version + 1 WHERE id = :id AND version = :version", ['id' => $object->id->toRfc4122(), 'version' => $before]);
        if (0 === $updated) {
            throw Api::stale();
        }
        $this->em->refresh($object);
    }

    private function row(string $sql, string $id): void
    {
        $this->assertTransaction();
        $this->em->getConnection()->executeQuery($sql, ['id' => $id]);
    }

    private function assertTransaction(): void
    {
        if (!$this->em->getConnection()->isTransactionActive()) {
            throw new \LogicException('Un verrou se prend dans une transaction (Api::transaction).');
        }
    }
}
