<?php

namespace App\Filament\Facility\Resources\BloodUnits;

use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Filament\Facility\Resources\IncomingUnits\IncomingUnitResource;
use App\Filament\Facility\Resources\TransferredUnits\TransferredUnitResource;
use App\Models\BloodUnit;
use App\Models\BloodUnitCustodySnapshot;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Notification as FacilityNotice;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * R7.4: a unit has three pages, and which one a facility may open changes as the unit moves: its own page while it holds
 * the unit, the incoming page while the unit is on its way to it, and the record it kept once it has handed the unit over.
 * So a page that was open when the unit moved is gone on the next refresh. This finds where the unit is now for the
 * facility, so the refresh lands there instead of on a page that says not found.
 */
class UnitPageLocator
{
    public const HELD = 'held';

    public const INBOUND = 'inbound';

    public const TRANSFERRED = 'transferred';

    /** What the facility is told when the page it asked for has moved. */
    private const MOVED = [
        self::HELD => 'This facility has received the unit.',
        self::INBOUND => 'This unit is on its way to this facility.',
        self::TRANSFERRED => 'This facility no longer holds the unit. This is what it kept when it let it go.',
    ];

    /**
     * The page this facility may open for the unit now, or null when it may open none (a unit it never held, or one that
     * is not coming to it any more): the same answer for a unit that does not exist, so nothing is revealed.
     *
     * @return array{page: string, url: string}|null
     */
    public function find(string $unitKey, ?BsfVerified $facility, ?User $user): ?array
    {
        if ($facility === null) {
            return null;
        }

        $unit = BloodUnit::query()->withoutGlobalScopes()->find($unitKey);

        if ($unit !== null && (int) $unit->kept_by_verified_bsf === (int) $facility->getKey() && ($user?->can('view', $unit) ?? false)) {
            return ['page' => self::HELD, 'url' => BloodUnitResource::getUrl('view', ['record' => $unit])];
        }

        if ($unit !== null && BloodUnit::query()->withoutGlobalScopes()->inboundTo((int) $facility->bsf_id)->whereKey($unit->getKey())->exists()) {
            return ['page' => self::INBOUND, 'url' => IncomingUnitResource::getUrl('view', ['record' => $unit])];
        }

        $snapshot = BloodUnitCustodySnapshot::query()
            ->where('bsf_verified_id', $facility->getKey())
            ->where('blood_id', $unitKey)
            ->latest('id')
            ->first();

        return $snapshot === null ? null : ['page' => self::TRANSFERRED, 'url' => TransferredUnitResource::getUrl('view', ['record' => $snapshot])];
    }

    /**
     * For a unit page's mount: when the page was refused because the unit is not where the page expects, sends the
     * browser to where it is now, with a word about why (the redirect is thrown, so the page's own set-up stops there).
     * Anything else is thrown again as it was.
     *
     * @param  string  $from  the page that was asked for, so it is never sent to itself
     *
     * @throws HttpResponseException the redirect
     */
    public function followOrFail(string $unitKey, string $from, Throwable $exception): never
    {
        $refused = $exception instanceof ModelNotFoundException
            || ($exception instanceof HttpException && in_array($exception->getStatusCode(), [403, 404], true));

        if (! $refused) {
            throw $exception;
        }

        $found = $this->find($unitKey, Filament::getTenant(), Filament::auth()->user());

        if ($found !== null && $found['page'] !== $from) {
            Notification::make()->title(self::MOVED[$found['page']])->send();

            throw new HttpResponseException(redirect($found['url']));
        }

        // An incoming page for a unit that is no longer coming (taken back, or set aside for another facility) has no unit
        // page to go to; Inbound batches is where the facility sees what is. Only for a unit this facility was told about,
        // so a number made up in the address bar is still not found, and nothing is said of other facilities' units.
        if ($from === self::INBOUND && Filament::getTenant() !== null && $this->wasToldAbout($unitKey, Filament::getTenant())) {
            Notification::make()->title('This unit is no longer on its way to this facility.')->send();

            throw new HttpResponseException(redirect(InboundBatchResource::getUrl('index')));
        }

        throw $exception;
    }

    /** Whether a notice that this unit was set aside for the facility, or could no longer be supplied, reached its staff. */
    private function wasToldAbout(string $unitKey, BsfVerified $facility): bool
    {
        return FacilityNotice::query()
            ->whereHas('type', fn (Builder $type): Builder => $type->whereIn('code', ['INCOMING_UNIT_RESERVED', 'INCOMING_UNIT_WITHDRAWN']))
            ->whereHas('audience', fn (Builder $audience): Builder => $audience->whereIn('user_id', BsfStaffAccount::query()->forFacility($facility->getKey())->select('user_id')))
            ->where(fn (Builder $notice): Builder => $notice
                ->whereJsonContains('notification->blood_unit_ids', $unitKey)
                ->orWhere('notification->blood_unit_id', $unitKey))
            ->exists();
    }
}
