<?php

declare(strict_types=1);

namespace App\Domain\Registration\Audit\Ref;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class SessionCancellationRequest extends Ref
{
}
