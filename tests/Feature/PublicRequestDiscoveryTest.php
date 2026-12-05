<?php

use App\Enums\DonationAttemptStatus;
use App\Models\BsfVerified;
use App\Models\Notification;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\DonorRequestTestSupport as Requests;

// Empty homepage preview coverage lives in PublicLandingTest.php.
it('offers an empty public directory without sample data', function (): void {
    $this->withoutExceptionHandling();
    $this->get('/requests')->assertInertia(fn (Assert $page) => $page
        ->component('open-requests')->has('requests.data', 0)->where('requests.total', 0));
});

it('lists only published pending requests from active verified facilities including covered requests', function (): void {
    $support = Requests::support();
    $open = Requests::publishedRequest($support);
    $covered = Requests::publishedRequest($support);
    Requests::attempt($covered, DonationAttemptStatus::WaitingInterview);
    $unpublished = Requests::publishedRequest($support, published: false);
    $cancelled = Requests::publishedRequest($support);
    $cancelled->update(['status' => 'CANCELLED']);
    $hidden = Requests::publishedRequest($support);
    $hidden->update(['from_verified_bsf_id' => BsfVerified::factory()->suspended()->create()->id]);

    $this->get('/requests')->assertInertia(fn (Assert $page) => $page
        ->has('requests.data', 2)
        ->where('requests.data', fn ($rows): bool => collect($rows)->pluck('reference')->sort()->values()->all() === collect([$open->id, $covered->id])->sort()->values()->all())
        ->etc());
    $rows = Requests::pageProps($this->get('/requests')->getContent())['requests']['data'];
    expect(collect($rows)->firstWhere('reference', $covered->id)['donations_needed'])->toBe(0);
});

it('filters by blood type rh facility emergency and literal public search', function (): void {
    $support = Requests::support();
    $match = Requests::publishedRequest($support, bloodType: 'A', rh: 'NEGATIVE');
    $match->update(['is_emergency' => true]);
    Requests::publishedRequest($support);

    $this->get('/requests?'.http_build_query([
        'type' => 'A-', 'facility' => $support->facility->slug, 'emergency' => '1', 'search' => 'Ormoc',
    ]))->assertInertia(fn (Assert $page) => $page
        ->has('requests.data', 1)->where('requests.data.0.reference', $match->id));
    $this->get('/requests?search=NotAPublicFacility')->assertInertia(fn (Assert $page) => $page->has('requests.data', 0));
    $this->get('/requests?'.http_build_query(['search' => $match->id]))->assertInertia(fn (Assert $page) => $page
        ->has('requests.data', 1)->where('requests.data.0.reference', $match->id));
});

it('paginates oldest first without promoting emergency requests and preserves filters', function (): void {
    $support = Requests::support();
    $requests = collect(range(0, 12))->map(function (int $index) use ($support) {
        $request = Requests::publishedRequest($support);
        $request->update(['requested_at' => now()->subDays(20 - $index), 'is_emergency' => $index === 12]);

        return $request;
    });
    $notifications = Notification::count();

    $this->get('/requests?type=O%2B')->assertInertia(fn (Assert $page) => $page
        ->has('requests.data', 12)->where('requests.total', 13)
        ->where('requests.data.0.reference', $requests->first()->id)
        ->where('requests.next_page_url', fn (string $url): bool => str_contains($url, 'type=O%2B')));
    $this->get('/requests?type=O%2B&page=2')->assertInertia(fn (Assert $page) => $page
        ->has('requests.data', 1)->where('requests.data.0.reference', $requests->last()->id));
    $staleRedirect = $this->get('/requests?type=O%2B&page=999');
    $staleRedirect->assertRedirect();
    parse_str((string) parse_url((string) $staleRedirect->headers->get('Location'), PHP_URL_QUERY), $staleQuery);
    expect($staleQuery)->toMatchArray(['type' => 'O+', 'page' => '2']);
    $this->get('/requests?type=O%2B&sort=newest')->assertInertia(fn (Assert $page) => $page
        ->where('requests.data.0.reference', $requests->last()->id)
        ->where('filters.sort', 'newest')
        ->where('requests.next_page_url', fn (string $url): bool => str_contains($url, 'sort=newest') && str_contains($url, 'type=O%2B')));
    $this->get('/requests?type=O%2B&sort=newest&page=2')->assertInertia(fn (Assert $page) => $page
        ->has('requests.data', 1)->where('requests.data.0.reference', $requests->first()->id));
    $this->get('/')->assertInertia(fn (Assert $page) => $page->has('openRequests', 3)->where('openRequests.0.reference', $requests->first()->id));
    expect(Notification::count())->toBe($notifications);
});

