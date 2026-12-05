<?php

use App\Actions\TransferBloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Enums\ProfileBlockStatus;
use App\Filament\Facility\Pages\NetworkStock;
use App\Filament\Facility\Pages\Tenancy\EditFacilityProfile;
use App\Filament\Facility\Resources\BloodDrives\BloodDriveResource;
use App\Filament\Facility\Resources\BloodDrives\Pages\ListBloodDrives;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodRequests\Pages\ListBloodRequests;
use App\Filament\Facility\Resources\BloodRequests\Pages\ListNetworkBloodRequests;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\Donors\DonorResource;
use App\Filament\Facility\Resources\FacilityPersonnel\FacilityPersonnelResource;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Filament\Facility\Resources\Patients\PatientResource;
use App\Filament\Facility\Resources\Physicians\PhysicianResource;
use App\Filament\Facility\Resources\TransferredUnits\TransferredUnitResource;
use App\Http\Controllers\Facility\SearchController;
use App\Http\Middleware\VerifyDeviceTrust;
use App\Models\BloodDrive;
use App\Models\BloodUnitCustodySnapshot;
use App\Models\BsfContact;
use App\Models\Contact;
use App\Models\FacilityPersonnel;
use App\Services\PatientDirectory;
use App\Services\Search\UniversalSearch;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R8.3 (B168, drafted) — the header search: requests, units, batches, blood drives and facilities, each found only as the facility may
| see it (R7.4), by what a person types, after three characters. Nothing here is audited.
*/

beforeEach(function (): void {
    T::seedReferenceData();
    (new AuditActionTypeSeeder)->run();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->peer = T::facility('Maasin Blood Bank');
    $this->third = T::facility('Baybay Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Clerk', 'Sender')), $this->bank, 'ADMINISTRATOR');
    $this->peerStaff = T::staff(T::user(T::profile('Clerk', 'Receiver')), $this->peer, 'ADMINISTRATOR');
    $this->thirdStaff = T::staff(T::user(T::profile('Clerk', 'Third')), $this->third, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staff->user, 'facility');
    Filament::setTenant($this->bank);
});

/** What the search finds for what was typed, as group key => the titles in it. */
function searched(string $typed): array
{
    return collect(app(UniversalSearch::class)->search($typed, Filament::auth()->user()->bsfStaffAccount))
        ->mapWithKeys(fn ($group): array => [$group->key => collect($group->results)->map->title->all()])
        ->all();
}

/** The urls of what the search finds, in a group. */
function searchedUrls(string $typed, string $group): array
{
    $found = collect(app(UniversalSearch::class)->search($typed, Filament::auth()->user()->bsfStaffAccount))->firstWhere('key', $group);

    return $found === null ? [] : collect($found->results)->map->url->all();
}

function searchAs(object $test, object $staff, object $facility): void
{
    $test->actingAs($staff->user, 'facility');
    Filament::setTenant($facility);
}

it('finds nothing for fewer than three characters, and takes a wildcard as a character (R8.3)', function (): void {
    T::request($this->bank, $this->staff);
    T::facility('Ormoc Annex');

    expect(searched('or'))->toBe([])
        ->and(searched('  r  '))->toBe([])
        ->and(searched('%%%'))->toBe([])
        ->and(searched('_____'))->toBe([]);
});

it('finds the units and requests of a blood type written as its letter and Rh, from two characters, and nothing else (R8.3, R7.4)', function (): void {
    $stored = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['type' => 'AB', 'rh_factor' => 'NEGATIVE']);
    T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored, ['type' => 'AB', 'rh_factor' => 'NEGATIVE']);
    $wanted = T::request($this->bank, $this->staff, 'AB', 'NEGATIVE');
    T::request($this->bank, $this->staff, 'A', 'POSITIVE');
    $private = T::request($this->peer, $this->peerStaff, 'AB', 'NEGATIVE');

    expect(searchedUrls('ab-', 'units'))->toBe([BloodUnitResource::getUrl('view', ['record' => $stored])])
        ->and(searchedUrls('AB -', 'units'))->toBe([BloodUnitResource::getUrl('view', ['record' => $stored])])
        ->and(searchedUrls('ab-', 'requests'))->toBe([BloodRequestResource::getUrl('view', ['record' => $wanted])])
        ->and(searchedUrls('ab-', 'requests'))->not->toContain(BloodRequestResource::getUrl('view', ['record' => $private]))
        // Only requests and units carry a type; the letter alone, or a type with words after it, is not a blood type.
        ->and(array_keys(searched('ab-')))->toBe(['requests', 'units'])
        ->and(searched('a'))->toBe([])
        ->and(searched('+'))->toBe([])
        ->and(searched('ab- x'))->not->toHaveKey('units');
});

