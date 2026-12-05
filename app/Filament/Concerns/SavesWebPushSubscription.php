<?php

namespace App\Filament\Concerns;

use App\Actions\RegisterWebPushSubscriptionAction;
use App\Models\User;
use App\Services\Push\PushPanel;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

/**
 * R6.1 (B176, B178): what a Livewire component needs to take a browser's push subscription from the page's script, for the panel it
 * is on. The donor's Notifications settings page, the staff Account Settings page and the sign-in banner all use it, so the rule that
 * accepts a subscription is one.
 */
trait SavesWebPushSubscription
{
    /** Whether push is on for this browser, in this panel, as the server holds it. */
    public bool $webPushOn = false;

    abstract protected function webPushUser(): User;

    abstract protected function webPushPanel(): PushPanel;

    /**
     * The browser gave its push subscription. The server accepts only a push service's own address (the action
     * checks), and the person's other browsers and panels are not touched.
     *
     * @param  array<string, mixed>  $subscription
     */
    public function saveWebPush(array $subscription): void
    {
        try {
            app(RegisterWebPushSubscriptionAction::class)->register($this->webPushUser(), $this->webPushDeviceId(), $subscription, $this->webPushPanel());
        } catch (ValidationException $exception) {
            $this->webPushOn = false;

            Notification::make()
                ->danger()
                ->title('Push notifications were not turned on')
                ->body(collect($exception->errors())->flatten()->first())
                ->send();

            return;
        }

        $this->webPushOn = true;

        Notification::make()->success()->title('Push notifications are on for this browser')->send();
    }

    /**
     * Push is turned off for this browser, in this panel only.
     *
     * @return bool whether another panel of the person still uses this browser, so the browser keeps its own subscription
     */
    public function removeWebPush(): bool
    {
        $stillUsed = app(RegisterWebPushSubscriptionAction::class)->forget($this->webPushUser(), $this->webPushDeviceId(), $this->webPushPanel());

        $this->webPushOn = false;

        Notification::make()->success()->title('Push notifications are off for this browser')->send();

        return $stillUsed;
    }

    /** The browser, as the panel knows it: the one-year cookie set at sign-in (the trusted device's id). */
    protected function webPushDeviceId(): string
    {
        return (string) request()->cookie('device_id', '');
    }

    protected function hasWebPush(): bool
    {
        return app(RegisterWebPushSubscriptionAction::class)->has($this->webPushUser(), $this->webPushDeviceId(), $this->webPushPanel());
    }

    /** Whether the server has the keys to send a browser push; without them no button or banner is offered. */
    public static function serverCanPushToBrowsers(): bool
    {
        return filled(config('push.web.public_key')) && filled(config('push.web.private_key'));
    }
}
