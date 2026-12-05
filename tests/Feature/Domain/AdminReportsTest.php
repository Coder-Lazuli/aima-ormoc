<?php

use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Enums\ContactKind;
use App\Filament\Resources\Users\Accounts\AccountResource;
use App\Filament\Resources\Users\Accounts\AccountTabs;
use App\Models\Audit;
use App\Models\AuditActionType;
use App\Models\Contact;
use App\Models\DonorAccount;
use App\Models\User;
use App\Services\Reports\AdminReports;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Tests\Support\BloodUnitFixtures as T;

/*
| R7.9, R7.3, R7.4 - the app administrator's reports: accounts, facilities and audit activity as counts. The account queues
| are the Users list's own; an audit report reads counts of types and categories and never an entry's actor, subject or
| text; and nothing names a person or a facility.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->admin = User::factory()->withAppAdmin()->create(['profile_id' => T::profile('Admin', 'App')->id]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs($this->admin);

    $this->reports = app(AdminReports::class);
    $this->from = Carbon::parse('2026-03-01');
    $this->to = Carbon::parse('2026-03-31');
});

function adminReportAudit(string $code, string $when, array $overrides = []): void
{
    Audit::create(array_merge([
        'action_id' => AuditActionType::query()->where('code', $code)->value('id'),
        'created_at' => $when,
    ], $overrides));
}

function adminReportCount(array $report, string $label): int
{
    return collect($report['summary'])->firstWhere('label', $label)['count'];
}

it('counts the queues of the Users list through its own tabs, and accounts by access (R7.9, R1.18)', function (): void {
    $pending = T::user(T::profile('Pending'));
    $pending->update(['activation_pending' => true]);
    Contact::create(['contact' => 'pending@example.test', 'kind' => ContactKind::Email->value, 'claiming_user_id' => $pending->id]);

    T::user(T::profile('NoContact'));

    $suspended = T::user(T::profile('Suspended'));
    Contact::create(['contact' => 'suspended@example.test', 'kind' => ContactKind::Email->value, 'claiming_user_id' => $suspended->id]);
    DonorAccount::factory()->create(['user_id' => $suspended->id, 'active_status' => 'SUSPENDED']);

    $blocked = T::user(T::profile('Blocked'));
    $blocked->profile->update(['block_status' => 'BLOCKED']);

    $report = $this->reports->accounts($this->admin, $this->from, $this->to);
    $tabs = AccountTabs::forActor($this->admin);

    $expected = fn (string $tab): int => $tabs[$tab]->modifyQuery(AccountResource::getEloquentQuery())->count();

    expect(adminReportCount($report, 'Awaiting activation'))->toBe(1)->toBe($expected('pending'))
        ->and(adminReportCount($report, 'With no contact'))->toBe($expected('no_contact'))
        ->and(adminReportCount($report, 'With a suspended account'))->toBe(1)->toBe($expected('suspended'))
        ->and(adminReportCount($report, 'Blocked profiles'))->toBe(1)->toBe($expected('blocked'))
        ->and(adminReportCount($report, 'People with an account'))->toBe(User::query()->count());

    $access = collect($report['tables'][0]['rows'])->keyBy(0);

    // Active, deactivated, suspended, total.
    expect($access['Donor accounts'])->toBe(['Donor accounts', 0, 0, 1, 1])
        ->and($access['App administrators'])->toBe(['App administrators', 1, 0, 0, 1]);
});

it('counts what changed in the range by when it happened, a first password only as an activation (R7.9)', function (): void {
    $inRange = fn (string $day) => "2026-03-{$day} 10:00:00";

    T::user(T::profile('NewInRange'))->forceFill(['created_at' => $inRange('10')])->save();
    T::user(T::profile('NewBefore'))->forceFill(['created_at' => '2026-02-10 10:00:00'])->save();

    adminReportAudit('PASSWORD_RESET_COMPLETED', $inRange('11'), ['details' => ['first_password' => true]]);
    adminReportAudit('PASSWORD_RESET_COMPLETED', $inRange('12'), ['details' => ['first_password' => false]]);
    adminReportAudit('PASSWORD_RESET_COMPLETED', '2026-02-11 10:00:00', ['details' => ['first_password' => true]]);
    adminReportAudit('PROFILE_BLOCKED', $inRange('13'));
    adminReportAudit('PROFILE_UNBLOCKED', $inRange('14'));
    adminReportAudit('DONOR_ACCOUNT_SUSPENDED', $inRange('15'));
    adminReportAudit('BSF_STAFF_ACCOUNT_SUSPENDED', $inRange('16'));
    adminReportAudit('APP_ADMIN_ACCOUNT_SUSPENDED', $inRange('17'));
    adminReportAudit('DONOR_ACCOUNT_REACTIVATED', $inRange('18'));

    $report = $this->reports->accounts($this->admin, $this->from, $this->to);

    expect(adminReportCount($report, 'Accounts created in the range'))->toBe(1)
        ->and(adminReportCount($report, 'Accounts activated'))->toBe(1)
        ->and(adminReportCount($report, 'Profiles blocked'))->toBe(1)
        ->and(adminReportCount($report, 'Profiles unblocked'))->toBe(1)
        ->and(adminReportCount($report, 'Accounts suspended'))->toBe(3)
        ->and(adminReportCount($report, 'Accounts reactivated'))->toBe(1);
});

it('counts verified facilities by kind and status, outside facilities waiting, and the range\'s changes (R7.9)', function (): void {
    T::facility('Bank One');
    $suspended = T::facility('Bank Two');
    $suspended->update(['status' => BsfStatus::Suspended->value]);
    T::facility('Station One', BsfKind::BloodStation);
    T::unverifiedFacility('Outreach Station');

    adminReportAudit('FACILITY_SUSPENDED', '2026-03-05 10:00:00');
    adminReportAudit('FACILITY_REACTIVATED', '2026-03-06 10:00:00');
    adminReportAudit('FACILITY_DECOMMISSION_FINISHED', '2026-03-07 10:00:00');
    adminReportAudit('FACILITY_SUSPENDED', '2026-02-05 10:00:00');

    $report = $this->reports->facilities($this->from, $this->to);
    $rows = collect($report['tables'][0]['rows'])->keyBy(0);

    // Active, suspended, decommissioned, total.
    expect($rows['Blood Bank'])->toBe(['Blood Bank', 1, 1, 0, 2])
        ->and($rows['Blood Station'])->toBe(['Blood Station', 1, 0, 0, 1])
        ->and(adminReportCount($report, 'Outside facilities waiting to be verified'))->toBe(1)
        ->and(adminReportCount($report, 'Facilities suspended'))->toBe(1)
        ->and(adminReportCount($report, 'Facilities reactivated'))->toBe(1)
        ->and(adminReportCount($report, 'Facilities decommissioned'))->toBe(1);
});

it('counts audit events by category, action type and period, by day then by month, and reads no entry text (R7.9, R7.3)', function (): void {
    adminReportAudit('PASSWORD_CHANGED', '2026-03-02 10:00:00', ['description' => 'Santos, Maria changed her password', 'details' => ['note' => 'secret detail']]);
    adminReportAudit('PASSWORD_CHANGED', '2026-03-02 11:00:00');
    adminReportAudit('FACILITY_CREATED', '2026-03-09 10:00:00');
    adminReportAudit('TERMS_ACCEPTED', '2026-02-20 10:00:00');

    $short = $this->reports->audit($this->from, $this->to);
    $tables = collect($short['tables'])->keyBy('title');

    expect(adminReportCount($short, 'Events recorded'))->toBe(3)
        ->and(adminReportCount($short, 'Security events'))->toBe(2)
        ->and($tables['Events by category']['totals'])->toBe(['Total', 3])
        ->and($tables['Events by action type']['rows'][0][2])->toBe(2)
        ->and($tables->has('Events by day'))->toBeTrue()
        ->and(collect($tables['Events by day']['rows'])->firstWhere(0, 'Mar 2, 2026')[1])->toBe(2)
        ->and(json_encode($short))->not->toContain('Santos')->not->toContain('secret detail');

    $long = $this->reports->audit(Carbon::parse('2026-01-01'), Carbon::parse('2026-03-31'));
    $months = collect($long['tables'])->keyBy('title')['Events by month']['rows'];

    expect(array_column($months, 0))->toBe(['January 2026', 'February 2026', 'March 2026'])
        ->and(array_column($months, 1))->toBe([0, 1, 3]);
});