it('finds a request of its own by reference, patient or physician, and another facility\'s published one by reference only (R8.3, R7.4)', function (): void {
    $own = T::request($this->bank, $this->staff);
    $theirs = T::request($this->peer, $this->peerStaff, published: true);
    $private = T::request($this->peer, $this->peerStaff);

    $reference = fn ($request): string => substr($request->getKey(), 0, 10);

    expect(searchedUrls($reference($own), 'requests'))->toBe([BloodRequestResource::getUrl('view', ['record' => $own])])
        ->and(searchedUrls($reference($theirs), 'network_requests'))->toBe([BloodRequestResource::getUrl('view', ['record' => $theirs])])
        // A private request of another facility is not found, however it is looked for.
        ->and(searchedUrls($reference($private), 'network_requests'))->toBe([])
        // Another facility's request is not among the facility's own, nor its own among the network's.
        ->and(searchedUrls($reference($theirs), 'requests'))->toBe([])
        ->and(searchedUrls($reference($own), 'network_requests'))->toBe([])
        // The patient and the physician are searched among its own requests only.
        ->and(searchedUrls('requested patient', 'requests'))->toBe([BloodRequestResource::getUrl('view', ['record' => $own])])
        ->and(searchedUrls('lorna', 'requests'))->toBe([BloodRequestResource::getUrl('view', ['record' => $own])]);
});

it('finds a unit it holds by serial number, or by the number it arrived with, and a unit it let go as it left, never another facility\'s (R8.3, R7.4)', function (): void {
    $held = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['external_serial_number' => 'OUTSIDE-SER-77', 'external_din' => 'DIN-8842', 'external_product_code' => 'E0001']);
    $sentOut = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['destination_bsf_id' => T::unverifiedFacility()->bsf_id]);
    app(TransferBloodUnitAction::class)->dispatch($sentOut, $this->staff, leavesSystem: true);
    $peers = T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored, ['external_serial_number' => 'PEER-ONLY-55']);

    $snapshot = BloodUnitCustodySnapshot::query()->where('blood_id', $sentOut->serial_number)->sole();
    $heldUrl = BloodUnitResource::getUrl('view', ['record' => $held]);

    expect(searchedUrls(substr($held->serial_number, 0, 12), 'units'))->toBe([$heldUrl])
        ->and(searchedUrls('outside-ser', 'units'))->toBe([$heldUrl])
        ->and(searchedUrls('din-88', 'units'))->toBe([$heldUrl])
        ->and(searchedUrls(substr($sentOut->serial_number, 0, 12), 'units'))->toBe([TransferredUnitResource::getUrl('view', ['record' => $snapshot])])
        ->and(searchedUrls(substr($peers->serial_number, 0, 12), 'units'))->toBe([])
        ->and(searchedUrls('peer-only', 'units'))->toBe([]);
});

it('finds a batch by reference or by the other facility, as its sender or its receiver only, opening that side\'s page (R8.3, R7.4)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $sent = T::putInBatch($unit, $this->peer->bsf_id, $this->staff);
    $other = T::putInBatch(T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored), $this->third->bsf_id, $this->peerStaff);

    expect(searchedUrls('maasin', 'outbound_batches'))->toBe([OutboundBatchResource::getUrl('view', ['record' => $sent])])
        ->and(searchedUrls(substr($sent->getKey(), 0, 10), 'outbound_batches'))->toBe([OutboundBatchResource::getUrl('view', ['record' => $sent])])
        // Between two other facilities: not found by its reference or by either name.
        ->and(searchedUrls(substr($other->getKey(), 0, 10), 'outbound_batches'))->toBe([])
        ->and(searchedUrls(substr($other->getKey(), 0, 10), 'inbound_batches'))->toBe([])
        ->and(searchedUrls('baybay', 'outbound_batches'))->toBe([])
        // Its own batch is on the outbound side only.
        ->and(searchedUrls(substr($sent->getKey(), 0, 10), 'inbound_batches'))->toBe([]);

    searchAs($this, $this->peerStaff, $this->peer);

    expect(searchedUrls('ormoc', 'inbound_batches'))->toBe([InboundBatchResource::getUrl('view', ['record' => $sent])]);

    searchAs($this, $this->thirdStaff, $this->third);

    expect(searchedUrls(substr($sent->getKey(), 0, 10), 'inbound_batches'))->toBe([])
        ->and(searchedUrls(substr($sent->getKey(), 0, 10), 'outbound_batches'))->toBe([]);
});

