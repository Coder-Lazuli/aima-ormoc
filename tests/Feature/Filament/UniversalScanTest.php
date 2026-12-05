<?php

use App\Actions\AddUnitsToBatchAction;
use App\Actions\StartDonationAttemptAction;
use App\Actions\TransferBloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\ProfileBlockStatus;
use App\Filament\Facility\Resources\BloodRequests\Pages\ViewBloodRequest;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptResource;
use App\Filament\Facility\Resources\Donors\Pages\ViewDonor;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Filament\Facility\Resources\TransferredUnits\TransferredUnitResource;
use App\Http\Controllers\Facility\ScanController;
use App\Http\Middleware\VerifyDeviceTrust;
use App\Models\BloodUnitCustodySnapshot;
use App\Models\DonorAccount;
use App\Services\Scan\ScanResolver;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Tests\Support\BloodUnitFixtures as T;
use Tests\Support\DonationAttemptTestSupport as D;

/*
| R8.1 (B160, drafted) — the one scan window, whose code goes to the Scan route (ScanController). A donor's code, a request, a
| batch or a unit's serial number (all UUIDs) opens the record's own page; an outside serial number is looked for straight away
| when it is not a UUID, and last when it is; a DIN asks for its product code. Only what the facility may see is found (R7.4).
*/

beforeEach(function (): void {
    T::seedReferenceData();
    (new AuditActionTypeSeeder)->run();

    $this->bank = T::facility('Scanning Blood Bank');
    $this->peer = T::facility('Receiving Blood Bank');
    $this->third = T::facility('Third Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Clerk', 'Sender')), $this->bank, 'ADMINISTRATOR');
    $this->peerStaff = T::staff(T::user(T::profile('Clerk', 'Receiver')), $this->peer, 'ADMINISTRATOR');
    $this->thirdStaff = T::staff(T::user(T::profile('Clerk', 'Third')), $this->third, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staff->user, 'facility');
    Filament::setTenant($this->bank);
});

/** What the Scan route answers for a code (and a product code, once the window has asked for one). */
function scanFor(string $code, ?string $product = null): array
{
    $request = Request::create('/scan', 'POST', ['code' => $code, 'product_code' => $product]);

    return app(ScanController::class)($request, app(ScanResolver::class))->getData(true);
}

function scanFound(string $url): array
{
    return ['outcome' => 'found', 'url' => $url];
}

function scanAs(object $test, object $staff, object $facility): void
{
    $test->actingAs($staff->user, 'facility');
    Filament::setTenant($facility);
}

function scanDonorWith(string $lastName): array
{
    $profile = D::profile($lastName);
    $donor = D::donor($profile);
    $account = DonorAccount::factory()->create(['user_id' => D::user($profile)->id]);

    return [$donor, $account];
}

it('opens a donor on their attempt in progress here, otherwise on their page, and never on another facility\'s attempt (R8.1)', function (): void {
    [$donor, $account] = scanDonorWith('Open');

    expect(scanFor((string) $account->id))->toMatchArray(scanFound(ViewDonor::getUrl(['record' => $donor])));

    $attempt = app(StartDonationAttemptAction::class)->handle(donor: $donor, bloodBank: $this->bank, actor: $this->staff);

    expect(scanFor(' '.$account->id.' '))->toMatchArray(scanFound(DonationAttemptResource::getUrl('view', ['record' => $attempt])));

    // The attempt is at this facility; the facility next door lands on the donor's page.
    scanAs($this, $this->peerStaff, $this->peer);

    expect(scanFor((string) $account->id))->toMatchArray(scanFound(ViewDonor::getUrl(['record' => $donor])));
});

it('finds no donor for a blocked donor\'s code or one nobody has (R2.2, R8.1)', function (): void {
    [$blocked, $account] = scanDonorWith('Blocked');
    $blocked->profile->forceFill(['block_status' => ProfileBlockStatus::Blocked->value])->save();

    expect(scanFor((string) $account->id)['outcome'])->toBe('not_found')
        ->and(scanFor('00000000-0000-4000-8000-000000000000')['outcome'])->toBe('not_found');
});

it('opens a request this facility may read, its own or another\'s once published, and finds no other (R8.1, R7.4)', function (): void {
    $own = T::request($this->bank, $this->staff);
    $published = T::request($this->bank, $this->staff, published: true);
    $private = T::request($this->bank, $this->staff);

    expect(scanFor($own->getKey()))->toMatchArray(scanFound(ViewBloodRequest::getUrl(['record' => $own])));

    scanAs($this, $this->peerStaff, $this->peer);

    expect(scanFor($published->getKey()))->toMatchArray(scanFound(ViewBloodRequest::getUrl(['record' => $published])))
        // An unpublished request of another facility is the same miss as one nobody has.
        ->and(scanFor($private->getKey())['outcome'])->toBe('not_found');
});

