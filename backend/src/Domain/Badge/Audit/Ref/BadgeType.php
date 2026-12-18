<?php

declare(strict_types=1);

namespace App\Domain\Badge\Audit\Ref;

use App\Domain\Event\Audit\Ref\Ref;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Référence d'un type de badge pour le journal d'audit (voir `App\Domain\Event\Audit\Ref\Ref`).
 */
#[Exclude]
final readonly class BadgeType extends Ref
{
}
