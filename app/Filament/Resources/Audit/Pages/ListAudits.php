<?php

namespace App\Filament\Resources\Audit\Pages;

use App\Enums\BsfStatus;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Resources\Audit\AuditResource;
use App\Filament\Resources\Audit\AuditTable;
use App\Filament\Resources\BloodServiceFacilities\Decommissioned\BsfDecommissionedResource;
use App\Filament\Resources\BloodServiceFacilities\Unverified\UnverifiedFacilityResource;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Filament\Resources\Users\Accounts\AccountResource;
use App\Models\BloodServiceFacility;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

class ListAudits extends ListRecords
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = AuditResource::class;

    /**
     * B86, B87: whose trail this is, when the list was opened from a person's or a facility's page - the name to head
     * it with and the page to go back to. Null for the plain log.
     *
     * @return array{name: string, url: ?string}|null
     */
    private function trail(): ?array
    {
        if ($person = AuditTable::person($this->tableFilters['person']['user'] ?? null)) {
            return ['name' => $person->name, 'url' => AccountResource::getUrl('view', ['record' => $person->profile_id])];
        }

        if ($facility = AuditTable::facility($this->tableFilters['facility']['bsf'] ?? null)) {
            return ['name' => $facility->display_name, 'url' => $this->facilityPage($facility)];
        }

        return null;
    }

    /** The facility's own page: its details while it is in use, the decommissioned list once it is not, else its rename page. */
    private function facilityPage(BloodServiceFacility $facility): ?string
    {
        $verified = $facility->verified;

        return match (true) {
            $verified === null => $facility->unverified === null ? null : UnverifiedFacilityResource::getUrl('edit', ['record' => $facility->unverified]),
            $verified->status === BsfStatus::Decommissioned => BsfDecommissionedResource::getUrl(),
            default => BsfVerifiedResource::getUrl('view', ['record' => $verified]),
        };
    }

    public function getHeading(): string|Htmlable
    {
        $trail = $this->trail();

        return $trail === null ? parent::getHeading() : 'Audit trail: '.$trail['name'];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToSubject')
                ->label(fn (): string => 'Back to '.($this->trail()['name'] ?? ''))
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->visible(fn (): bool => ($this->trail()['url'] ?? null) !== null)
                ->url(fn (): ?string => $this->trail()['url'] ?? null),
        ];
    }
}
