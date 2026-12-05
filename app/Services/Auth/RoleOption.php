<?php

namespace App\Services\Auth;

use App\Enums\RoleContext;
use App\Models\BsfVerified;

readonly class RoleOption
{
    public function __construct(
        public RoleContext $context,
        public string $accountId,
        public string $label,
        public string $permissionFingerprint,
        public ?BsfVerified $tenant = null,
    ) {}
}