it('opens a batch on the sender\'s page for the sender and the receiver\'s for the facility it is for, and finds no other (R4.2.10, R7.4, R8.1)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $batch = app(AddUnitsToBatchAction::class)->handle($this->staff, $this->peer->bsf_id, [(string) $unit->getKey()])['batch'];

    expect(scanFor($batch->getKey()))->toMatchArray(scanFound(OutboundBatchResource::getUrl('view', ['record' => $batch])));

    scanAs($this, $this->peerStaff, $this->peer);

    expect(scanFor($batch->getKey()))->toMatchArray(scanFound(InboundBatchResource::getUrl('view', ['record' => $batch])));

    scanAs($this, $this->thirdStaff, $this->third);

    expect(scanFor($batch->getKey())['outcome'])->toBe('not_found');
});

it('opens a unit it holds by its serial number, a unit it let go as it left, and finds no other facility\'s unit (R7.4, R8.1)', function (): void {
    $held = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $sentOut = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['destination_bsf_id' => T::unverifiedFacility()->bsf_id]);
    app(TransferBloodUnitAction::class)->dispatch($sentOut, $this->staff, leavesSystem: true);
    $peers = T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored);

    $snapshot = BloodUnitCustodySnapshot::query()->where('blood_id', $sentOut->serial_number)->sole();

    expect(scanFor($held->serial_number))->toMatchArray(scanFound(BloodUnitResource::getUrl('view', ['record' => $held])))
        ->and(scanFor($sentOut->serial_number))->toMatchArray(scanFound(TransferredUnitResource::getUrl('view', ['record' => $snapshot])))
        ->and(scanFor($peers->serial_number)['outcome'])->toBe('not_found');
});

it('looks a code that is not a UUID up as an outside serial number at once, and one that is a UUID last (R8.1)', function (): void {
    $plain = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['external_serial_number' => 'PRC-HELD-1']);
    $uuidShaped = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['external_serial_number' => '11111111-2222-4333-8444-555555555555']);

    expect(scanFor('PRC-HELD-1'))->toMatchArray(scanFound(BloodUnitResource::getUrl('view', ['record' => $plain])))
        ->and(scanFor('11111111-2222-4333-8444-555555555555'))->toMatchArray(scanFound(BloodUnitResource::getUrl('view', ['record' => $uuidShaped])));

    // Another facility's outside serial number is simply not found.
    T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored, ['external_serial_number' => 'PEER-ONLY']);

    expect(scanFor('PEER-ONLY')['outcome'])->toBe('not_found');
});

it('asks for the product code when the code is a DIN the facility knows, and opens the unit once it is given (R8.1)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['external_din' => 'DIN-1234', 'external_product_code' => 'E0001']);
    T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored, ['external_din' => 'DIN-PEER', 'external_product_code' => 'E0002']);

    expect(scanFor('DIN-1234')['outcome'])->toBe('needs_product')
        ->and(scanFor('DIN-1234', 'E0001'))->toMatchArray(scanFound(BloodUnitResource::getUrl('view', ['record' => $unit])))
        // A wrong product code finds nothing.
        ->and(scanFor('DIN-1234', 'E9999')['outcome'])->toBe('not_found')
        // A DIN only another facility has is not asked for: it reads as no code at all.
        ->and(scanFor('DIN-PEER')['outcome'])->toBe('not_found');
});

it('asks for the product code of a DIN whose unit this facility let go, and opens what it kept (R7.4, R8.1)', function (): void {
    $sentOut = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['destination_bsf_id' => T::unverifiedFacility()->bsf_id, 'external_din' => 'DIN-SENT', 'external_product_code' => 'E0001']);
    app(TransferBloodUnitAction::class)->dispatch($sentOut, $this->staff, leavesSystem: true);

    $snapshot = BloodUnitCustodySnapshot::query()->where('blood_id', $sentOut->serial_number)->sole();

    expect(scanFor('DIN-SENT')['outcome'])->toBe('needs_product')
        ->and(scanFor('DIN-SENT', 'E0001'))->toMatchArray(scanFound(TransferredUnitResource::getUrl('view', ['record' => $snapshot])));
});

it('puts the Scan route behind the sign-in of the panel, device trust and a rate limit, and turns anyone not signed in away (R8.1)', function (): void {
    $route = app('router')->getRoutes()->getByName('filament.facility.scan');
    $middleware = $route->gatherMiddleware();

    expect($route->uri())->toBe('facility/{tenant}/scan')
        ->and($route->methods())->toBe(['POST'])
        ->and($middleware)->toContain(Authenticate::class)
        ->and($middleware)->toContain(VerifyDeviceTrust::class)
        ->and($middleware)->toContain('throttle:120,1');

    Auth::guard('facility')->logout();

    $this->postJson("/facility/{$this->bank->slug}/scan", ['code' => 'anything'])->assertUnauthorized();
});
