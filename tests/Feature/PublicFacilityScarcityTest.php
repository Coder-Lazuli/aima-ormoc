<?php

use App\Enums\BloodComponent;
use App\Enums\BloodUnitStatus;
use App\Models\BloodUnit;
use App\Models\BsfScarcitySetting;
use App\Models\BsfScarcityThreshold;
use App\Models\BsfVerified;
use App\Models\Notification as NotificationRow;
use App\Models\NotificationAudience;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/*
| R5.4 — public facility discovery and detail, with live scarcity.
|
| The scarcity *rules* already exist and are tested against the Filament
| surface (FacilityScarcity / ScarcityLabel). What is new here is the public
| presentation of them, so these tests are about what reaches an anonymous
| visitor:
|
|  - the threshold boundary in both directions, and zero specifically, since
|    EX1 says a stockout can never be suppressed;
|  - above the threshold, hidden by default and shown only when the facility
|    opted in;
|  - no reserved or in-transit inventory leaking in, because a unit that is
|    spoken for is not available to the next donor;
|  - a suspended or decommissioned facility disappearing from discovery;
|  - the figures moving the moment inventory moves, since nothing is cached.
*/

/**
 * A verified facility, with the 32 scarcity combinations R3.1 provisions at
 * verification - the public page reads exactly that shape, so the fixture has
 * to have it.
 *
 * Kind and status come from the factory's own states rather than a later
 * `update()`: BsfVerified's `updating` hook stamps `updated_by` from the
 * signed-in user, which is a NOT NULL column and is null in a feature test.
 */
function scarcityFacility(
    string $name = 'Ormoc City Blood Bank',
    string $status = 'ACTIVE',
    string $kind = 'BLOOD_BANK',
): BsfVerified {
    $factory = BsfVerified::factory()
        ->state([
            'display_name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'complete_address' => 'Brgy. Ipil, Ormoc City, Leyte',
            'latitude' => 11.0059,
            'longitude' => 124.6075,
        ]);

    if ($status === 'SUSPENDED') {
        $factory = $factory->suspended();
    }

    if ($status === 'DECOMMISSIONED') {
        $factory = $factory->decommissioned();
    }

    $factory = $kind === 'BLOOD_STATION'
        ? $factory->bloodStation()
        : $factory->bloodBank();

    $facility = $factory->create();

    foreach (['A', 'B', 'AB', 'O'] as $type) {
        foreach (['POSITIVE', 'NEGATIVE'] as $rh) {
            foreach (BloodComponent::cases() as $component) {
                BsfScarcityThreshold::create([
                    'bsf_verified_id' => $facility->getKey(),
                    'type' => $type,
                    'rh_factor' => $rh,
                    'component' => $component->value,
                    'threshold' => 0,
                    'updated_by' => null,
                    'updated_at' => now(),
                ]);
            }
        }
    }

    return $facility->fresh();
}

/**
 * A unit, counted as available at the facility unless an override says
 * otherwise.
 *
 * `source_bsf_id` is passed explicitly because BloodUnitFactory only mints a
 * facility when the caller named none, and then reads `bsf_id` off that null.
 */
function scarcityUnit(BsfVerified $facility, string $type = 'O', string $rh = 'POSITIVE', string $component = 'WHOLE_BLOOD', array $overrides = []): BloodUnit
{
    return BloodUnit::factory()->create([
        'kept_by_verified_bsf' => $facility->getKey(),
        'source_bsf_id' => $facility->bsf_id,
        'type' => $type,
        'rh_factor' => $rh,
        'component' => $component,
        'status' => BloodUnitStatus::Stored->value,
        'request_unit_id' => null,
        ...$overrides,
    ]);
}

