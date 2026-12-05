<?php

use App\Models\BloodDrive;
use App\Models\BsfVerified;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

it('shares the canonical public drive URL and renders the main Facebook preview details without JavaScript', function (): void {
    config(['app.url' => 'https://public.example.test/']);
    $this->travelTo(Carbon::parse('2026-12-01 09:00:00', 'Asia/Manila')->utc());
    $host = BsfVerified::factory()->bloodBank()->create(['display_name' => 'Ormoc Hosting Blood Bank']);
    $drive = BloodDrive::factory()->hostedBy($host)->create([
        'venue_name' => 'Ormoc Community Hall & Annex',
        'complete_address' => 'Rizal Street, Ormoc City',
        'start' => Carbon::parse('2026-12-05 08:00:00', 'Asia/Manila')->setTimezone(config('app.timezone')),
        'end' => Carbon::parse('2026-12-05 14:00:00', 'Asia/Manila')->setTimezone(config('app.timezone')),
    ]);
    $publicUrl = "https://public.example.test/blood-drives/{$drive->id}";

    $this->get(route('blood-drives.show', ['drive' => $drive->id, 'search' => 'Ormoc']), ['User-Agent' => 'facebookexternalhit/1.1'])
        ->assertOk()
        ->assertSee('<meta property="og:url" content="'.$publicUrl.'">', false)
        ->assertSee('<meta property="og:title" content="Blood drive at Ormoc Community Hall &amp; Annex · Dec 5">', false)
        ->assertSee('<meta property="og:description" content="Dec 5, 2026 · 8:00 AM–2:00 PM PHT. Rizal Street, Ormoc City. Hosted by Ormoc Hosting Blood Bank.">', false)
        ->assertSee('<meta property="og:image" content="https://public.example.test/images/landing/community-donors.jpg">', false)
        ->assertInertia(fn (Assert $page) => $page
            ->where('share.publicUrl', $publicUrl)
            ->where('share.facebookUrl', 'https://www.facebook.com/sharer/sharer.php?u='.rawurlencode($publicUrl)));
});

it('shows the drive\'s own cover photo, with its real size, in the Facebook preview (R5.5, B187)', function (): void {
    config(['app.url' => 'https://public.example.test']);
    Storage::fake('public');
    $path = UploadedFile::fake()->image('cover.jpg', 800, 450)->store('blood-drives/banners', 'public');
    $drive = BloodDrive::factory()->create(['venue_name' => 'Ormoc Community Hall', 'banner_path' => $path]);

    $this->get(route('blood-drives.show', ['drive' => $drive->id]), ['User-Agent' => 'facebookexternalhit/1.1'])
        ->assertOk()
        ->assertSee('<meta property="og:image" content="'.$drive->banner_url.'">', false)
        ->assertSee('<meta property="og:image:width" content="800">', false)
        ->assertSee('<meta property="og:image:height" content="450">', false)
        ->assertSee('<meta property="og:image:alt" content="Cover photo of the blood drive at Ormoc Community Hall">', false)
        ->assertDontSee('community-donors.jpg');
});

it('names no size for a cover photo whose file cannot be read, rather than a wrong one (R5.5, B187)', function (): void {
    Storage::fake('public');
    $drive = BloodDrive::factory()->create(['banner_path' => 'blood-drives/banners/missing.jpg']);

    $this->get(route('blood-drives.show', ['drive' => $drive->id]))
        ->assertOk()
        ->assertSee('<meta property="og:image" content="'.$drive->banner_url.'">', false)
        ->assertDontSee('og:image:width', false)
        ->assertDontSee('og:image:height', false);
});

it('keeps the stock photo in the Facebook preview of a drive with no cover photo (R5.5, B187)', function (): void {
    config(['app.url' => 'https://public.example.test']);
    $drive = BloodDrive::factory()->create(['banner_path' => null]);

    $this->get(route('blood-drives.show', ['drive' => $drive->id]))
        ->assertOk()
        ->assertSee('<meta property="og:image" content="https://public.example.test/images/landing/community-donors.jpg">', false)
        ->assertSee('<meta property="og:image:width" content="1376">', false);
});

