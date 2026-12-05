<?php

namespace App\Services\Notifications;

use App\Enums\AccountRole;
use App\Models\User;

readonly class NotificationRecipient
{
    public function __construct(
        public User $user,
        public AccountRole $role,
    ) {}
}
