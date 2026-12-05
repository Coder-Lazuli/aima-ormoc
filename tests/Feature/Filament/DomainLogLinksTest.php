<?php

use App\Enums\BloodUnitStatus;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\BloodDrives\BloodDriveResource;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\DomainLogs\DomainLogLinks;
use App\Filament\Facility\Resources\DomainLogs\Pages\ListDomainLogs;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptResource;
use App\Models\BsfStaffAccount;
use App\Models\DomainLog;
use App\Services\DomainLogs\DomainLogQuery;
use App\Support\DomainLogSource;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| B62, R7.5 — the Domain Log's subject opens its record (a slot, its request), and a Request column names the request an
| entry is for and opens it only when the facility may, with no patient: the log holds no names.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->other = T::facility('Maasin Blood Bank');
    $this->adminUser = T::user(T::profile('Head', 'Bank'));
    $this->admin = T::staff($this->adminUser, $this->bank, 'ADMINISTRATOR');
    T::staff(T::user(T::profile('Other', 'Head')), $this->other, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->adminUser, 'facility');
    Filament::setTenant($this->bank);
});

function dllUnitRow(string $serial, $bank, BsfStaffAccount $staff, ?string $requestId = null): void
{
    DB::table('blood_unit_timeline')->insert([
        'blood_id' => $serial,
        'action' => 'STORED',
        'recorded_by' => $staff->id,
        'bsf_verified_id_at_time' => $bank->id,
        'request_id' => $requestId,
        'description' => 'Unit stored',
        'occured_at' => now()->subHour(),
        'created_at' => now()->subHour(),
    ]);
}

it('opens each entry\'s subject at its record, a slot and a request\'s own event at the request (B62, R7.5)', function (): void {
    $unit = T::unit($this->bank, $this->admin, BloodUnitStatus::Stored);
    dllUnitRow($unit->serial_number, $this->bank, $this->admin);

    $attemptId = DB::table('donation_attempts')->insertGetId([
        'donor_id' => T::donor(T::profile('Donor'))->id,
        'blood_bank_id' => $this->bank->id,
        'status' => DonationAttemptStatus::WaitingInterview->value,
        'created_by' => $this->admin->id,
        'updated_by' => $this->admin->id,
        'version' => 1,
    ]);
    DB::table('donation_attempt_timeline')->insert([
        'donation_attempt_id' => $attemptId,
        'action' => DonationAction::Applied->value,
        'description' => 'Applied',
        'recorded_by' => $this->admin->id,
        'occured_at' => now()->subHour(),
        'created_at' => now()->subHour(),
    ]);

    $request = T::request($this->bank, $this->admin);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD', RequestUnitStatus::Pending->value);
    $slot->timeline()->create(['action' => RequestUnitAction::RequestMade, 'recorded_by' => $this->admin->id, 'description' => 'Requested.', 'occured_at' => now()->subHour()]);
    $request->timeline()->create(['action' => RequestUnitAction::Published, 'recorded_by' => $this->admin->id, 'description' => 'Published to the network.', 'occured_at' => now()->subHour()]);

    $driveId = DB::table('blood_drives')->insertGetId([
        'venue_name' => 'City Hall', 'venue_latitude' => 11.0042, 'venue_longitude' => 124.6113,
        'complete_address' => 'City Hall, Ormoc City', 'start' => now()->addMonth(), 'end' => now()->addMonth()->addDay(),
        'headed_by_verified_bsf' => $this->bank->id, 'created_by' => $this->admin->id,
    ]);
    DB::table('blood_drive_timeline')->insert([
        'blood_drive_id' => $driveId, 'action' => 'CREATED', 'description' => 'Drive created',
        'recorded_by' => $this->admin->id, 'created_at' => now()->subHour(),
    ]);

    $urls = DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($this->bank->id), 'domain_logs')
        ->get()
        ->groupBy('source')
        ->map(fn ($rows) => $rows->map(fn (DomainLog $row): ?string => DomainLogLinks::subject($row))->sort()->values()->all());

    $requestUrl = BloodRequestResource::getUrl('view', ['record' => $request->getKey()]);

    expect($urls[DomainLogSource::BloodUnit->value])->toBe([BloodUnitResource::getUrl('view', ['record' => $unit->serial_number])])
        ->and($urls[DomainLogSource::DonationAttempt->value])->toBe([DonationAttemptResource::getUrl('view', ['record' => $attemptId])])
        ->and($urls[DomainLogSource::RequestUnit->value])->toBe([$requestUrl, $requestUrl])
        ->and($urls[DomainLogSource::BloodDrive->value])->toBe([BloodDriveResource::getUrl('view', ['record' => $driveId])]);
});

it('names a paper request in the Request column with no patient, and links only a request this facility may open (R5.2, R7.5, B62)', function (): void {
    $unverified = T::unverifiedFacility('Outreach Station');
    $paper = T::request($this->bank, $this->admin, forUnverifiedFacility: $unverified);
    $theirs = T::request($this->other, BsfStaffAccount::query()->where('bsf_verified_id', $this->other->id)->first());

    $unit = T::unit($this->bank, $this->admin, BloodUnitStatus::Stored);
    dllUnitRow($unit->serial_number, $this->bank, $this->admin, $paper->getKey());
    dllUnitRow($unit->serial_number, $this->bank, $this->admin, $theirs->getKey());

    Livewire::test(ListDomainLogs::class)
        ->assertSee('Outreach Station')
        ->assertDontSee('(patient')
        ->assertSeeHtml('href="'.BloodRequestResource::getUrl('view', ['record' => $paper->getKey()]).'"')
        // Another facility's unpublished request is named but not opened.
        ->assertDontSeeHtml('href="'.BloodRequestResource::getUrl('view', ['record' => $theirs->getKey()]).'"');
});
