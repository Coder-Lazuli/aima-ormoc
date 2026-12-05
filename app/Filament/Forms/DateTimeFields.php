<?php

namespace App\Filament\Forms;

use Carbon\CarbonInterface;
use Closure;
use Filament\Forms\Components\ViewField;

/**
 * A moment in the past, entered as a date and a time that are typed, not stepped to.
 *
 * Two inputs, one value (`Y-m-d H:i`). The earliest allowed moment may be given; the latest is
 * now. For the date chosen, the time input is held to what is allowed on that day, in the
 * browser: a typed time outside it snaps to the nearest allowed one, and a line under it says
 * what the limit is. Nothing is sent until the form is submitted.
 *
 * The browser's own limits on a time input only mark it invalid, so the snapping is what keeps
 * a wrong time from being left in place. The server still decides: it refuses a future time and
 * one before the previous event (DonationEventTime), whatever this sent.
 */
class DateTimeFields extends ViewField
{
    protected string $view = 'filament.forms.date-time-fields';

    private CarbonInterface|Closure|null $earliest = null;

    private bool $latestIsNow = false;

    private string|Closure|null $help = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rule('date');

        $this->viewData(fn (): array => [
            'earliest' => ($earliest = $this->evaluate($this->earliest))?->format('Y-m-d H:i'),
            'latestIsNow' => $this->latestIsNow,
            'fieldLabel' => $this->getLabel(),
            'isRequired' => $this->isRequired(),
            'helper' => $this->evaluate($this->help),
        ]);
    }

    /** The line of help under the inputs. */
    public function help(string|Closure|null $text): static
    {
        $this->help = $text;

        return $this;
    }

    /** The first moment that may be chosen. */
    public function earliest(CarbonInterface|Closure|null $moment): static
    {
        $this->earliest = $moment;

        return $this;
    }

    /** The last moment that may be chosen is now, as the browser's clock reads it. */
    public function latestIsNow(bool $condition = true): static
    {
        $this->latestIsNow = $condition;

        return $this;
    }
}
