<?php

namespace App\Actions;

use App\Enums\RoleContext;
use App\Models\User;
use App\Services\Auth\RoleAccountResolver;
use App\Services\Auth\RoleSessionManager;
use Filament\Facades\Filament;
use Illuminate\Auth\AuthManager;
use Illuminate\Validation\ValidationException;

class SwitchRoleAction
{
    public function __construct(
        private readonly RoleAccountResolver $roles,
        private readonly RoleSessionManager $sessions,
        private readonly AuthManager $auth,
    ) {}

    /**
     * @throws ValidationException
     */
    public function handle(User $user, RoleContext $target): string
    {
        $option = $this->roles->optionFor($user, $target);

        if ($option === null || $option->context->panelId() === null || $option->context->guard() === null) {
            throw ValidationException::withMessages([
                'role' => 'The selected role is no longer available.',
            ]);
        }

        $targetGuard = $option->context->guard();
        $currentGuard = Filament::getCurrentOrDefaultPanel()->getAuthGuard();

        if ($targetGuard !== $currentGuard) {
            $this->auth->guard($targetGuard)->login($user);
            $this->auth->guard($currentGuard)->logout();
        }

        $this->sessions->activate($option);

        return Filament::getPanel($option->context->panelId())->getUrl($option->tenant);
    }
}
