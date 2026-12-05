<?php

namespace App\Filament\Facility\Pages\Tenancy;

use App\Actions\RemoveFacilityContactAction;
use App\Filament\Facility\Pages\AddFacilityContact;
use App\Models\BsfVerified;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

/**
 * R3.7 — the contacts a facility shows to the public, on its profile. They are not part of
 * the profile's Save: adding goes through its own page, and Remove takes effect at once.
 */
final class FacilityContactsSection
{
    public static function make(BsfVerified $facility): Section
    {
        $components = [];

        foreach ($facility->contacts()->orderBy('created_at')->orderBy('id')->get() as $contact) {
            $components[] = Flex::make([
                Text::make("{$contact->contact} · {$contact->kind->getLabel()}"),
                Actions::make([
                    Action::make("removeContact{$contact->id}")
                        ->label('Remove')
                        ->color('danger')
                        ->size('sm')
                        ->requiresConfirmation()
                        ->modalHeading('Remove this contact?')
                        ->modalDescription("{$contact->contact} stops being shown to the public as soon as you confirm. This does not wait for Save.")
                        ->action(function () use ($facility, $contact): void {
                            app(RemoveFacilityContactAction::class)->handle(
                                $facility->contacts()->findOrFail($contact->id),
                                Filament::auth()->user(),
                            );

                            Notification::make()->title('Contact removed')->success()->send();
                        }),
                ])->key("contactRow{$contact->id}")->grow(false),
            ]);
        }

        if ($components === []) {
            $components[] = Text::make('No contacts are shown to the public yet.')->color('gray');
        }

        $components[] = Actions::make([
            Action::make('addContact')
                ->label('Add contact')
                ->icon('heroicon-o-plus')
                ->url(fn (): string => AddFacilityContact::getUrl()),
        ]);

        return Section::make('Public contacts')
            ->description('These are shown to the public on your facility\'s display. Adding and removing a contact takes effect at once and does not wait for Save.')
            ->columnSpanFull()
            ->schema($components);
    }
}