/**
 * Configure one combination's threshold, and the facility's public-view choice.
 *
 * The threshold is per combination, but whether the exact count is shown above it is the
 * facility's one setting (R5.4), not one per combination: asking for a public view turns it on
 * for the whole facility, and scarcityQuiet() turns it off.
 *
 * Call scarcityQuiet() first where the facility's other 31 combinations should
 * not be shouting. R3.1 provisions every threshold at 0, and 0 available is at
 * or below 0, so an unconfigured facility reports all 32 as critical - which is
 * the requirement's literal behaviour but not what a facility looks like once
 * its administrator has set thresholds.
 */
function scarcityConfigure(BsfVerified $facility, int $threshold, bool $publicView = false, string $type = 'O', string $rh = 'POSITIVE', string $component = 'WHOLE_BLOOD'): void
{
    BsfScarcityThreshold::query()
        ->where('bsf_verified_id', $facility->getKey())
        ->where('type', $type)
        ->where('rh_factor', $rh)
        ->where('component', $component)
        ->update(['threshold' => $threshold]);

    // Main (R5.4): whether the exact count is shown is the facility's one setting, not one per
    // combination. A test that asks for a public view turns it on for the facility.
    if ($publicView) {
        BsfScarcitySetting::query()->updateOrCreate(['bsf_verified_id' => $facility->getKey()], ['is_quantity_public_view' => true, 'updated_at' => now()]);
    }
}

/**
 * Raise every threshold on the facility, so only what a test explicitly
 * configures reads as short.
 */
function scarcityQuiet(BsfVerified $facility, int $threshold = 50): void
{
    BsfScarcityThreshold::query()
        ->where('bsf_verified_id', $facility->getKey())
        ->update(['threshold' => $threshold]);

    BsfScarcitySetting::query()->updateOrCreate(['bsf_verified_id' => $facility->getKey()], ['is_quantity_public_view' => false, 'updated_at' => now()]);
}

/**
 * The Inertia props a page hands the browser, decoded from its `data-page`
 * attribute. The props are the disclosure surface, so the shape and privacy
 * assertions read that rather than searching rendered markup.
 *
 * Decoding also matters for the text assertions: JSON escapes the em-dash in
 * "Critical low supply — 2 units left" to 6, so `assertSee` on the raw
 * response never matches the string a reader actually sees.
 *
 * @return array<string, mixed>
 */
function scarcityProps(string $html): array
{
    preg_match('/data-page="([^"]*)"/', $html, $matches);

    return json_decode(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true)['props'];
}

/**
 * Assert the facility detail page is served and its rendered props contain
 * $needle — read from the decoded payload so unicode is not escaped.
 */
function scarcitySee(string $slug, string $needle): void
{
    $props = scarcityProps(test()->get('/facilities/'.$slug)->assertOk()->getContent());

    expect(json_encode($props, JSON_UNESCAPED_UNICODE))->toContain($needle);
}

/**
 * The label the detail page shows for one exact combination, or null when it
 * shows none.
 *
 * Scoped to a single combination deliberately. A facility holds nothing in most
 * of its 32, and R5.4-EX1 means each of those is legitimately reported as a
 * stockout - so a whole-page assertion about "Critical low supply" is always
 * true here, and would pass no matter what the combination under test did.
 */
function scarcityRowFor(string $slug, string $type = 'O', string $rh = 'POSITIVE', string $component = 'WHOLE_BLOOD'): ?string
{
    $props = scarcityProps(test()->get('/facilities/'.$slug)->assertOk()->getContent());

    // Matched through the same static the page projects from, so a change to
    // the label format cannot quietly make this helper match nothing and report
    // a clean null.
    $wanted = BsfScarcityThreshold::combinationLabelFor($type, $rh, $component);

    foreach ($props['facility']['scarcity'] as $row) {
        if ($row['label'] === $wanted) {
            return $row['text'];
        }
    }

    return null;
}

// --- Discovery ---

