<?php

namespace App\Filament\Resources\BloodServiceFacilities\Verified\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Models\BsfVerified;
use App\Services\AuditService;
use BackedEnum;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EditBsfVerified extends EditRecord
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = BsfVerifiedResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['full_name'] = $this->record->bsf?->full_name;
        $data['base_version'] = $this->record->bsf?->version;
        $data['verified_version'] = $this->record->version;

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (empty($data['donation_days_and_hrs'])) {
            $data['donation_days_and_hrs'] = null;
        }

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $submittedBaseVersion = $data['base_version'] ?? null;
        $submittedVerifiedVersion = $data['verified_version'] ?? null;
        unset($data['base_version'], $data['verified_version']);

        return DB::transaction(function () use ($record, $data, $submittedBaseVersion, $submittedVerifiedVersion): Model {
            /** @var BsfVerified $record */
            $record->refresh();
            $bsf = $record->bsf;

            if ($bsf !== null && $submittedBaseVersion !== null && (int) $submittedBaseVersion !== (int) $bsf->version) {
                throw ValidationException::withMessages([
                    'base_version' => 'This record was modified by another user. Please refresh and try again.',
                ]);
            }

            if ($submittedVerifiedVersion !== null && (int) $submittedVerifiedVersion !== (int) $record->version) {
                throw ValidationException::withMessages([
                    'verified_version' => 'This record was modified by another user. Please refresh and try again.',
                ]);
            }

            $changes = [];

            if ($bsf !== null && ($data['full_name'] ?? null) !== $bsf->full_name) {
                $changes['full_name'] = [$bsf->full_name, $data['full_name']];
                $bsf->update(['full_name' => $data['full_name']]);
            }
            unset($data['full_name']);

            $originals = [];
            foreach (array_keys($data) as $key) {
                $originals[$key] = $record->getAttribute($key);
            }

            $record->update($data);

            foreach ($originals as $key => $original) {
                if ($this->valuesDiffer($original, $record->getAttribute($key))) {
                    $changes[$key] = [$original, $record->getAttribute($key)];
                }
            }

            if ($bsf !== null) {
                $bsf->increment('version');
            }
            $record->increment('version');

            if ($changes !== []) {
                app(AuditService::class)->record(
                    code: 'FACILITY_UPDATED',
                    subjectType: 'blood_service_facilities',
                    subjectId: $record->bsf_id,
                    description: "Updated verified BSF {$record->display_name}",
                    details: ['changes' => $changes],
                );
            }

            return $record;
        });
    }

    private function valuesDiffer(mixed $old, mixed $new): bool
    {
        if ($old instanceof BackedEnum) {
            $old = $old->value;
        }

        if ($new instanceof BackedEnum) {
            $new = $new->value;
        }

        return $old !== $new;
    }
}