it('includes both Philippine dates in the Facebook preview for a drive that crosses midnight', function (): void {
    $this->travelTo(Carbon::parse('2026-12-01 09:00:00', 'Asia/Manila')->utc());
    $drive = BloodDrive::factory()->create([
        'start' => Carbon::parse('2026-12-05 22:00:00', 'Asia/Manila')->setTimezone(config('app.timezone')),
        'end' => Carbon::parse('2026-12-06 02:00:00', 'Asia/Manila')->setTimezone(config('app.timezone')),
    ]);

    $this->get(route('blood-drives.show', ['drive' => $drive->id]))
        ->assertOk()
        ->assertSee('Dec 5, 2026, 10:00 PM – Dec 6, 2026, 2:00 AM PHT.', false);
});

it('shows when a drive is no longer running in the Facebook preview title', function (string $status): void {
    $drive = BloodDrive::factory()->finished()->create(['venue_name' => 'Ormoc Community Hall']);

    if ($status === 'Cancelled') {
        $drive->update(['cancelled_at' => now(), 'cancelled_by' => $drive->created_by]);
    }

    $this->get(route('blood-drives.show', ['drive' => $drive->id]))
        ->assertOk()
        ->assertSee('<meta property="og:title" content="'.$status.' · Blood drive at Ormoc Community Hall">', false);
})->with(['Ended', 'Cancelled']);

