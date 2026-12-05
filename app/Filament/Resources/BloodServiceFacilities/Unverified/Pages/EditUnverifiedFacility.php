<?php

namespace App\Filament\Resources\BloodServiceFacilities\Unverified\Pages;

use App\Actions\RenameUnverifiedFacilityAction;
use App\Exceptions\SimilarFacilityExists;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Resources\Audit\AuditTrailAction;
use App\Filament\Resources\BloodServiceFacilities\Unverified\UnverifiedFacilityResource;
use App\Models\BsfUnverified;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditUnverifiedFacility extends EditRecord
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = UnverifiedFacilityResource::class;

    /** Set once the new name looks like another facility, which reveals the confirmation. */
    public bool $suspectedDuplicate = false;

    public function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('full_name')
                ->label('Facility name')
                ->required()
                ->maxLength(255)
                ->helperText('The name staff see and search for. Changing it changes how every record that refers to this facility reads.'),

            Checkbox::make('confirmed_distinct')
                ->label('This is a different facility from the ones listed')
                ->visible(fn (): bool => $this->suspectedDuplicate),
        ])->statePath('data');
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var BsfUnverified $record */
        $record = $this->record;
        $data['full_name'] = $record->bsf?->display_name;

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var BsfUnverified $record */
        try {
            return app(RenameUnverifiedFacilityAction::class)->asAppAdministrator(
                $record,
                (string) $data['full_name'],
                Filament::auth()->user(),
                (bool) ($data['confirmed_distinct'] ?? false),
            );
        } catch (SimilarFacilityExists $exception) {
            $this->suspectedDuplicate = true;

            $this->addError('data.full_name', (string) collect($exception->errors())->flatten()->first());

            $this->halt();
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError('data.'.$field, (string) collect($messages)->first());
            }

            $this->halt();
        }
    }

    protected function getHeaderActions(): array
    {
        return [AuditTrailAction::forFacility()];
    }
}
