<?php

namespace App\Filament\Facility\Resources\Unverified\Pages;

use App\Actions\CreateUnverifiedFacilityAction;
use App\Exceptions\SimilarFacilityExists;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\Unverified\FacilityUnverifiedResource;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateUnverifiedFacility extends CreateRecord
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = FacilityUnverifiedResource::class;

    /** Set once the entered name looks like an existing facility, which reveals the confirmation. */
    public bool $suspectedDuplicate = false;

    protected function handleRecordCreation(array $data): Model
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        if ($staff === null) {
            throw new \LogicException('Only facility staff register unverified facilities.');
        }

        try {
            return app(CreateUnverifiedFacilityAction::class)->handle(
                (string) $data['full_name'],
                $staff,
                (bool) ($data['confirmed_distinct'] ?? false),
            );
        } catch (SimilarFacilityExists $exception) {
            $this->suspectedDuplicate = true;

            // Shown with the field, where the name is being fixed.
            $this->addError('data.full_name', (string) collect($exception->errors())->flatten()->first());

            $this->halt();
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError('data.'.$field, (string) collect($messages)->first());
            }

            $this->halt();
        }
    }
}