it('lists active facilities to an anonymous visitor', function (): void {
    $bank = scarcityFacility('Ormoc City Blood Bank');
    $station = scarcityFacility('Western Leyte Blood Station', 'ACTIVE', 'BLOOD_STATION');

    $this->get('/facilities')
        ->assertOk()
        ->assertSee('Ormoc City Blood Bank')
        ->assertSee('Western Leyte Blood Station')
        ->assertSee($bank->slug);
});

it('hides suspended and decommissioned facilities from discovery', function (): void {
    scarcityFacility('Still Listed Bank');
    scarcityFacility('Suspended Bank', 'SUSPENDED');
    scarcityFacility('Decommissioned Bank', 'DECOMMISSIONED');

    $this->get('/facilities')
        ->assertOk()
        ->assertSee('Still Listed Bank')
        ->assertDontSee('Suspended Bank')
        ->assertDontSee('Decommissioned Bank');
});

it('carries no scarcity on the directory card, only on the detail page', function (): void {
    // R5.4-EX1 makes a combination at zero always report, so a summary computed
    // for a directory row would read "every blood type is low" for any facility
    // holding nothing in most of its 32 combinations - arithmetically true and
    // useless to someone deciding where to travel. The card carries discovery
    // data only; the grid is on the page it links to.
    $facility = scarcityFacility('Critical Bank');
    scarcityQuiet($facility);
    scarcityConfigure($facility, threshold: 5);
    scarcityUnit($facility);

    $card = scarcityProps($this->get('/facilities')->assertOk()->getContent())['facilities'][0];

    expect(array_keys($card))->toEqualCanonicalizing(['slug', 'name', 'logo_url', 'initials', 'kind', 'address', 'maps_query', 'hours_today', 'phone_number'])
        ->and($card['name'])->toBe('Critical Bank');

    // ...and the detail page does carry the live figures.
    scarcitySee($facility->slug, 'Critical low supply');
});

it('lists every active facility in one reachable page', function (): void {
    // A paginator here would put a "showing N of M" count and a name search in
    // front of the visitor that were all scoped to a single page: the second
    // page unreachable, the total wrong, the search matching a slice. More than
    // one page's worth of facilities is the only way any of that shows.
    foreach (range(1, 30) as $ignored) {
        scarcityFacility('Bulk Bank '.uniqid());
    }

    $rows = scarcityProps($this->get('/facilities')->assertOk()->getContent())['facilities'];

    expect($rows)->toHaveCount(30)
        ->and(array_is_list($rows))->toBeTrue();
});

it('sends a facility 0,0 pin to its address rather than to open water', function (): void {
    // An unset coordinate pair decodes to 0,0, which is a real spot in the
    // Atlantic. Passing it straight through yields a working link to nowhere.
    $facility = scarcityFacility('Pinned Bank');
    $facility->forceFill([
        'latitude' => 0,
        'longitude' => 0,
        'complete_address' => 'Brgy. Ipil, Ormoc City, Leyte',
    ])->saveQuietly();

    $props = scarcityProps($this->get('/facilities/'.$facility->slug)->assertOk()->getContent());

    expect($props['facility']['maps_query'])->toBe('Brgy. Ipil, Ormoc City, Leyte');
});

it('never generates a scarcity notification by being read', function (): void {
    // R5.4: showing scarcity is a read. Neither page may queue a notification,
    // or an anonymous visitor refreshing a directory would send staff messages
    // about stock they never asked to hear about.
    Notification::fake();

    $facility = scarcityFacility('Silent Bank');
    scarcityQuiet($facility);
    scarcityConfigure($facility, threshold: 5);

    $this->get('/facilities')->assertOk();
    $this->get('/facilities/'.$facility->slug)->assertOk();

    Notification::assertNothingSent();
    // Facade::fake() covers the mail/queue channel; this is the persisted row a
    // reader would leave behind if a notification were dispatched by any path.
    expect(NotificationRow::query()->count())->toBe(0)
        ->and(NotificationAudience::query()->count())->toBe(0);
});

// --- The threshold rules, through the public page ---

