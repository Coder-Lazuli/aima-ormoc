<?php

namespace App\Filament\Resources\BloodServiceFacilities\Verified\RelationManagers;

use App\Actions\RevokeFacilityContactAction;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\EditBsfVerified;
use App\Models\BsfContact;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * R3.7 — a facility's public contacts, on its View page, for an app admin to
 * revoke. Facilities add and remove their own, so there is no create or edit here.
 */
class ContactsRelationManager extends RelationManager
{
    protected static string $relationship = 'contacts';

    protected static ?string $title = 'Public contacts';

    // The facility's page only: its Edit page is for the facility's own details.
    public static function canViewForRecord(Model $ownerRecord, string $pageName): bool
    {
        return $pageName !== EditBsfVerified::class && parent::canViewForRecord($ownerRecord, $pageName);
    }

    // Revoke stays available on the View page, where relation managers are read-only
    // by default.
    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->description('These are shown to the public on the facility\'s display. Revoking one removes it at once and tells the facility\'s administrators.')
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('contact'),
                TextColumn::make('kind')->badge(),
                TextColumn::make('verified_at')->label('Verified')->moment()->sortable(),
                TextColumn::make('created_at')->label('Added')->moment()->sortable(),
            ])
            ->recordActions([
                Action::make('revoke')
                    ->label('Revoke')
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('danger')
                    ->modalHeading('Revoke this contact?')
                    ->modalDescription('It stops being shown to the public as soon as you confirm, and the facility\'s administrators are told why.')
                    ->modalSubmitActionLabel('Revoke')
                    ->schema([
                        Textarea::make('reason')
                            ->label('Reason')
                            ->required()
                            ->maxLength(500),
                    ])
                    ->action(function (BsfContact $record, array $data): void {
                        app(RevokeFacilityContactAction::class)->handle($record, Filament::auth()->user(), (string) $data['reason']);

                        Notification::make()->title('Contact revoked')->success()->send();
                    }),
            ]);
    }
}
