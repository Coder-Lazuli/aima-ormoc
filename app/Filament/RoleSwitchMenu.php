<?php

namespace App\Filament;

use App\Actions\SwitchRoleAction;
use App\Enums\RoleContext;
use App\Models\Profile;
use App\Models\User;
use App\Services\Auth\RoleAccountResolver;
use App\Services\Auth\RoleOption;
use App\Services\Auth\RoleSessionManager;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class RoleSwitchMenu
{
    /**
     * @param  string|\Closure|null  $profileUrl  Overrides where the person-name entry lands.
     * @return array<int|string, Action|\Closure>
     */
    public static function items(string|\Closure|null $profileUrl = null): array
    {
        return [
            Action::make('switchRole')
                ->label(fn (RoleAccountResolver $roles): string => self::currentLabel($roles))
                ->icon(Heroicon::OutlinedArrowPathRoundedSquare)
                ->modalHeading('Switch role')
                ->modalDescription('Choose the account you want to use. Available roles are checked now.')
                ->modalSubmitActionLabel('Switch')
                ->modalWidth(Width::Medium)
                ->schema([
                    Select::make('role')
                        ->label('Role')
                        ->options(fn (RoleAccountResolver $roles): array => self::options($roles))
                        ->required(),
                ])
                ->mountUsing(function (
                    Action $action,
                    RoleAccountResolver $roles,
                    RoleSessionManager $sessions,
                ): void {
                    $user = Filament::auth()->user();

                    if ($user !== null && $roles->switchableOptions($user)->isEmpty()) {
                        $panel = Filament::getCurrentOrDefaultPanel();
                        $sessions->terminate($panel->getAuthGuard(), $panel->getLoginUrl() ?? '/');
                        $action->getLivewire()?->redirect($panel->getLoginUrl() ?? '/', navigate: false);

                        throw new Halt;
                    }
                })
                ->action(function (
                    array $data,
                    Action $action,
                    SwitchRoleAction $switchRole,
                ): void {
                    $target = RoleContext::tryFrom((string) ($data['role'] ?? ''));

                    if ($target === null) {
                        throw ValidationException::withMessages([
                            'role' => 'The selected role is invalid.',
                        ]);
                    }

                    $user = Filament::auth()->user();

                    if (! $user instanceof User) {
                        throw ValidationException::withMessages([
                            'role' => 'No authenticated user is available.',
                        ]);
                    }

                    $url = $switchRole->handle($user, $target);

                    $action->redirect($url, navigate: false);
                }),

            // Filament's official profile-key customization keeps the native
            // profile URL and makes it the first item, preventing the current
            // role information from being consumed as a profile header. It is
            // named after the person and shows their picture, the same one as the
            // menu button above it.
            'profile' => fn (Action $action): Action => $action
                ->sort(-4)
                ->icon(fn (): HtmlString => self::personAvatar())
                ->label(fn (): string => self::personName())
                ->url($profileUrl ?? $action->getUrl()),
        ];
    }

    /** The signed-in person's picture, round and icon-sized, for the profile item. */
    private static function personAvatar(): HtmlString
    {
        $user = Filament::auth()->user();
        $url = $user instanceof User ? $user->getFilamentAvatarUrl() : null;

        return new HtmlString('<img src="'.e($url ?? Profile::defaultAvatarUrl()).'" alt="" class="h-full w-full rounded-full object-cover">');
    }

    /** The signed-in person's first and last name, for the profile item. */
    private static function personName(): string
    {
        $user = Filament::auth()->user();
        $profile = $user instanceof User ? $user->profile : null;

        if ($profile === null) {
            return $user instanceof User ? $user->getFilamentName() : 'Profile';
        }

        return trim($profile->first_name.' '.$profile->last_name);
    }

    /**
     * @return array<string, string>
     */
    private static function options(RoleAccountResolver $roles): array
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            return [];
        }

        return $roles->switchableOptions($user)
            ->mapWithKeys(fn (RoleOption $option): array => [$option->context->value => $option->label])
            ->all();
    }

    private static function currentLabel(RoleAccountResolver $roles): string
    {
        $user = Filament::auth()->user();
        $context = RoleContext::fromPanel(Filament::getCurrentOrDefaultPanel()->getId());

        if (! $user instanceof User || $context === null) {
            return 'Unavailable';
        }

        return $roles->optionFor($user, $context)?->label ?? 'Unavailable';
    }
}