it('always shows the real quantity at or below the threshold, including zero', function (int $available, int $threshold): void {
    // R5.4-EX1: the reveal at or below threshold is unconditional and
    // `is_quantity_public_view` cannot suppress a stockout.
    $facility = scarcityFacility('Low Bank');
    scarcityConfigure($facility, threshold: $threshold, publicView: false);

    foreach (range(1, max($available, 0)) as $ignored) {
        scarcityUnit($facility);
    }

    scarcitySee($facility->slug, "Critical low supply — {$available} units left");
})->with([
    'zero is a stockout and always shown' => [0, 0],
    'zero against a non-zero threshold' => [0, 4],
    'exactly at the threshold' => [4, 4],
    'one below the threshold' => [3, 4],
]);

it('hides the exact quantity above the threshold unless the facility opted in', function (): void {
    $facility = scarcityFacility('Private Bank');
    scarcityQuiet($facility);
    scarcityConfigure($facility, threshold: 2, publicView: false);
    foreach (range(1, 9) as $ignored) {
        scarcityUnit($facility);
    }

    // No figure, and no scarcity label either. R5.4 has no "quietly normal"
    // state in which a label appears with nothing behind it.
    expect(scarcityRowFor($facility->slug))->toBeNull();
});

it('shows the exact quantity above the threshold when the facility opted in', function (): void {
    $facility = scarcityFacility('Open Bank');
    scarcityQuiet($facility);
    scarcityConfigure($facility, threshold: 2, publicView: true);
    foreach (range(1, 9) as $ignored) {
        scarcityUnit($facility);
    }

    // Stock above the threshold is not a need: the plain count (B188).
    expect(scarcityRowFor($facility->slug))->toBe('9 units available');
});

// --- Grouped by blood type (B188) ---

/** The page's card for one blood type ("O+"), or null when it has none. */
function scarcityGroupFor(string $slug, string $bloodType): ?array
{
    $props = scarcityProps(test()->get('/facilities/'.$slug)->assertOk()->getContent());

    return collect($props['facility']['scarcity_groups'])->firstWhere('blood_type', $bloodType);
}

it('puts a blood type\'s components on one card, each with its own wording and units, critical ones first (R5.4, B188)', function (): void {
    $facility = scarcityFacility('Grouped Bank');
    scarcityQuiet($facility, threshold: 0);
    scarcityConfigure($facility, threshold: 5, publicView: true, component: 'PLATELETS');
    scarcityConfigure($facility, threshold: 5, publicView: true, component: 'WHOLE_BLOOD');
    scarcityConfigure($facility, threshold: 1, publicView: true, component: 'FRESH_FROZEN_PLASMA');
    foreach (range(1, 2) as $ignored) {
        scarcityUnit($facility, component: 'WHOLE_BLOOD');
    }
    foreach (range(1, 7) as $ignored) {
        scarcityUnit($facility, component: 'FRESH_FROZEN_PLASMA');
    }
    // Packed cells sit above their (zero) threshold too, so they are stock and not a stockout.
    foreach (range(1, 3) as $ignored) {
        scarcityUnit($facility, component: 'PACKED_RBC');
    }

    $group = scarcityGroupFor($facility->slug, 'O+');
    $lines = collect($group['components'])->mapWithKeys(fn (array $line): array => [$line['component'] => $line]);

    expect($group['critical'])->toBeTrue()
        ->and($lines[BloodComponent::WholeBlood->getLabel()]['text'])->toBe('Critical low supply — 2 units left')
        ->and($lines[BloodComponent::Platelets->getLabel()]['text'])->toBe('Critical low supply — 0 units left')
        ->and($lines[BloodComponent::FreshFrozenPlasma->getLabel()]['text'])->toBe('7 units available')
        ->and($lines[BloodComponent::FreshFrozenPlasma->getLabel()]['critical'])->toBeFalse()
        ->and($lines[BloodComponent::FreshFrozenPlasma->getLabel()]['alert'])->toBeFalse()
        // The count is its own field, so a page can lay it out without reading the sentence.
        ->and($lines[BloodComponent::WholeBlood->getLabel()]['units'])->toBe(2)
        ->and($lines[BloodComponent::Platelets->getLabel()]['units'])->toBe(0)
        ->and($lines[BloodComponent::FreshFrozenPlasma->getLabel()]['units'])->toBe(7)
        // Critical lines come before stock lines.
        ->and(collect($group['components'])->pluck('critical')->all())->toBe([true, true, false, false]);
});

