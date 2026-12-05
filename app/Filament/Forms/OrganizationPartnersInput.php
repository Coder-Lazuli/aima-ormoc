<?php

namespace App\Filament\Forms;

use Filament\Actions\Action;
use Filament\Forms\Components\TagsInput;
use Filament\Support\Icons\Heroicon;

/**
 * R5.3-EX4: organization partners are names only. A tags field adds a name on Enter, which is
 * not obvious, so an Add button sits beside it.
 *
 * The button never makes a request: the field already adds what is typed when it loses focus,
 * and the handler focuses and blurs it explicitly (a button does not always take focus on
 * click, Safari's among them), then gives the focus back so the next name can be typed.
 */
final class OrganizationPartnersInput
{
    public static function make(string $name): TagsInput
    {
        return TagsInput::make($name)
            ->label('Organization partners')
            ->helperText('Names only. Type a name, then press Add or Enter. Optional.')
            ->suffixAction(
                Action::make('addOrganization')
                    ->label('Add')
                    ->icon(Heroicon::Plus)
                    ->alpineClickHandler(
                        "const input = \$el.closest('.fi-fo-tags-input-wrp')?.querySelector('input'); if (input) { input.focus(); input.blur(); input.focus(); }",
                    ),
            );
    }
}
