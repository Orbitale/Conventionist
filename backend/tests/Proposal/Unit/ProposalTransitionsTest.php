<?php

declare(strict_types=1);

namespace App\Tests\Proposal\Unit;

use App\Domain\Proposal\ProposalTransitions;
use App\Entity\Enum\ProposalStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProposalTransitionsTest extends TestCase
{
    /**
     * @return iterable<string, array{ProposalStatus, list<string>}>
     */
    public static function provideStates(): iterable
    {
        yield 'envoyée' => [ProposalStatus::Submitted, ['update', 'withdraw', 'shortlist', 'decline']];
        yield 'retenue' => [ProposalStatus::Shortlisted, ['withdraw', 'decline', 'place']];
        yield 'placée' => [ProposalStatus::Placed, ['place']];
        yield 'refusée' => [ProposalStatus::Declined, ['reopen']];
        yield 'retirée' => [ProposalStatus::Withdrawn, []];
    }

    /**
     * @param list<string> $allowed
     */
    #[DataProvider('provideStates')]
    public function testOnlyTheDocumentedActionsArePossible(ProposalStatus $status, array $allowed): void
    {
        $actions = array_keys(array_filter([
            'update' => ProposalTransitions::canUpdate($status),
            'withdraw' => ProposalTransitions::canWithdraw($status),
            'shortlist' => ProposalTransitions::canShortlist($status),
            'decline' => ProposalTransitions::canDecline($status),
            'reopen' => ProposalTransitions::canReopen($status),
            'place' => ProposalTransitions::canPlace($status),
        ]));

        self::assertSame($allowed, $actions);
    }

    public function testAPlacedProposalGoesBackToShortlistedWhenItsLastSessionIsCancelled(): void
    {
        self::assertSame(ProposalStatus::Placed, ProposalTransitions::afterCancellation(ProposalStatus::Placed, 1));
        self::assertSame(ProposalStatus::Shortlisted, ProposalTransitions::afterCancellation(ProposalStatus::Placed, 0));
        self::assertSame(ProposalStatus::Declined, ProposalTransitions::afterCancellation(ProposalStatus::Declined, 0));
    }
}
