<?php

namespace App\Enums;

enum ContactAvailability: string
{
    case Available = 'AVAILABLE';
    case VerifiedElsewhere = 'VERIFIED_ELSEWHERE';
    case UnverifiedConflict = 'UNVERIFIED_CONFLICT';
}
