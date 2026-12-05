<?php

namespace App\Listeners;

use App\Actions\RegisterWebPushSubscriptionAction;
use App\Livewire\PushPrompt;
use App\Models\User;
use App\Services\Push\PushPanel;
use Illuminate\Auth\Events\Logout;

/**
 * R6.1 (B176, B178): a person who signs out of a panel is no longer pushed to in that browser for that panel. Only that panel's own
 * sign-out counts: signing out of a staff panel in the same browser leaves the donor's subscription as it is, and the other way round.
 */
class ForgetWebPushOnSignOut
{
    public function __construct(private readonly RegisterWebPushSubscriptionAction $subscriptions) {}

    public function handle(Logout $event): void
    {
        $panel = PushPanel::forGuard((string) $event->guard);

        if ($panel === null || ! $event->user instanceof User) {
            return;
        }

        $this->subscriptions->forget($event->user, (string) request()->cookie('device_id', ''), $panel);

        // A "Not now" on the sign-in banner holds for that sign-in only: the next sign-in asks again.
        session()->forget(PushPrompt::answeredKey($panel));
    }
}
