<?php

namespace App\Filament\Facility\Resources\Unverified;

use App\Actions\RenameUnverifiedFacilityAction;
use App\Exceptions\SimilarFacilityExists;
use App\Models\BsfStaffAccount;
use App\Models\BsfUnverified;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

class FacilityUnverifiedTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['bsf', 'createdByFacility.bsf']))
            ->columns([
                TextColumn::make('bsf.full_name')->label('Facility name')->searchable(),
                TextColumn::make('createdByFacility.bsf.display_name')->label('Registered by')->placeholder('Unknown'),
                TextColumn::make('created_at')->label('Registered')->day(),
            ])
            ->recordActions([
                // R3.2: the registering facility's staff may fix a typo while no
                // other facility's records refer to it. Anything else is the app
                // administrator's. Another facility's placeholder never shows it; one of this facility's shows it
                // disabled, with the reason on hover, when it can no longer be corrected (B92).
                Action::make('rename')
                    ->label('Correct name')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->visible(fn (BsfUnverified $record): bool => self::staff() !== null
                        && (int) $record->created_by_bsf_verified_id === (int) self::staff()->bsf_verified_id)
                    ->disabled(fn (BsfUnverified $record): bool => self::whyNotRename($record) !== null)
                    ->tooltip(fn (BsfUnverified $record): ?string => self::whyNotRename($record))
                    ->modalHeading('Correct the facility name')
                    ->modalDescription('Changing it changes how every record that refers to this facility reads. Once another facility refers to it, only an app administrator can correct it.')
                    ->fillForm(fn (BsfUnverified $record): array => ['full_name' => $record->bsf?->display_name])
                    ->schema([
                        TextInput::make('full_name')->label('Facility name')->required()->maxLength(255),
                        // Set when the entered name looked like an existing
                        // facility; only then is the confirmation offered.
                        Hidden::make('suspected_duplicate')->default(false),
                        Checkbox::make('confirmed_distinct')
                            ->label('This is a different facility from the ones listed')
                            ->visible(fn (Get $get): bool => (bool) $get('suspected_duplicate')),
                    ])
                    ->action(function (array $data, BsfUnverified $record, Action $action, $livewire): void {
                        try {
                            app(RenameUnverifiedFacilityAction::class)->asStaff(
                                $record,
                                (string) $data['full_name'],
                                self::staff(),
                                (bool) ($data['confirmed_distinct'] ?? false),
                            );
                        } catch (SimilarFacilityExists $exception) {
                            // Shown on the field, so the modal stays open to fix it.
                            $livewire->mountedActions[0]['data']['suspected_duplicate'] = true;
                            $livewire->addError('mountedActions.0.data.full_name', (string) collect($exception->errors())->flatten()->first());

                            $action->halt();
                        } catch (ValidationException $exception) {
                            $livewire->addError('mountedActions.0.data.full_name', (string) collect($exception->errors())->flatten()->first());

                            $action->halt();
                        } catch (AuthorizationException $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title('Facility name corrected')->send();
                    }),
            ])
            ->defaultSort('created_at', 'desc');
    }

    private static function staff(): ?BsfStaffAccount
    {
        return Filament::auth()->user()?->bsfStaffAccount;
    }

    /** Why this staff member cannot correct the name now, for the button's tooltip; null when they can. */
    private static function whyNotRename(BsfUnverified $record): ?string
    {
        $staff = self::staff();

        return $staff === null ? null : app(RenameUnverifiedFacilityAction::class)->staffBlockedReason($record, $staff);
    }
}
