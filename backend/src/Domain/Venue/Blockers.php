<?php

declare(strict_types=1);

namespace App\Domain\Venue;

use App\Security\Http\ApiProblemException;

/**
 * Ce qui bloque une suppression, une dépublication ou un déplacement (RT-03). SEC-21 : seuls les
 * objets que le demandeur a le droit de lire sont nommés ; les autres sont **comptés**
 * (`hiddenCount`). Même forme que le refus de suppression d'un compte :
 * `{ blockers: [{ code, objectType, objectId, label }], hiddenCount }`.
 */
final class Blockers
{
    /** Au-delà, les objets lisibles sont comptés eux aussi : la liste reste bornée. */
    public const int MAX_LISTED = 50;

    /** @var list<array{code: string, objectType: string, objectId: string|null, label: string}> */
    private array $items = [];
    private int $hidden = 0;

    public function add(string $code, string $objectType, ?string $objectId, string $label): void
    {
        if (\count($this->items) >= self::MAX_LISTED) {
            ++$this->hidden;

            return;
        }
        $this->items[] = ['code' => $code, 'objectType' => $objectType, 'objectId' => $objectId, 'label' => $label];
    }

    public function hide(int $count = 1): void
    {
        $this->hidden += $count;
    }

    public function isEmpty(): bool
    {
        return [] === $this->items && 0 === $this->hidden;
    }

    /**
     * @param array<string, mixed> $extra
     */
    public function conflict(string $code, string $detail, array $extra = []): ApiProblemException
    {
        return ApiProblemException::conflict($code, $detail, ['blockers' => $this->items, 'hiddenCount' => $this->hidden] + $extra);
    }
}
