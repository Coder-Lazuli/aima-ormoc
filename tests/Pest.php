<?php

use App\Enums\PersonnelKind;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Services\FacilityPersonnelDirectory;
use App\Services\PatientDirectory;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Actions\Action;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". However, if your tests
| need to bind a different classes or traits, do so here.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

// A seeder copies files to the public disk (the facility logos, B65); tests keep them off the real one.
pest()->beforeEach(fn () => Storage::fake('public'))->in('Feature/Seeding');

/*
|--------------------------------------------------------------------------
| Reference data
|--------------------------------------------------------------------------
|
| Audit action types and notification types are lookup data the migrations
| create the table for but do not populate. Almost every Feature test writes an
| audit row or a notification, so they are seeded for the whole suite rather
| than re-seeded per file. A test that needs a type absent from the seeders,
| or one that asserts on the seeders themselves, still works - it simply adds
| or overrides its own row.
|
*/

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();
});

/*
|--------------------------------------------------------------------------
| Disabled, with a reason (B92)
|--------------------------------------------------------------------------
|
| An action that cannot be done now is shown disabled with the reason on hover, and is hidden only when it is never
| the viewer's (decisions.md). These assert the state, never the wording: the action is there, off, and says something.
|
*/

Testable::macro('assertActionDisabledWithReason', function (mixed $action): Testable {
    return $this->assertActionVisible($action)
        ->assertActionDisabled($action)
        ->assertActionExists($action, fn (Action $found): bool => filled($found->getTooltip()));
});

Testable::macro('assertTableActionDisabledWithReason', function (string $action, mixed $record): Testable {
    return $this->assertTableActionVisible($action, $record)
        ->assertTableActionDisabled($action, $record)
        ->assertTableActionExists($action, fn (Action $found): bool => filled($found->getTooltip()), $record);
});

/*
|--------------------------------------------------------------------------
| People on a facility's lists (B166)
|--------------------------------------------------------------------------
|
| A donation step or a blood request names a person chosen from the facility's list, so a test that needs somebody to have done a
| step first puts them there. `ppl('Dr Examiner')` is that person, written as one line, as the choice an action takes; the facility
| is the one the test is working in.
|
*/

function ppl(string $line, bool $physician = false, ?int $facilityId = null): string
{
    $test = test();
    $facilityId ??= isset($test->bank) ? (int) $test->bank->getKey() : (int) BsfVerified::query()->orderBy('id')->value('id');

    $recorder = BsfStaffAccount::query()->where('bsf_verified_id', $facilityId)->orderBy('created_at')->firstOrFail();
    $kind = $physician ? PersonnelKind::Physician : PersonnelKind::Other;
    $person = app(FacilityPersonnelDirectory::class)->fromLine($facilityId, $line, $recorder, $kind);

    if ($physician && ! $person->isPhysician()) {
        $person->update(['kind' => $kind->value]);
    }

    return 'p:'.$person->getKey();
}

/*
| A blood request names a patient chosen from the facility's list (R5.6, B166). `ppat('Maria Dela Cruz')` is that patient, written as
| one line with a usual sex and birthdate, as the choice an action takes; the facility is the one the test is working in.
*/

function ppat(string $line = 'Maria Dela Cruz', ?int $facilityId = null, string $sex = 'MALE', string $birthdate = '1990-01-01'): string
{
    $test = test();
    $facilityId ??= isset($test->bank) ? (int) $test->bank->getKey() : (int) BsfVerified::query()->orderBy('id')->value('id');

    $recorder = BsfStaffAccount::query()->where('bsf_verified_id', $facilityId)->orderBy('created_at')->firstOrFail();

    return (string) app(PatientDirectory::class)->fromLine($facilityId, $line, $recorder, $sex, $birthdate)->getKey();
}
