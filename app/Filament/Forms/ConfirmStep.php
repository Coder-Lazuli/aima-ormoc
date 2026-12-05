<?php

namespace App\Filament\Forms;

use Closure;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

/**
 * B58: the last step of an action that cannot be taken back, or that reaches someone outside the screen. It lists what
 * was entered, as labelled lines with the figures in bold, and the action's button sits on it, so nothing is recorded
 * until staff have read it. It lists the input and nothing about what follows from it.
 *
 * The lines are read from the form when the step opens (moving on to a step is a request to the server anyway).
 */
final class ConfirmStep
{
    /**
     * @param  Closure(Get): array<string, string>  $facts  label => value, from the form so far; `**text**` in a value is bold
     */
    public static function make(Closure $facts, string $title = 'Check before you record'): Step
    {
        return Step::make('Check')
            ->schema([
                Html::make(new HtmlString('<h2 class="text-base font-semibold leading-6">'.e($title).'</h2>')),
                Html::make(fn (Get $get): HtmlString => self::lines($facts($get))),
            ]);
    }

    /**
     * The labelled lines. Everything is escaped; only `**text**` becomes bold.
     *
     * @param  array<string, string>  $facts
     */
    public static function lines(array $facts): HtmlString
    {
        return new HtmlString(collect($facts)
            ->map(fn (string $value, string $label): string => '<div class="mt-1 text-[0.875rem]"><span class="font-semibold">'.e($label).':</span> '.self::emphasised($value).'</div>')
            ->implode(''));
    }

    /** The "When did this happen?" choice of the forms that take one: now, or the stated time. */
    public static function when(Get $get): string
    {
        return ($get('when') ?? 'now') === 'earlier' && filled($get('occurred_at'))
            ? Carbon::parse((string) $get('occurred_at'))->format('M j, Y g:i A')
            : 'Now';
    }

    private static function emphasised(string $text): string
    {
        return (string) preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', e($text));
    }

    /**
     * For `modifyWizardUsing()` on the action: the steps are not shown as a list above the form, since the action has
     * two (its fields, then this one) and the page does not need to count them.
     *
     * @return Closure(Wizard): Wizard
     */
    public static function withoutHeader(): Closure
    {
        return fn (Wizard $wizard): Wizard => $wizard->hiddenHeader();
    }
}
