<?php

use App\Enums\AccountRole;
use App\Filament\Resources\Audit\AuditResource;
use App\Filament\Resources\Audit\Pages\ListAudits;
use App\Filament\Resources\Audit\Pages\ViewAudit;
use App\Models\Audit;
use App\Models\AuditActionType;
use App\Models\Profile;
use App\Models\User;
use App\Support\AuditMasking;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {

    (new AuditActionTypeSeeder)->run();
});
function makeAdminWithProfile(string $firstName, string $lastName): User
{
    $profile = Profile::factory()->create([
        'first_name' => $firstName,
        'last_name' => $lastName,
    ]);

    $user = User::factory()->create([
        'password' => bcrypt('password'),
        'profile_id' => $profile->id,
    ]);

    return $user;
}

it('resolves the subject user name in subjectSummary when the profile exists', function (): void {
    $admin = makeAdminWithProfile('Admin', 'User');
    $subject = makeAdminWithProfile('Jane', 'Doe');

    $audit = Audit::create([
        'actor_id' => $admin->id,
        'actor_role' => AccountRole::AppAdministrator,
        'is_system' => false,
        'subject_type' => 'users',
        'subject_id' => $subject->id,
        'action_id' => AuditActionType::where('code', 'PROFILE_BLOCKED')->first()->id,
    ]);

    $audit->load('subjectUser');

    expect($audit->subjectSummary())->toBe('JANE DOE');
});

it('falls back to User #id in subjectSummary when the subject row no longer exists', function (): void {
    // Asserted against a subject_id with no matching users row rather than
    // "a user with no profile": users.profile_id is NOT NULL and UserFactory
    // always mints one, so a profile-less user is not a state this schema can
    // hold. The branch under test is the unresolvable one either way.
    $admin = makeAdminWithProfile('Admin', 'User');

    $audit = Audit::create([
        'actor_id' => $admin->id,
        'actor_role' => AccountRole::AppAdministrator,
        'subject_type' => 'users',
        'subject_id' => 999999,
        'action_id' => AuditActionType::where('code', 'PROFILE_BLOCKED')->first()->id,
    ]);

    $audit->load('subjectUser');

    expect($audit->subjectSummary())->toBe('User #999999');
});

it('renders the audit list and detail pages for an app admin', function (): void {
    $admin = makeAdminWithProfile('Admin', 'User');
    Auth::login($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $audit = Audit::create([
        'actor_id' => $admin->id,
        'actor_role' => AccountRole::AppAdministrator,
        'subject_type' => 'users',
        'subject_id' => $admin->id,
        'action_id' => AuditActionType::where('code', 'CONTACT_RELEASED')->first()->id,
        'description' => 'Released for recovery',
    ]);

    Livewire::test(ListAudits::class)->assertOk();
    Livewire::test(ViewAudit::class, ['record' => $audit->id])->assertOk();
});

it('loads actor profiles in a batch as audit rows increase', function (): void {
    $admin = makeAdminWithProfile('Admin', 'User');
    Auth::login($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $createAudit = fn (): Audit => Audit::create([
        'actor_id' => $admin->id,
        'actor_role' => AccountRole::AppAdministrator,
        'action_id' => AuditActionType::where('code', 'CONTACT_RELEASED')->first()->id,
    ]);

    $createAudit();

    $renderQueryCount = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();

        Livewire::test(ListAudits::class)->assertOk();

        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queryCount;
    };

    $renderQueryCount();
    $before = $renderQueryCount();

    $createAudit();
    $createAudit();

    $after = $renderQueryCount();

    expect($after)->toBe($before);
});

it('keeps the record title free of the maskable description', function (): void {
    $admin = makeAdminWithProfile('Admin', 'User');
    $subject = makeAdminWithProfile('Jane', 'Doe');

    $audit = Audit::create([
        'actor_id' => $admin->id,
        'actor_role' => AccountRole::AppAdministrator,
        'subject_type' => 'users',
        'subject_id' => $subject->id,
        'action_id' => AuditActionType::where('code', 'PROFILE_BLOCKED')->first()->id,
        'description' => 'Blocked profile Jane Doe - a title must never leak this',
    ]);

    $audit->load(['action', 'subjectUser']);

    expect(AuditResource::getRecordTitle($audit))
        ->toBe("Audit #{$audit->id}")
        ->and($audit->description)
        ->not->toBe(AuditResource::getRecordTitle($audit));
});

it('renders the subject with the masked description below it in one column', function (): void {
    $admin = makeAdminWithProfile('Admin', 'User');
    $subject = makeAdminWithProfile('Jane', 'Doe');
    Auth::login($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $audit = Audit::create([
        'actor_id' => $admin->id,
        'actor_role' => AccountRole::AppAdministrator,
        'subject_type' => 'users',
        'subject_id' => $subject->id,
        'action_id' => AuditActionType::where('code', 'PROFILE_BLOCKED')->first()->id,
        'description' => 'Blocked profile Jane Doe for rule violation',
    ]);

    Livewire::test(ListAudits::class)
        ->assertTableColumnExists('subject')
        ->assertTableColumnDoesNotExist('description')
        ->assertTableColumnStateSet('subject', 'JANE DOE', $audit)
        ->assertTableColumnHasDescription('subject', AuditMasking::PLACEHOLDER, $audit)
        ->assertTableColumnDoesNotHaveDescription('subject', 'Blocked profile Jane Doe for rule violation', $audit);
});
