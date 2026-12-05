<?php

use App\Models\BloodDrive;
use App\Models\BloodDriveBsfPartner;
use App\Models\BsfVerified;
use Inertia\Testing\AssertableInertia as Assert;

it('renders the about page', function (): void {
    $this->get('/about-us')->assertInertia(fn (Assert $page) => $page->component('about-us'));
});

it('does not serve a general contact page', function (): void {
    $this->get('/contact')->assertNotFound();
});

it('shows empty previews without sample data', function (): void {
    $this->get('/')->assertInertia(fn (Assert $page) => $page
        ->component('welcome')
        ->has('drives', 0)
        ->has('facilities', 0)
        ->missing('stats')
        ->has('openRequests', 0));
});

it('lists active facilities with only directory fields in name order', function (): void {
    BsfVerified::factory()->bloodStation()->create(['display_name' => 'Zeta Station']);
    BsfVerified::factory()->bloodBank()->create(['display_name' => 'Alpha Bank']);
    BsfVerified::factory()->suspended()->create();
    BsfVerified::factory()->decommissioned()->create();

    $this->get('/')->assertInertia(fn (Assert $page) => $page
        ->has('facilities', 2)
        ->where('facilities.0.name', 'Alpha Bank')
        ->where('facilities.1.name', 'Zeta Station')
        ->has('facilities.0', fn (Assert $card) => $card
            ->hasAll(['slug', 'name', 'logo_url', 'initials', 'kind', 'address', 'maps_query', 'hours_today', 'phone_number'])));
});

it('shows an empty public blood drive directory', function (): void {
    $this->get(route('blood-drives.index'))->assertInertia(fn (Assert $page) => $page
        ->component('blood-drives')
        ->has('drives.data', 0)
        ->where('drives.total', 0)
        ->where('filters', ['search' => '', 'date' => 'all', 'sort' => 'soonest']));
});

it('lists active drives in schedule order with only public fields', function (string $path, string $component, int $count, string $lastVenue): void {
    $this->travelTo(now()->setDate(2026, 10, 18)->setTime(10, 0));
    $postedAt = now()->subDays(5);
    $host = BsfVerified::factory()->bloodBank()->create(['display_name' => 'Live Preview Bank']);
    $ongoing = BloodDrive::factory()->hostedBy($host)->create([
        'venue_name' => 'Live Ongoing Venue',
        'start' => now(),
        'end' => now()->addHours(2),
        'organization_partners' => ['Ormoc Community Volunteers', 'Local University'],
        'created_at' => $postedAt,
        'updated_at' => now()->subDay(),
    ]);
    $acceptedPartner = BsfVerified::factory()->bloodStation()->create(['display_name' => 'Accepted Partner Facility']);
    $pendingPartner = BsfVerified::factory()->bloodBank()->create(['display_name' => 'PRIVATE_PENDING_PARTNER_SENTINEL']);
    BloodDriveBsfPartner::factory()->accepted()->partner($acceptedPartner)->create(['blood_drive_id' => $ongoing->id]);
    BloodDriveBsfPartner::factory()->partner($pendingPartner)->create(['blood_drive_id' => $ongoing->id]);
    $factory = BloodDrive::factory()->hostedBy($host)->state(['created_by' => $ongoing->created_by]);
    foreach ([6, 4, 2, 5, 1, 3] as $days) {
        $factory->create(['venue_name' => "Upcoming {$days}", 'start' => now()->addDays($days), 'end' => now()->addDays($days)->addHours(2)]);
    }
    $factory->create(['start' => now()->subHours(2), 'end' => now()]);
    $factory->create(['start' => now()->subDays(2), 'end' => now()->subDay()]);
    $factory->create(['cancelled_at' => now(), 'cancelled_by' => $ongoing->created_by]);
    $hiddenHost = BsfVerified::factory()->suspended()->create();
    BloodDrive::factory()->hostedBy($hiddenHost)->create(['start' => now()->subMinutes(5), 'end' => now()->addHour()]);

    $drivePath = $component === 'welcome' ? 'drives' : 'drives.data';

    $this->get($path)->assertInertia(fn (Assert $page) => $page
        ->component($component)
        ->has($drivePath, $count)
        ->where($drivePath.'.0.id', $ongoing->id)
        ->where($drivePath.'.0.phase', 'Ongoing')
        ->where($drivePath.'.0.host_name', 'Live Preview Bank')
        ->where($drivePath.'.0.starts_at', now()->toIso8601String())
        ->where($drivePath.'.0.posted_at', $postedAt->toIso8601String())
        ->where($drivePath.'.0.partners', ['Accepted Partner Facility'])
        ->where($drivePath.'.0.organization_partners', ['Ormoc Community Volunteers', 'Local University'])
        ->where($drivePath.'.1.venue_name', 'Upcoming 1')
        ->where($drivePath.'.1.phase', 'Upcoming')
        ->where($drivePath.'.1.partners', [])
        ->where($drivePath.'.1.organization_partners', [])
        ->where($drivePath.'.'.($count - 1).'.venue_name', $lastVenue)
        ->has($drivePath.'.0', fn (Assert $drive) => $drive
            ->hasAll(['id', 'venue_name', 'complete_address', 'starts_at', 'ends_at', 'posted_at', 'host_name', 'host_slug', 'host_initials', 'host_logo_url', 'banner_url', 'partners', 'organization_partners', 'phase', 'maps_query'])));
})->with([
    'homepage preview' => ['/', 'welcome', 3, 'Upcoming 2'],
    'complete public directory' => ['/blood-drives', 'blood-drives', 7, 'Upcoming 6'],
]);

