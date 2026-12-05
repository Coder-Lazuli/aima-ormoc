<?php

namespace App\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * R1.8 — a signed-in person chooses a new password from their account settings (the donor API's side of it; the web
 * page lets Filament save the field and records the change through RecordPasswordChangedAction).
 *
 * The caller has already checked the current password and the system's password rule. Every other signed-in app
 * session ends, as the web's other sessions do when the password changes, so a lost phone cannot outlive the change;
 * the session the change was made from stays.
 */
class ChangePasswordAction
{
    public function __construct(private readonly RecordPasswordChangedAction $record) {}

    /**
     * @param  int|null  $keepTokenId  the access token of the session making the change, which stays signed in
     */
    public function handle(User $user, string $newPassword, ?int $keepTokenId = null): void
    {
        DB::transaction(function () use ($user, $newPassword, $keepTokenId): void {
            // The model hashes it.
            $user->forceFill(['password' => $newPassword])->save();

            $user->endAppSessions($keepTokenId);
        });

        $this->record->handle($user, RecordPasswordChangedAction::VOLUNTARY);
    }
}