it('does not mark a card critical when none of its components is, and leaves out a blood type with nothing to say (R5.4, B188)', function (): void {
    $facility = scarcityFacility('Calm Bank');
    scarcityQuiet($facility, threshold: 0);
    // A+: every component above its threshold, and the facility shows its figures: four stock lines, no alert.
    foreach (BloodComponent::cases() as $component) {
        scarcityConfigure($facility, threshold: 1, publicView: true, type: 'A', component: $component->value);
        foreach (range(1, 3) as $ignored) {
            scarcityUnit($facility, type: 'A', component: $component->value);
        }
    }

    $group = scarcityGroupFor($facility->slug, 'A+');

    expect($group['critical'])->toBeFalse()
        ->and($group['components'])->toHaveCount(4)
        ->and(collect($group['components'])->pluck('text')->unique()->all())->toBe(['3 units available']);

    // The facility keeps its figures private: above its thresholds, a blood type has no card at all.
    scarcityQuiet($facility, threshold: 0);
    expect(scarcityGroupFor($facility->slug, 'A+'))->toBeNull();
});

it('hides a muted component that has none, and shows one that has some, on a station with public alerts off (R5.4, B188)', function (): void {
    $station = scarcityFacility('Plain Station', kind: 'BLOOD_STATION');
    scarcityQuiet($station, threshold: 0);
    BsfScarcitySetting::query()->updateOrCreate(['bsf_verified_id' => $station->getKey()], [
        'is_quantity_public_view' => true,
        'public_alerts_fresh_frozen_plasma' => false,
        'updated_at' => now(),
    ]);

    $plasma = fn (): ?array => collect(scarcityGroupFor($station->slug, 'O+')['components'] ?? [])
        ->firstWhere('component', BloodComponent::FreshFrozenPlasma->getLabel());

    expect($plasma())->toBeNull();

    scarcityUnit($station, component: 'FRESH_FROZEN_PLASMA');
    scarcityUnit($station, component: 'FRESH_FROZEN_PLASMA');

    expect($plasma()['text'])->toBe('2 units available')
        ->and($plasma()['alert'])->toBeFalse();
});

it('keeps the flat list of combinations beside the grouped cards, for the API and the app (R5.4, B188)', function (): void {
    $facility = scarcityFacility('Both Bank');
    scarcityQuiet($facility, threshold: 0);
    scarcityConfigure($facility, threshold: 5, component: 'WHOLE_BLOOD');
    scarcityUnit($facility, component: 'WHOLE_BLOOD');

    $props = scarcityProps($this->get('/facilities/'.$facility->slug)->assertOk()->getContent());
    $flat = collect($props['facility']['scarcity'])->firstWhere('label', BsfScarcityThreshold::combinationLabelFor('O', 'POSITIVE', 'WHOLE_BLOOD'));
    $grouped = collect(scarcityGroupFor($facility->slug, 'O+')['components'])->firstWhere('component', BloodComponent::WholeBlood->getLabel());

    expect($flat['text'])->toBe('Critical low supply — 1 unit left')
        ->and($grouped['text'])->toBe($flat['text']);
});

// --- Availability: only genuinely available stock ---

