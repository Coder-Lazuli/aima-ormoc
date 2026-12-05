<?php

namespace App\Filament\Facility\Pages\Tenancy;

use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedSchema;
use App\Models\BloodServiceFacility;
use App\Models\BsfVerified;
use App\Services\AuditService;
use App\Support\ActorRole;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Tenancy\EditTenantProfile;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class EditFacilityProfile extends EditTenantProfile
{
    private ?string $slugChangedTo = null;

    public static function getLabel(): string
    {
        return 'Facility profile';
    }

    public static function canView(Model $tenant): bool
    {
        return Gate::forUser(Filament::auth()->user())->allows('updateFacilityProfile', $tenant);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('slugChanged')
                ->visible(fn (): bool => $this->defaultAction === 'slugChanged')
                ->modalHeading('Your facility URL has changed')
                ->modalDescription(fn (): string => $this->slugChangedWarning())
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Got it'),
        ];
    }

    protected function getRedirectUrl(): ?string
    {
        if ($this->slugChangedTo === null) {
            return parent::getRedirectUrl();
        }

        return static::getUrl(
            [
                'tenant' => $this->slugChangedTo,
                'action' => 'slugChanged',
            ],
            panel: 'facility',
        );
    }

    private function slugChangedWarning(): string
    {
        $slug = Filament::getTenant()?->slug;

        if ($slug === null) {
            return "Your facility's web address changed because the facility name was updated. Any saved links to the old address no longer work.";
        }

        return "Your facility's web address is now /facility/{$slug}. Because the name changed, any saved links or bookmarks pointing to the old address no longer work — update them before sharing.";
    }

    public function form(Schema $schema): Schema
    {
        return BsfVerifiedSchema::profile($schema, [
            FacilityContactsSection::make(Filament::getTenant()),
        ]);
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['full_name'] = $this->tenant->bsf?->full_name;
        $data['base_version'] = $this->tenant->bsf?->version;
        $data['verified_version'] = $this->tenant->version;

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
            $record = BsfVerified::query()->lockForUpdate()->findOrFail($record->getKey());
            $actor = Filament::auth()->user();
            $actor?->unsetRelation('bsfStaffAccount');
            Gate::forUser($actor)->authorize('updateFacilityProfile', [$record, $data]);

            $bsf = $record->bsf()->lockForUpdate()->first();
            $record->setRelation('bsf', $bsf);

            $this->assertSubmittedVersionsAreCurrent(
                $record,
                $bsf,
                $submittedBaseVersion,
                $submittedVerifiedVersion,
            );

            $changes = $this->updateRecordsAndCollectChanges($record, $bsf, $data);

            if ($bsf !== null) {
                $bsf->increment('version');
            }
            $record->increment('version');

            $this->recordProfileUpdateAudit($record, $changes);

            return $record;
        });
    }

    private function assertSubmittedVersionsAreCurrent(
        BsfVerified $record,
        ?BloodServiceFacility $bsf,
        mixed $submittedBaseVersion,
        mixed $submittedVerifiedVersion,
    ): void {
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
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, array{mixed, mixed}>
     */
    private function updateRecordsAndCollectChanges(
        BsfVerified $record,
        ?BloodServiceFacility $bsf,
        array $data,
    ): array {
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

        $originalSlug = $record->getOriginal('slug');
        $nameChanged = array_key_exists('full_name', $changes) || array_key_exists('display_name', $changes);

        if ($nameChanged || blank($record->slug)) {
            $this->slugChangedTo = BsfVerified::generateUniqueSlug(
                $record->display_name ?: $record->bsf?->full_name ?: 'facility',
                ignoreId: $record->getKey(),
            );

            if ($this->slugChangedTo !== $originalSlug) {
                $record->update(['slug' => $this->slugChangedTo]);
            } else {
                $this->slugChangedTo = null;
            }
        }

        return $changes;
    }

    /**
     * @param  array<string, array{mixed, mixed}>  $changes
     */
    private function recordProfileUpdateAudit(BsfVerified $record, array $changes): void
    {
        if ($changes === []) {
            return;
        }

        $actor = Filament::auth()->user();

        app(AuditService::class)->record(
            code: 'FACILITY_UPDATED',
            subjectType: 'blood_service_facilities',
            subjectId: $record->bsf_id,
            description: "Updated verified BSF {$record->display_name}",
            details: ['changes' => $changes],
            actor: $actor,
            actorRole: ActorRole::forFacilityStaff($actor?->bsfStaffAccount)->value,
        );
    }

    protected function afterSave(): void
    {
        $this->tenant->refresh();
        $this->data['base_version'] = $this->tenant->bsf?->version;
        $this->data['verified_version'] = $this->tenant->version;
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
