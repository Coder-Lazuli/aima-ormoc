<?php

namespace App\Livewire;

use App\Filament\Concerns\SavesWebPushSubscription;
use App\Models\User;
use App\Services\Push\PushPanel;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Blade;
use Livewire\Attributes\Locked;
use Livewire\Component;
use LogicException;

/**
 * R6.1 (B176, B178): the banner on a panel (the donor's, the facility's, the app administrator's) that asks, once per sign-in,
 * whether to be told of new notifications on this browser. It is offered only where a push can work (the server has its keys), this
 * browser is not already on in this panel, and the person is not at a screen that gates the panel. The close button is "Not now": it
 * is remembered for this sign-in to this panel only, so the next sign-in asks again. Whether the browser can be pushed to at all, and
 * its own permission question, are the page script's: the question is asked only when the person presses Turn on.
 */
class PushPrompt extends Component
{
    use SavesWebPushSubscription;

    /** The session key a "Not now" is kept under, with the panel's id; a sign-out forgets it (`ForgetWebPushOnSignOut`). */
    public const ANSWERED = 'push_prompt_answered';

    /** The panel the banner is on, set by the page that shows it. */
    #[Locked]
    public string $panel = '';

    public bool $offered = false;

    public function mount(string $panel): void
    {
        $this->panel = $panel;
        $user = $this->signedInUser();

        $this->offered = $user instanceof User
            && self::serverCanPushToBrowsers()
            && $user->termsconditions_consented
            && ! $user->require_pw_change
            && ! session()->get(self::answeredKey($this->webPushPanel()), false)
            && ! $this->hasWebPush();
    }

    /**
     * The banner for a panel's page hook: only for someone signed in to that panel, and not on the page that has the same choice in
     * full (`$settingsRoute`).
     */
    public static function hook(PushPanel $panel, string $settingsRoute): string
    {
        if (! Filament::getPanel($panel->value)->auth()->check() || request()->routeIs($settingsRoute)) {
            return '';
        }

        return Blade::render('@livewire($component, ["panel" => $panel])', ['component' => self::class, 'panel' => $panel->value]);
    }

    public static function answeredKey(PushPanel $panel): string
    {
        return self::ANSWERED.'.'.$panel->value;
    }

    public function dismiss(): void
    {
        session()->put(self::answeredKey($this->webPushPanel()), true);

        $this->offered = false;
    }

    public function render(): View
    {
        return view('livewire.push-prompt');
    }

    protected function webPushPanel(): PushPanel
    {
        return PushPanel::from($this->panel);
    }

    protected function webPushUser(): User
    {
        $user = $this->signedInUser();

        if (! $user instanceof User) {
            throw new LogicException('The push prompt needs a signed-in person.');
        }

        return $user;
    }

    private function signedInUser(): ?User
    {
        $user = Filament::getPanel($this->webPushPanel()->value)->auth()->user();

        return $user instanceof User ? $user : null;
    }
}