it('paginates matching drives in schedule order and keeps filters in page links', function (): void {
    $this->travelTo(Carbon::parse('2026-10-23 08:00:00', 'Asia/Manila'));
    $host = BsfVerified::factory()->bloodBank()->create();
    BloodDrive::factory()->hostedBy($host)->count(11)->sequence(
        fn ($sequence): array => [
            'venue_name' => 'Community Drive '.$sequence->index,
            'start' => now()->addMinutes($sequence->index),
            'end' => now()->addHours(2)->addMinutes($sequence->index),
        ],
    )->create();

    $this->get(route('blood-drives.index', ['search' => 'Community', 'date' => 'today', 'page' => 2]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('drives.data', 2)
            ->where('drives.data.0.venue_name', 'Community Drive 9')
            ->where('drives.data.1.venue_name', 'Community Drive 10')
            ->where('drives.total', 11)
            ->where('drives.prev_page_url', fn (string $url): bool => str_contains($url, 'search=Community') && str_contains($url, 'date=today') && str_contains($url, 'page=1'))
            ->where('filters', ['search' => 'Community', 'date' => 'today', 'sort' => 'soonest']));

    $this->get(route('blood-drives.index', ['search' => 'Community', 'date' => 'today', 'sort' => 'latest']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('drives.data.0.venue_name', 'Community Drive 10')
            ->where('drives.data.8.venue_name', 'Community Drive 2')
            ->where('filters.sort', 'latest')
            ->where('drives.next_page_url', fn (string $url): bool => str_contains($url, 'sort=latest') && str_contains($url, 'search=Community')));
    $this->get(route('blood-drives.index', ['search' => 'Community', 'date' => 'today', 'sort' => 'latest', 'page' => 2]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('drives.data.0.venue_name', 'Community Drive 1')
            ->where('drives.data.1.venue_name', 'Community Drive 0'));
});

it('searches public venue address and host fields without exposing hidden drives', function (string $search): void {
    $this->freezeTime();
    $host = BsfVerified::factory()->bloodBank()->create(['display_name' => 'Discovery Host']);
    $match = BloodDrive::factory()->hostedBy($host)->create([
        'venue_name' => 'Community Hall',
        'complete_address' => 'Rizal Street, Ormoc City',
    ]);
    BloodDrive::factory()->create(['venue_name' => 'Other venue', 'complete_address' => 'Other street']);
    BloodDrive::factory()->hostedBy($host)->finished()->create(['venue_name' => 'Community Hall']);
    BloodDrive::factory()->hostedBy($host)->create(['venue_name' => 'Community Hall', 'cancelled_at' => now(), 'cancelled_by' => $match->created_by]);
    $hidden = BsfVerified::factory()->suspended()->create(['display_name' => 'Hidden Discovery Host']);
    BloodDrive::factory()->hostedBy($hidden)->create(['venue_name' => 'Community Hall', 'complete_address' => 'Rizal Street']);

    $this->get(route('blood-drives.index', ['search' => $search]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('drives.data', 1)
            ->where('drives.data.0.id', $match->id)
            ->where('filters.search', trim($search)));
})->with(['venue' => ' Community ', 'address' => 'Rizal Street', 'host' => 'Discovery Host']);

it('treats search metacharacters as text', function (string $search): void {
    $this->freezeTime();
    BloodDrive::factory()->create();

    $this->get(route('blood-drives.index', ['search' => $search]))
        ->assertInertia(fn (Assert $page) => $page->has('drives.data', 0)->where('drives.total', 0));
})->with(['percent' => '%', 'underscore' => '_', 'sql' => "' OR 1=1 --"]);

it('filters by Philippine calendar windows including overnight overlap', function (string $clock, string $filter, string $from, string $until): void {
    $this->travelTo(Carbon::parse($clock, 'Asia/Manila')->utc());
    $start = Carbon::parse($from, 'Asia/Manila')->setTimezone(config('app.timezone'));
    $end = Carbon::parse($until, 'Asia/Manila')->setTimezone(config('app.timezone'));
    $host = BsfVerified::factory()->bloodBank()->create();
    $factory = BloodDrive::factory()->hostedBy($host);
    $overlap = $factory->create(['venue_name' => 'Overnight overlap', 'start' => $start->copy()->subHour(), 'end' => $start->copy()->addHours(2)]);
    $inside = $factory->create(['venue_name' => 'Before boundary', 'start' => $end->copy()->subMinute(), 'end' => $end->copy()->addHour()]);
    $factory->create(['venue_name' => 'At excluded boundary', 'start' => $end, 'end' => $end->copy()->addHour()]);
    $factory->create(['venue_name' => 'Ends at window start', 'start' => $start->copy()->subHours(2), 'end' => $start]);

    $this->get(route('blood-drives.index', ['date' => $filter]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('drives.data', 2)
            ->where('drives.data.0.id', $overlap->id)
            ->where('drives.data.1.id', $inside->id));
})->with([
    'today after Philippine midnight' => ['2026-10-25 00:30:00', 'today', '2026-10-25 00:00:00', '2026-10-26 00:00:00'],
    'coming weekend on Friday' => ['2026-10-23 23:30:00', 'weekend', '2026-10-24 00:00:00', '2026-10-26 00:00:00'],
    'current weekend on Saturday' => ['2026-10-24 00:30:00', 'weekend', '2026-10-24 00:00:00', '2026-10-26 00:00:00'],
    'remaining weekend on Sunday' => ['2026-10-25 00:30:00', 'weekend', '2026-10-25 00:00:00', '2026-10-26 00:00:00'],
    'next seven days across month end' => ['2026-10-30 00:30:00', 'next7', '2026-10-30 00:00:00', '2026-11-06 00:00:00'],
]);

it('combines search with the selected date window', function (): void {
    $this->travelTo(Carbon::parse('2026-10-25 08:00:00', 'Asia/Manila'));
    $match = BloodDrive::factory()->ongoing()->create(['venue_name' => 'Matching venue']);
    BloodDrive::factory()->create(['venue_name' => 'Matching venue']);
    BloodDrive::factory()->ongoing()->create(['venue_name' => 'Different venue']);

    $this->get(route('blood-drives.index', ['search' => 'Matching', 'date' => 'today']))
        ->assertInertia(fn (Assert $page) => $page->has('drives.data', 1)->where('drives.data.0.id', $match->id));
});

it('redirects stale page numbers to the last available page with filters', function (): void {
    $this->freezeTime();
    BloodDrive::factory()->create(['venue_name' => 'Community Hall']);

    $staleRedirect = $this->get(route('blood-drives.index', ['search' => 'Community', 'page' => 99]));
    $staleRedirect->assertRedirect();
    parse_str((string) parse_url((string) $staleRedirect->headers->get('Location'), PHP_URL_QUERY), $staleQuery);
    expect($staleQuery)->toMatchArray(['search' => 'Community', 'page' => '1']);
});

it('rejects malformed discovery parameters', function (array $query, string $field): void {
    $this->getJson(route('blood-drives.index', $query))->assertInvalid([$field]);
})->with([
    'array search' => [['search' => ['invalid']], 'search'],
    'long search' => [['search' => str_repeat('x', 121)], 'search'],
    'unknown date filter' => [['date' => 'yesterday'], 'date'],
    'array date' => [['date' => ['today']], 'date'],
    'negative page' => [['page' => -1], 'page'],
    'array page' => [['page' => [2]], 'page'],
    'unknown sort' => [['sort' => 'invalid'], 'sort'],
    'array sort' => [['sort' => ['latest']], 'sort'],
]);
