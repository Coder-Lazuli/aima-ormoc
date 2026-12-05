<?php

namespace App\Filament\Widgets;

use App\Enums\BsfStatus;
use App\Filament\Resources\Audit\AuditResource;
use App\Filament\Resources\BloodServiceFacilities\Unverified\UnverifiedFacilityResource;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Filament\Resources\Users\Accounts\AccountResource;
use App\Filament\Resources\Users\Accounts\AccountTabs;
use App\Models\BsfUnverified;
use App\Models\BsfVerified;
use App\Support\AuditCounts;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * What the app administrator has to act on. Each card counts what the list it links to shows when it opens: the
 * account queues count through their own tab, the facilities through the list's status filter, the audit events through
 * the audit list's filters. A card with nothing to do stays grey; one with something to do is red.
 */
class NeedsAttentionWidget extends StatsOverviewWidget
{
    /** How far back the consent withdrawals are counted. */
    private const WITHDRAWN_DAYS = 30;

    protected static ?int $sort = 0;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected function getStats(): array
    {
        $suspendedFacilities = BsfVerified::query()->where('status', BsfStatus::Suspended->value)->count();
        $unverifiedFacilities = BsfUnverified::query()->notPromoted()->count();
        $withdrawn = AuditCounts::lastDays(self::WITHDRAWN_DAYS, actionCode: 'LIVE_TRACKING_CONSENT_WITHDRAWN');

        return [
            $this->queue('pending', 'Awaiting Activation', 'People who have not used their sign-up link'),
            $this->queue('no_contact', 'No Contact', 'People with an account and no contact'),
            $this->queue('blocked', 'Blocked Profiles', 'Profiles blocked from active processing'),
            $this->queue('suspended', 'Suspended Accounts', 'Staff or donor accounts suspended'),

            $this->card('Suspended Facilities', $suspendedFacilities, 'Their staff cannot sign in')
                ->url(BsfVerifiedResource::getUrl('index', ['filters' => ['status' => ['value' => BsfStatus::Suspended->value]]])),

            $this->card('Unverified Facilities', $unverifiedFacilities, 'Outside facilities waiting to be verified')
                ->url(UnverifiedFacilityResource::getUrl('index')),

            $this->card('Consent Withdrawn', $withdrawn, 'Live tracking consent, last '.self::WITHDRAWN_DAYS.' days')
                ->url(AuditResource::getUrl('index', ['filters' => AuditCounts::listFilters(self::WITHDRAWN_DAYS, actionCode: 'LIVE_TRACKING_CONSENT_WITHDRAWN')])),
        ];
    }

    /**
     * A queue of the Users list, counted by its own tab so the card and the list cannot disagree.
     */
    protected function queue(string $tab, string $label, string $description): Stat
    {
        $tabs = AccountTabs::forActor(Filament::auth()->user());
        $count = isset($tabs[$tab]) ? $tabs[$tab]->modifyQuery(AccountResource::getEloquentQuery())->count() : 0;

        return $this->card($label, $count, $description)
            ->url(AccountResource::getUrl('index', ['tab' => $tab]));
    }

    protected function card(string $label, int $count, string $description): Stat
    {
        return Stat::make($label, $count)
            ->description($description)
            ->descriptionIcon(Heroicon::ChevronRight)
            ->color($count > 0 ? 'danger' : 'gray');
    }
}
