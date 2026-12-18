<?php

declare(strict_types=1);

namespace App\Domain\Venue\Audit\Ref;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class VenueAuthorizedOrganizer extends Ref
{
}
