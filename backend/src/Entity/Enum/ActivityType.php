<?php

declare(strict_types=1);

namespace App\Entity\Enum;

enum ActivityType: string
{
    case RolePlayingGame = 'role_playing_game';
    case BoardGame = 'board_game';
    case Concert = 'concert';
    case Talk = 'talk';
    case Workshop = 'workshop';
    case Other = 'other';
}
