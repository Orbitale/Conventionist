<?php

declare(strict_types=1);

namespace App\Entity\Enum;

enum ActivityUpdateKind: string
{
    case Content = 'content';
    case HostAdded = 'host_added';
}
