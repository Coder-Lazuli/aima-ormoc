<?php

namespace App\Filament\Forms;

use Filament\Forms\Components\ViewField;
use Illuminate\Contracts\Support\Htmlable;

/**
 * One choice out of a few, as cards with an icon: a radio group underneath (so the keyboard
 * and screen readers work as for any radio), drawn as cards.
 *
 * The choice is held in the browser and reaches the server with the form (Next or Submit), so
 * choosing sends nothing, unless the field is `->live()` (for a wizard whose step list depends on
 * it: Filament draws the steps on the server). A card can be `disabled` for an option that is shown but not yet
 * available: it is not selectable, and the server refuses it too.
 *
 *     OptionCards::make('source')
 *         ->cards([
 *             'facility' => ['label' => 'This blood bank', 'description' => '…', 'icon' => 'heroicon-o-building-office-2'],
 *             'drive' => ['label' => 'A blood drive', 'icon' => 'heroicon-o-megaphone'],
 *         ])
 *         ->centered()
 */
class OptionCards extends ViewField
{
    protected string $view = 'filament.forms.option-cards';

    /** @var array<string, array{label: string, description?: string, icon?: string|Htmlable, disabled?: bool, note?: string}> */
    private array $cards = [];

    private bool $centered = false;

    private bool $square = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hiddenLabel();

        $this->in(fn (): array => $this->enabledValues());

        $this->validationMessages(['in' => 'That option is not available yet.']);

        $this->viewData(fn (): array => [
            'cards' => $this->cards,
            'centered' => $this->centered,
            'square' => $this->square,
        ]);
    }

    /**
     * @param  array<string, array{label: string, description?: string, icon?: string|Htmlable, disabled?: bool, note?: string}>  $cards
     */
    public function cards(array $cards): static
    {
        $this->cards = $cards;

        return $this;
    }

    /** Cards of a fixed width, centred with a gap, instead of filling the row. */
    public function centered(bool $centered = true): static
    {
        $this->centered = $centered;

        return $this;
    }

    /** Cards close to square: a narrow fixed width, centred with a gap, tall enough to hold their text. */
    public function square(bool $square = true): static
    {
        $this->square = $square;

        return $this;
    }

    /**
     * @return list<string>
     */
    private function enabledValues(): array
    {
        return collect($this->cards)
            ->reject(fn (array $card): bool => (bool) ($card['disabled'] ?? false))
            ->keys()
            ->map(fn (int|string $key): string => (string) $key)
            ->values()
            ->all();
    }
}
