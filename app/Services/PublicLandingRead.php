<?php

namespace App\Services;

use App\Enums\BsfStatus;
use App\Models\BloodDrive;
use App\Models\BloodDriveBsfPartner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

class PublicLandingRead
{
    public function __construct(private readonly PublicFacilityRead $facilities) {}

    /**
     * @return list<array{slug: string, name: string, kind: string, address: ?string, maps_query: string}>
     */
    public function facilities(): array
    {
        return $this->facilities->directory();
    }

    /**
     * @return list<array{id: int, venue_name: string, complete_address: string, starts_at: string, ends_at: string, posted_at: string, host_name: string, host_slug: string, host_initials: string, host_logo_url: ?string, banner_url: ?string, partners: list<string>, organization_partners: list<string>, phase: string, maps_query: string}>
     */
    public function drives(?int $limit = 3): array
    {
        return $this->liveDrives()
            ->when($limit !== null, fn (Builder $query): Builder => $query->limit($limit))
            ->get()
            ->map(fn (BloodDrive $drive): array => $this->driveData($drive))
            ->all();
    }

    public function paginatedDrives(string $search = '', string $date = 'all', string $sort = 'soonest'): LengthAwarePaginator
    {
        $query = $this->liveDrives();

        if ($sort === 'latest') {
            $query->reorder('start', 'desc')->orderByDesc('id');
        }

        if ($search !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';

            $query->where(fn (Builder $matches): Builder => $matches
                ->whereRaw("venue_name LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("complete_address LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('headedBy.bsf', fn (Builder $host): Builder => $host->whereRaw("display_name LIKE ? ESCAPE '!'", [$pattern])));
        }

        if ($date !== 'all') {
            $today = CarbonImmutable::now('Asia/Manila')->startOfDay();
            $from = $date === 'weekend' && ! $today->isSunday()
                ? $today->addDays((CarbonImmutable::SATURDAY - $today->dayOfWeek + 7) % 7)
                : $today;
            $until = match ($date) {
                'weekend' => $from->addDays($from->isSunday() ? 1 : 2),
                'next7' => $today->addDays(7),
                default => $today->addDay(),
            };

            $query->where('start', '<', $until->setTimezone(config('app.timezone')))
                ->where('end', '>', $from->setTimezone(config('app.timezone')));
        }

        return $query->paginate(9)
            ->appends(['search' => $search, 'date' => $date, 'sort' => $sort])
            ->through(fn (BloodDrive $drive): array => $this->driveData($drive));
    }

    /** @return Builder<BloodDrive> */
    private function liveDrives(): Builder
    {
        return BloodDrive::query()
            ->whereNull('cancelled_at')
            ->where('end', '>', now())
            ->whereHas('headedBy', fn (Builder $host): Builder => $host->where('status', BsfStatus::Active))
            ->with(['headedBy.bsf', 'partners.partnerBsf.bsf'])
            ->orderBy('start')
            ->orderBy('id');
    }

    /**
     * @return array{id: int, venue_name: string, complete_address: string, starts_at: string, ends_at: string, posted_at: string, host_name: string, host_slug: string, host_initials: string, host_logo_url: ?string, banner_url: ?string, partners: list<string>, organization_partners: list<string>, phase: string, maps_query: string}|null
     */
    public function findDrive(int $id): ?array
    {
        $drive = BloodDrive::query()
            ->whereHas('headedBy', fn (Builder $host): Builder => $host->where('status', BsfStatus::Active))
            ->with(['headedBy.bsf', 'partners.partnerBsf.bsf'])
            ->find($id);

        return $drive === null ? null : $this->driveData($drive);
    }

    /**
     * @return array{id: int, venue_name: string, complete_address: string, starts_at: string, ends_at: string, posted_at: string, host_name: string, host_slug: string, host_initials: string, host_logo_url: ?string, banner_url: ?string, partners: list<string>, organization_partners: list<string>, phase: string, maps_query: string}
     */
    private function driveData(BloodDrive $drive): array
    {
        $phase = match (true) {
            $drive->isCancelled() => 'Cancelled',
            $drive->end->lte(now()) => 'Ended',
            $drive->isOngoing() => 'Ongoing',
            default => 'Upcoming',
        };

        return [
            'id' => $drive->id,
            'venue_name' => $drive->venue_name,
            'complete_address' => $drive->complete_address,
            'starts_at' => $drive->start->toIso8601String(),
            'ends_at' => $drive->end->toIso8601String(),
            'posted_at' => $drive->created_at->toIso8601String(),
            'host_name' => $drive->headedBy->display_name,
            'host_slug' => $drive->headedBy->slug,
            'host_initials' => $drive->headedBy->initials(),
            'host_logo_url' => $drive->headedBy->logoUrl,
            'banner_url' => $drive->banner_url,
            'partners' => $drive->partners
                ->whereNotNull('accepted_at')
                ->map(fn (BloodDriveBsfPartner $partner): ?string => $partner->partnerBsf?->display_name)
                ->filter()
                ->values()
                ->all(),
            'organization_partners' => array_values($drive->organization_partners ?? []),
            'phase' => $phase,
            'maps_query' => sprintf('%F,%F', $drive->venue_latitude, $drive->venue_longitude),
        ];
    }
}
