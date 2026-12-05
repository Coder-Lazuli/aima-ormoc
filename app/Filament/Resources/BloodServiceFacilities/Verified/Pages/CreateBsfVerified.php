<?php

namespace App\Filament\Resources\BloodServiceFacilities\Verified\Pages;

use App\Actions\CreateVerifiedFacilityAction;
use App\Exceptions\SimilarFacilityExists;
use App\Filament\Concerns\AutosavesFormDraft;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Models\BsfUnverified;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * R3.1; R8.4 (drafted, B183): the form keeps its draft by itself (AutosavesFormDraft): the names, the kind, the location and the
 * hours, and the unverified facility to verify. The logo is not kept, and the "different facility" tick is asked again.
 */
class CreateBsfVerified extends CreateRecord
{
    use AutosavesFormDraft;
    use HasGroupedBreadcrumbs;

    protected static string $resource = BsfVerifiedResource::class;

    /** Set once the name looked like an existing facility, which reveals the confirmation. */
    public bool $suspectedDuplicate = false;

    protected function handleRecordCreation(array $data): Model
    {
        $promote = filled($data['promote_from_bsf_id'] ?? null)
            ? BsfUnverified::query()->where('bsf_id', $data['promote_from_bsf_id'])->first()
            : null;

        try {
            return app(CreateVerifiedFacilityAction::class)->handle(
                $data,
                Filament::auth()->user(),
                $promote,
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

    protected function draftForm(): string
    {
        return 'create-verified-facility';
    }

    /** @return list<string> */
    protected function draftFields(): array
    {
        return ['promote_from_bsf_id', 'full_name', 'display_name', 'kind', 'latitude', 'longitude', 'complete_address', 'work_days_and_hrs', 'donation_days_and_hrs'];
    }

    /** An unverified facility that was verified since is no longer offered; the logo is always asked for again. */
    protected function cleanDraft(): ?string
    {
        $told = [];

        if (filled($this->data['promote_from_bsf_id'] ?? null)) {
            $placeholder = BsfUnverified::query()->where('bsf_id', $this->data['promote_from_bsf_id'])->first();

            if ($placeholder === null || $placeholder->isPromoted()) {
                $this->data['promote_from_bsf_id'] = null;
                $told[] = 'The unverified facility you chose has been verified since.';
            }
        }

        $told[] = 'The logo is not kept: add it again.';

        return implode(' ', $told);
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (empty($data['donation_days_and_hrs'])) {
            $data['donation_days_and_hrs'] = null;
        }

        return $data;
    }
}
