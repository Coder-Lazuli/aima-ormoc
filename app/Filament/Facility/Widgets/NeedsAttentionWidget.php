<?php

namespace App\Filament\Facility\Widgets;

use App\Enums\BloodComponent;
use App\Filament\Facility\Resources\BloodDrives\BloodDriveResource;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Filament\Facility\Widgets\Concerns\ReadsFacilityLists;
use App\Models\BloodUnit;
use App\Services\BloodUnits\BloodUnitExpiry;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the facility has to act on today. Each card counts what the list it opens shows, and is red while there is
 * something to do and grey when there is not; the one exception is the units expiring soon, which stay amber because they
 * are a warning, not a block. A card is left out when the viewer cannot open the list it leads to.
 */
class NeedsAttentionWidget extends StatsOverviewWidget
{
    use ReadsFacilityLists;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = '30s.visible';

    protected static ?int $sort = 0;

    protected int|string|array $columnSpan = 'full';

    protected function getStats(): array
    {
        $stats = [];

        if (BloodUnitResource::canViewAny()) {
            $stats[] = $this->card('Units To Discard', $this->unitsIn('to_discard'), 'Expired, or held for disposal')
                ->url(BloodUnitResource::getUrl('index', ['tab' => 'to_discard']));

            // The All tab, which lists the soonest expiry first: every status the clock reaches, the units about to go on top.
            $stats[] = $this->card('Expiring Soon', $this->expiringSoon()->count(), $this->soonestExpiry(), 'warning')
                ->url(BloodUnitResource::getUrl('index', ['tab' => 'all']));
        }

        // R4.2.10: what is coming to this facility is in batches, which it receives or turns down as a whole.
        if (InboundBatchResource::canViewAny()) {
            $stats[] = $this->card('Inbound Batches', InboundBatchResource::awaitingCount(), 'Waiting for you to receive or turn down')
                ->url(InboundBatchResource::getUrl('index'));
        }

        if (BloodRequestResource::canViewAny()) {
            $emergencies = $this->emergencyRequests();

            $stats[] = $this->card('Emergency Requests', $emergencies, 'Ours, still needing units')
                ->url($this->requestsUrl('needs_units', filters: ['is_emergency' => ['value' => '1']]));

            // Other facilities' published emergencies, which this facility could help with.
            $stats[] = $this->card('Network Emergencies', $this->emergencyRequests(network: true), 'Published by other facilities, still needing units')
                ->url($this->requestsUrl('needs_units', network: true, filters: ['is_emergency' => ['value' => '1']]));
        }

        if (BloodDriveResource::canViewAny()) {
            $stats[] = $this->card('Drive Invitations', $this->drivesIn('invitations'), 'An administrator must answer; staff can view')
                ->url(BloodDriveResource::getUrl('index', ['tab' => 'invitations']));
        }

        return $stats;
    }

    protected function card(string $label, int $count, string $description, string $active = 'danger'): Stat
    {
        return Stat::make($label, $count)
            ->description($description)
            ->descriptionIcon(Heroicon::ChevronRight)
            ->color($this->tone($count, $active));
    }

    /**
     * R4.2.8, B98: the All tab's units that expire within the next 48 hours, which is what its Expiring soon filter
     * shows. Only a warning, so they are still usable under the facility's own policy.
     *
     * @return Builder<BloodUnit>
     */
    private function expiringSoon(): Builder
    {
        return $this->unitsQuery('all')->expiringSoon();
    }

    /** The card's line: which unit goes first, so staff know what to act on without opening the list. */
    private function soonestExpiry(): string
    {
        // A quarantined component is due by its donation's whole-blood unit's expiry when that comes first, which the
        // query cannot order by, so the few units in the window are ordered here.
        $unit = $this->expiringSoon()->with('root')->get()->sortBy(fn (BloodUnit $unit) => $unit->dueAt())->first();

        if ($unit === null) {
            return 'Nothing in the next '.BloodUnitExpiry::SOON_HOURS.' hours';
        }

        $component = BloodComponent::tryFrom((string) $unit->component)?->getLabel() ?? (string) $unit->component;

        return 'Soonest in '.BloodUnitExpiry::timeLeft($unit->dueAt()).' · '.$unit->type.($unit->rh_factor === 'POSITIVE' ? '+' : '-').' '.$component;
    }

    public static function canView(): bool
    {
        return BloodUnitResource::canViewAny() || BloodRequestResource::canViewAny() || BloodDriveResource::canViewAny();
    }
}