it('rejects invalid public filters', function (array $filters, string $field): void {
    $this->getJson('/requests?'.http_build_query($filters))->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    [['type' => 'invalid'], 'type'],
    [['search' => ['private']], 'search'],
    [['search' => str_repeat('a', 121)], 'search'],
    [['facility' => ['invalid']], 'facility'],
    [['emergency' => 'invalid'], 'emergency'],
    [['page' => -1], 'page'],
    [['sort' => 'invalid'], 'sort'],
    [['sort' => ['newest']], 'sort'],
]);

it('serves approved request context and active blood bank locations without private request or visit fields', function (): void {
    $support = Requests::support();
    DB::table('bsf_verified')->where('id', $support->facility->id)->update(['kind' => 'BLOOD_STATION']);
    $request = Requests::publishedRequest($support);
    $request->update(['patient_name' => 'PRIVATE_PATIENT_DISCOVERY_SENTINEL', 'physician' => 'PRIVATE_PHYSICIAN_DISCOVERY_SENTINEL', 'is_emergency' => true]);
    Requests::attempt($request, DonationAttemptStatus::WaitingInterview, ['outcome_notes' => 'PRIVATE_VISIT_DISCOVERY_SENTINEL']);
    $bank = BsfVerified::factory()->bloodBank()->create(['display_name' => 'Public Collection Bank']);
    $suspended = BsfVerified::factory()->bloodBank()->suspended()->create();

    $response = $this->get('/requests/'.$request->id)->assertInertia(fn (Assert $page) => $page
        ->component('request-progress')
        ->where('details.blood_type', 'O')->where('details.is_emergency', true)
        ->where('details.requesting_facility_accepts_donations', false)
        ->where('details.requesting_facility_slug', $support->facility->slug)
        ->where('donationSites', fn ($sites): bool => collect($sites)->pluck('slug')->contains($bank->slug) && ! collect($sites)->pluck('slug')->contains($suspended->slug))
        ->where('request.donations_ongoing', 1)->has('qr'));
    foreach (['/requests', '/requests/'.$request->id, '/'] as $path) {
        $props = Requests::pageProps($this->get($path)->getContent());
        expect(json_encode($props))->not->toContain('PRIVATE_PATIENT_DISCOVERY_SENTINEL', 'PRIVATE_PHYSICIAN_DISCOVERY_SENTINEL', 'PRIVATE_VISIT_DISCOVERY_SENTINEL', 'patient_name', 'physician', 'outcome_notes', 'handling_bsf_verified_id');
    }
    $props = Requests::pageProps($response->getContent());
    expect(array_keys($props['details']))->toEqualCanonicalizing([
        'reference', 'status', 'donations_needed', 'donations_ongoing', 'units_ready', 'donations_total',
        'blood_type', 'rh_factor', 'is_emergency', 'requesting_facility', 'requesting_facility_slug', 'requesting_facility_accepts_donations',
        'requesting_facility_logo_url', 'requesting_facility_initials',
    ]);
});

it('names the requesting facility\'s logo and initials on the request page and in the list (R7.4, B99)', function (): void {
    $support = Requests::support();
    $support->facility->forceFill(['logo_img' => 'bsf/logos/requester.png'])->saveQuietly();
    $request = Requests::publishedRequest($support);

    $this->get('/requests/'.$request->id)->assertInertia(fn (Assert $page) => $page
        ->where('details.requesting_facility_logo_url', $support->facility->logoUrl)
        ->where('details.requesting_facility_initials', $support->facility->initials()));
    $this->get('/requests')->assertInertia(fn (Assert $page) => $page
        ->where('requests.data.0.requesting_facility_logo_url', $support->facility->logoUrl)
        ->where('requests.data.0.requesting_facility_initials', $support->facility->initials()));
});

// The completed-reference case is covered in PublicRequestProgressTest.php.
it('withholds facility context once the requesting facility is suspended', function (): void {
    $support = Requests::support();
    $request = Requests::publishedRequest($support);

    DB::table('bsf_verified')->where('id', $support->facility->id)->update(['status' => 'SUSPENDED']);

    $this->get('/requests/'.$request->id)->assertInertia(fn (Assert $page) => $page->where('details', null));
});