it('gives drive cards server-rendered host initials and logo urls', function (): void {
    $host = BsfVerified::factory()->bloodBank()->create([
        'display_name' => 'OSPA - FMC',
        'logo_img' => 'bsf/logos/osm.png',
    ]);
    BloodDrive::factory()->hostedBy($host)->create([
        'banner_path' => 'blood-drives/banners/ormoc-drive.jpg',
    ]);

    $this->get('/blood-drives')->assertInertia(fn (Assert $page) => $page
        ->where('drives.data.0.host_slug', $host->slug)
        ->where('drives.data.0.host_initials', 'OF')
        ->where('drives.data.0.host_logo_url', asset('storage/bsf/logos/osm.png'))
        ->where('drives.data.0.banner_url', asset('storage/blood-drives/banners/ormoc-drive.jpg')));
});

it('shows shareable public drive details with only confirmed public information', function (): void {
    $this->travelTo(now()->setDate(2026, 10, 25)->setTime(10, 0));
    $drive = BloodDrive::factory()->create([
        'venue_name' => 'Community Donation Venue',
        'start' => now()->setTime(23, 0),
        'end' => now()->addDay()->setTime(7, 0),
        'created_at' => now()->subDays(5),
        'organization_partners' => ['Community Volunteers'],
    ]);
    $accepted = BsfVerified::factory()->bloodStation()->create(['display_name' => 'Confirmed Partner']);
    $pending = BsfVerified::factory()->bloodBank()->create(['display_name' => 'PRIVATE_PENDING_DRIVE_PARTNER']);
    BloodDriveBsfPartner::factory()->accepted()->partner($accepted)->create(['blood_drive_id' => $drive->id]);
    BloodDriveBsfPartner::factory()->partner($pending)->create(['blood_drive_id' => $drive->id]);

    $this->get('/blood-drives/'.$drive->id)->assertInertia(fn (Assert $page) => $page
        ->component('blood-drive-detail')
        ->has('drive', fn (Assert $detail) => $detail
            ->where('id', $drive->id)
            ->where('venue_name', 'Community Donation Venue')
            ->where('complete_address', $drive->complete_address)
            ->where('starts_at', $drive->start->toIso8601String())
            ->where('ends_at', $drive->end->toIso8601String())
            ->where('posted_at', now()->subDays(5)->toIso8601String())
            ->where('host_name', $drive->headedBy->display_name)
            ->where('host_slug', $drive->headedBy->slug)
            ->where('partners', ['Confirmed Partner'])
            ->where('organization_partners', ['Community Volunteers'])
            ->where('phase', 'Upcoming')
            ->where('maps_query', '11.005900,124.607500')
            ->hasAll(['host_initials', 'host_logo_url', 'banner_url'])));
});

it('keeps old drive links available with an accurate public status', function (int $startOffset, int $endOffset, bool $cancelled, string $status): void {
    $this->travelTo(now()->setDate(2026, 10, 25)->setTime(10, 0));
    $drive = BloodDrive::factory()->create([
        'start' => now()->addHours($startOffset),
        'end' => now()->addHours($endOffset),
    ]);
    if ($cancelled) {
        $drive->update(['cancelled_at' => now(), 'cancelled_by' => $drive->created_by]);
    }

    $this->get('/blood-drives/'.$drive->id)->assertInertia(fn (Assert $page) => $page
        ->component('blood-drive-detail')
        ->where('drive.phase', $status));
})->with([
    'ongoing' => [-1, 1, false, 'Ongoing'],
    'ends exactly now' => [-2, 0, false, 'Ended'],
    'cancelled upcoming' => [1, 3, true, 'Cancelled'],
    'cancelled and ended' => [-3, -1, true, 'Cancelled'],
]);

it('hides public drive details when the host is inactive', function (string $status): void {
    $host = BsfVerified::factory()->create(['status' => $status]);
    $drive = BloodDrive::factory()->hostedBy($host)->create();

    $this->get('/blood-drives/'.$drive->id)->assertNotFound();
})->with(['SUSPENDED', 'DECOMMISSIONED']);

it('returns not found for a missing or invalid public drive', function (string $id): void {
    $this->get('/blood-drives/'.$id)->assertNotFound();
})->with(['999999999', 'invalid']);
