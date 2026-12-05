<?php

namespace App\Filament\Donor\Pages;

use App\Filament\Notifications\NotificationFeed;
use App\Models\NotificationAudience;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * R6.1: every notice in the donor's inbox, read or not, newest first. The bell lists the ten latest and links here.
 * The donor sees what the bell does and no more (their own donor notices and security notices for every role, of an
 * active type), may mark them read, and may delete them. Delete hides a notice here, in the bell and in the app, and
 * keeps the receipt: the quiet period counts it (R6.3).
 */
class Notifications extends NotificationFeed
{
    protected static ?string $title = 'All notifications';

    protected static function dismissesReceipts(): bool
    {
        return true;
    }

    protected static function audienceQuery(User $user): Builder
    {
        return NotificationAudience::query()->forDonorInbox($user);
    }
}