it('finds a blood drive of the facility or one it partners on, by venue or address, and no other (R8.3, R5.3)', function (): void {
    $own = BloodDrive::factory()->create(['headed_by_verified_bsf' => $this->bank->id, 'venue_name' => 'Cogon Plaza Drive', 'created_by' => $this->staff->id]);
    BloodDrive::factory()->create(['headed_by_verified_bsf' => $this->peer->id, 'venue_name' => 'Cogon Gym Drive', 'created_by' => $this->peerStaff->id]);

    expect(searched('cogon'))->toBe(['drives' => ['Cogon Plaza Drive']])
        ->and(searchedUrls('plaza', 'drives'))->toBe([BloodDriveResource::getUrl('view', ['record' => $own])])
        ->and(searched('rizal st'))->toBe(['drives' => ['Cogon Plaza Drive']]);
});

it('finds another facility by name or contact, opening Network Stock on it, and its own opening its profile; a suspended one is left out (R8.3, R3.7)', function (): void {
    BsfContact::factory()->create(['bsf_verified_id' => $this->peer->id, 'contact' => '+639171234567', 'kind' => 'PHONE_NUMBER']);
    BsfContact::factory()->create(['bsf_verified_id' => $this->third->id, 'contact' => 'blooddesk@baybay.example', 'kind' => 'EMAIL']);
    $suspended = T::facility('Maasin Annex');
    $suspended->update(['status' => BsfStatus::Suspended->value]);

    expect(searchedUrls('maasin', 'facilities'))->toBe([NetworkStock::getUrl(['facility' => $this->peer->id])])
        // However the number is written.
        ->and(searchedUrls('0917 123', 'facilities'))->toBe([NetworkStock::getUrl(['facility' => $this->peer->id])])
        ->and(searchedUrls('+63 917 123 4567', 'facilities'))->toBe([NetworkStock::getUrl(['facility' => $this->peer->id])])
        ->and(searchedUrls('blooddesk@', 'facilities'))->toBe([NetworkStock::getUrl(['facility' => $this->third->id])])
        ->and(searchedUrls('ormoc blood', 'facilities'))->toBe([EditFacilityProfile::getUrl()]);
});

it('finds an unverified facility by name, opening their list (R8.3, R5.2)', function (): void {
    T::unverifiedFacility('Outreach Clinic');

    expect(searched('outreach'))->toBe(['facilities' => ['Outreach Clinic']]);
});

it('answers the header with the groups it found, never caches them, and refuses a missing or oversized search (R8.3)', function (): void {
    T::request($this->bank, $this->staff);

    $ask = fn (array $input) => app(SearchController::class)(Request::create('/search', 'POST', $input), app(UniversalSearch::class));

    $response = $ask(['q' => 'requested patient']);

    expect($response->getData(true)['groups'][0])->toMatchArray(['key' => 'requests', 'label' => 'Our requests'])
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($ask(['q' => 'no such thing here'])->getData(true))->toBe(['groups' => []]);

    expect(fn () => $ask(['q' => '']))->toThrow(ValidationException::class)
        ->and(fn () => $ask(['q' => str_repeat('a', 101)]))->toThrow(ValidationException::class);
});

it('is reached only through the panel\'s authentication and device trust, and is rate limited (R8.3)', function (): void {
    $route = app('router')->getRoutes()->getByName('filament.facility.search');
    $middleware = $route->gatherMiddleware();

    expect($route->methods())->toContain('POST')
        ->and($middleware)->toContain(Authenticate::class)
        ->and($middleware)->toContain(VerifyDeviceTrust::class)
        ->and($middleware)->toContain('throttle:120,1');
});

