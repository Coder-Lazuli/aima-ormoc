<?php

namespace App\Enums;

enum NotificationCategory: string
{
    case Security = 'SECURITY';
    case Operational = 'OPERATIONAL';
}
