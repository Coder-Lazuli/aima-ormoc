<?php

namespace App\Filament\Forms;

use Filament\Forms\Components\ViewField;

/**
 * A six-digit one-time code entered in six boxes, one digit each. The value is
 * synced to the server only when something submits, never on each keystroke, so
 * typing triggers no Livewire request.
 *
 * Completing the code, by typing or pasting, submits automatically: the
 * enclosing form by default, or a Livewire method with `callOnComplete()` for
 * places where the next step is the person's own click (the wizard checks the
 * code and waits). `submitOnPaste(false)` limits auto-submit to typing.
 */
class CodeInput extends ViewField
{
    public const LENGTH = 6;

    protected string $view = 'filament.forms.code-input';

    private ?string $completeMethod = null;

    private bool $submitsOnPaste = true;

    private bool $fillsWidth = false;

    private bool $showsVerifying = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rule('digits:'.self::LENGTH);

        $this->viewData(fn (): array => [
            'completeMethod' => $this->completeMethod,
            'submitOnPaste' => $this->submitsOnPaste,
            'fill' => $this->fillsWidth,
            'showVerifying' => $this->showsVerifying,
        ]);
    }

    /** Call this public Livewire method when the code is complete, instead of submitting the form. */
    public function callOnComplete(string $method): static
    {
        $this->completeMethod = $method;

        return $this;
    }

    public function submitOnPaste(bool $condition = true): static
    {
        $this->submitsOnPaste = $condition;

        return $this;
    }

    /** Turn off the "Verifying the code…" line, where the submit button already says so. */
    public function showVerifying(bool $condition = true): static
    {
        $this->showsVerifying = $condition;

        return $this;
    }

    /** Stretch the six boxes across the container instead of fixed-size boxes. */
    public function fillWidth(bool $condition = true): static
    {
        $this->fillsWidth = $condition;

        return $this;
    }
}
