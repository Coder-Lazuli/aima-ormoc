<?php

namespace App\Filament\Resources\Users\Accounts;

use App\Models\Profile;
use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Model;

/**
 * An action on a person's account. The Users pages (formerly Persons) show profiles (a person may have no
 * account), but these actions (reset link, contacts, access, role) act on the account, so
 * they are given the person's user as their record and are not offered to a person who
 * has none.
 */
class AccountAction extends Action
{
    public function getRecord(bool $withDefault = true): Model|array|null
    {
        $record = parent::getRecord($withDefault);

        return $record instanceof Profile ? $record->user : $record;
    }

    protected function resolveIsHiddenInGroup(): bool
    {
        // A profile with no account has nothing for an account action to act on.
        $record = parent::getRecord();

        if ($record instanceof Profile && $record->user === null) {
            return true;
        }

        return parent::resolveIsHiddenInGroup();
    }
}