it('opens Network Stock on the facility the address names, and ignores one it does not list (R8.3)', function (): void {
    $suspended = T::facility('Maasin Annex');
    $suspended->update(['status' => BsfStatus::Suspended->value]);

    expect(Livewire::withQueryParams(['facility' => (string) $this->peer->id])->test(NetworkStock::class)->instance()->openedFacility())->toBe($this->peer->id)
        ->and(Livewire::withQueryParams(['facility' => (string) $suspended->id])->test(NetworkStock::class)->instance()->openedFacility())->toBeNull()
        ->and(Livewire::withQueryParams(['facility' => '99999'])->test(NetworkStock::class)->instance()->openedFacility())->toBeNull()
        ->and(Livewire::withQueryParams(['facility' => 'x'])->test(NetworkStock::class)->instance()->openedFacility())->toBeNull();
});

it('opens a list with the search from the address, which is how See all leads to every match (R8.3)', function (): void {
    Livewire::withQueryParams(['search' => 'maria'])->test(ListBloodRequests::class)->assertSet('tableSearch', 'maria');
    Livewire::withQueryParams(['search' => 'cogon'])->test(ListBloodDrives::class)->assertSet('tableSearch', 'cogon');
    Livewire::withQueryParams(['search' => 'maasin'])->test(ListNetworkBloodRequests::class)->assertSet('tableSearch', 'maasin');
});

/*
| Step 2: the people. Donors by name only, and only the name; the facility's patients, physicians, other personnel and staff for its
| administrators; the staff also by their contacts.
*/

it('finds a donor by the start of a word of their name, shows the name and nothing more, and never by a contact (R8.3, R4.4)', function (): void {
    $maria = T::donor(T::profile('Santos', 'Maria Elena'));
    T::donor(T::profile('Reyes', 'Juan'));
    Contact::factory()->phoneNumber()->claimedBy(T::user($maria->profile)->id)->create(['contact' => '+639175550123']);

    $found = collect(app(UniversalSearch::class)->search('maria', Filament::auth()->user()->bsfStaffAccount))->firstWhere('key', 'donors');

    expect($found->results)->toHaveCount(1)
        ->and($found->results[0]->title)->toBe('MARIA ELENA SANTOS')
        ->and($found->results[0]->subtitle)->toBe('')
        ->and(searchedUrls('elena', 'donors'))->toHaveCount(1)
        ->and(searchedUrls('lena', 'donors'))->toBe([])
        // A donor is found by name only: not by a phone number or an email.
        ->and(searched('0917 555'))->not->toHaveKey('donors');
});

it('finds no donor for a blood station or a blocked profile (R8.3, R4.4, R2.2)', function (): void {
    $blocked = T::donor(T::profile('Blocked', 'Pedro'));
    $blocked->profile->update(['block_status' => ProfileBlockStatus::Blocked]);
    T::donor(T::profile('Santos', 'Maria'));

    expect(searched('pedro'))->not->toHaveKey('donors')
        ->and(searched('santos'))->toHaveKey('donors');

    $station = T::facility('Cogon Station', BsfKind::BloodStation);
    $stationStaff = T::staff(T::user(T::profile('Clerk', 'Station')), $station, 'ADMINISTRATOR');
    searchAs($this, $stationStaff, $station);

    expect(searched('santos'))->not->toHaveKey('donors');
});

it('finds the patients, physicians and other personnel of the facility for an administrator, each by its own list, and no other facility\'s (R8.3, R5.6, R3.8, R7.4)', function (): void {
    $patient = app(PatientDirectory::class)->fromLine($this->bank->id, 'Maria Dela Cruz', $this->staff, 'FEMALE', '1991-06-07');
    app(PatientDirectory::class)->fromLine($this->peer->id, 'Maria Dela Cruz Lim', $this->peerStaff);
    $doctor = FacilityPersonnel::factory()->named('Dr Ana Reyes')->physician()->create(['bsf_verified_id' => $this->bank->id, 'created_by' => $this->staff->id]);
    $nurse = FacilityPersonnel::factory()->named('Nurse Lagos')->create(['bsf_verified_id' => $this->bank->id, 'created_by' => $this->staff->id]);
    FacilityPersonnel::factory()->named('Nurse Lagos')->create(['bsf_verified_id' => $this->peer->id, 'created_by' => $this->peerStaff->id]);

    $found = collect(app(UniversalSearch::class)->search('maria cruz', Filament::auth()->user()->bsfStaffAccount))->firstWhere('key', 'patients');

    expect($found->results)->toHaveCount(1)
        ->and($found->results[0]->subtitle)->toBe('Female · 7 Jun 1991')
        ->and($found->results[0]->url)->toBe(PatientResource::getUrl('view', ['record' => $patient]))
        ->and(searchedUrls('ana', 'physicians'))->toBe([PhysicianResource::getUrl('view', ['record' => $doctor])])
        ->and(searchedUrls('lagos', 'personnel'))->toBe([FacilityPersonnelResource::getUrl('view', ['record' => $nurse])])
        ->and(searched('lagos'))->not->toHaveKey('physicians')
        ->and(searched('ana'))->not->toHaveKey('personnel');
});