it('never exposes a unit serial number or any other unit field', function (): void {
    $facility = scarcityFacility('Quiet Bank');
    scarcityQuiet($facility);
    scarcityConfigure($facility, threshold: 5);
    $unit = scarcityUnit($facility);

    $response = $this->get('/facilities/'.$facility->slug)->assertOk();

    expect($response->getContent())
        ->not->toContain($unit->serial_number)
        ->not->toContain('din_product_code')
        // The internal key is not exposed: no id field of any kind carries it (a bare digit would match anything).
        ->not->toMatch('/(?:"|&quot;)(?:id|bsf_id|facility_id|bsf_verified_id)(?:"|&quot;):\s*'.$facility->getKey().'(?![0-9])/');
});

// --- Liveness ---

it('reflects an inventory change immediately, with no cache to go stale', function (): void {
    // R5.4-TAC3: computed live on read. A page opened before a donation and
    // reopened after must not disagree with the shelf.
    //
    // Driven from comfortable to at-threshold rather than the other way, so the
    // second read has to invent a label that did not exist a moment earlier.
    // Nothing is added to the shelf: one unit simply leaves it, which is the
    // ordinary case.
    $facility = scarcityFacility('Live Bank');
    scarcityQuiet($facility);
    scarcityConfigure($facility, threshold: 3);

    $units = collect(range(1, 4))->map(fn (int $ignored): BloodUnit => scarcityUnit($facility));

    // Four against a threshold of three, and no public-view opt-in: nothing to
    // say, and no label.
    expect(scarcityRowFor($facility->slug))->toBeNull();

    $units->first()->update(['status' => BloodUnitStatus::Issued->value]);

    expect(scarcityRowFor($facility->slug))->toBe('Critical low supply — 3 units left');
});

// --- Detail view ---

it('shows a facilities address, kind and external location target', function (): void {
    $facility = scarcityFacility('Detail Bank');

    // Asserted on the props: the map link is built by the React component, and
    // the page is client-rendered, so the anchor never exists in the response.
    // The prop is what the browser turns into that link.
    $props = scarcityProps($this->get('/facilities/'.$facility->slug)->assertOk()->getContent());

    expect($props['facility']['name'])->toBe('Detail Bank')
        ->and($props['facility']['kind'])->toBe('Blood Bank')
        ->and($props['facility']['address'])->toContain('Brgy. Ipil')
        // R3.6: an external location the browser navigates to. The no-embed
        // boundary is enforced on the rendered page in tests/js/facility-detail.test.cjs.
        ->and($props['facility']['maps_query'])->toBe('11.005900,124.607500');
});

it('404s an unknown facility slug', function (): void {
    $this->get('/facilities/no-such-facility')->assertNotFound();
});

it('404s a suspended facility detail page', function (): void {
    // Discovery hides it; the detail route must not be the way around that.
    $facility = scarcityFacility('Gone Bank', 'SUSPENDED');

    $this->get('/facilities/'.$facility->slug)->assertNotFound();
});

it("never exposes a facility's private fields or staff on either page", function (): void {
    // logo_img is set through the factory rather than update(), for the same
    // NOT NULL updated_by reason as kind and status.
    $facility = BsfVerified::factory()->create([
        'display_name' => 'Private Fields Bank',
        'logo_img' => 'sentinel-logo-path',
    ]);

    $response = $this->get('/facilities/'.$facility->slug)->assertOk();

    // The logo is public (R3.1, B65) and travels as its URL, which holds the stored path: the boundary is that the
    // column itself never leaves the server, and that the path is nowhere but inside that URL.
    $props = scarcityProps($response->getContent());
    expect($props['facility'])->not->toHaveKey('logo_img')
        ->and($props['facility']['logo_url'])->toBe($facility->logoUrl)
        ->and(substr_count($response->getContent(), 'sentinel-logo-path'))->toBe(1);

    expect($response->getContent())
        ->not->toContain('created_by')
        ->not->toContain('updated_by')
        ->not->toContain('"latitude"')
        ->not->toContain('"longitude"');
});
