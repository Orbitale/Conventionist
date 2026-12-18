<?php

declare(strict_types=1);

namespace App\Domain\Event\Audit\Ref;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class Session extends Ref
{
}