it('says a blocked person is blocked, and gives plain staff no patient, physician or other personnel (R8.3, R5.6, R3.8)', function (): void {
    FacilityPersonnel::factory()->named('Nurse Lagos')->blocked()->create(['bsf_verified_id' => $this->bank->id, 'created_by' => $this->staff->id]);
    app(PatientDirectory::class)->fromLine($this->bank->id, 'Maria Santos', $this->staff);
    FacilityPersonnel::factory()->named('Dr Ana Reyes')->physician()->create(['bsf_verified_id' => $this->bank->id, 'created_by' => $this->staff->id]);

    $found = collect(app(UniversalSearch::class)->search('lagos', Filament::auth()->user()->bsfStaffAccount))->firstWhere('key', 'personnel');

    expect($found->results[0]->subtitle)->toBe('Other personnel · Blocked');

    $plain = T::staff(T::user(T::profile('Plain', 'Pat')), $this->bank, 'STAFF');
    searchAs($this, $plain, $this->bank);

    expect(searched('lagos'))->not->toHaveKey('personnel')
        ->and(searched('maria'))->not->toHaveKey('patients')
        ->and(searched('ana'))->not->toHaveKey('physicians');
});

it('finds the facility\'s own staff by name or contact, naming the contact that found them, and no one at another facility (R8.3, R1.18)', function (): void {
    $gus = T::user(T::profile('Tan', 'Gus'));
    T::staff($gus, $this->bank, 'STAFF');
    Contact::factory()->phoneNumber()->claimedBy($gus->id)->create(['contact' => '+639175550199']);
    $other = T::user(T::profile('Tan', 'Ben'));
    T::staff($other, $this->peer, 'STAFF');
    Contact::factory()->phoneNumber()->claimedBy($other->id)->create(['contact' => '+639175550188']);

    $byName = collect(app(UniversalSearch::class)->search('tan', Filament::auth()->user()->bsfStaffAccount))->firstWhere('key', 'staff');
    $byPhone = collect(app(UniversalSearch::class)->search('0917 555 0199', Filament::auth()->user()->bsfStaffAccount))->firstWhere('key', 'staff');

    expect(collect($byName->results)->map->title->all())->toBe(['GUS TAN'])
        ->and($byName->results[0]->subtitle)->toBe('Staff')
        ->and(collect($byPhone->results)->map->title->all())->toBe(['GUS TAN'])
        ->and($byPhone->results[0]->subtitle)->toBe('Staff · +639175550199')
        ->and(searched('0917 555 0188'))->not->toHaveKey('staff');
});

it('offers See all on a list of people, with the search filled in, when there are more than five (R8.3)', function (): void {
    foreach (range(1, 6) as $number) {
        T::donor(T::profile('Dela Cruz', 'Maria'.$number));
    }

    $found = collect(app(UniversalSearch::class)->search('dela cruz', Filament::auth()->user()->bsfStaffAccount))->firstWhere('key', 'donors');

    expect($found->results)->toHaveCount(5)
        ->and($found->seeAllUrl)->toBe(DonorResource::getUrl('index', ['search' => 'dela cruz']));
});

it('draws the search box in the header for facility staff, asking the facility Search route (R8.3)', function (): void {
    $html = view('filament.hooks.universal-search-bar')->render();

    expect($html)->toContain('universalSearch')
        // The address is written into the page as script text, with its slashes escaped.
        ->and($html)->toContain(str_replace('/', '\/', route('filament.facility.search', ['tenant' => $this->bank])));

    // Every group the search can answer with has the icon of its sidebar item drawn in the page, or its results would show a blank tile.
    foreach (['requests', 'network_requests', 'units', 'inbound_batches', 'outbound_batches', 'drives', 'donors', 'patients', 'physicians', 'personnel', 'staff', 'facilities'] as $group) {
        expect($html)->toContain('data-icon="'.$group.'"');
    }
});
