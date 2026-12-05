<?php

use App\Enums\AccountRole;
use App\Filament\Facility\Resources\Audits\Pages\ViewFacilityAudit;
use App\Filament\Resources\Audit\Pages\ViewAudit;
use App\Jobs\DeliverNotificationContact;
use App\Models\Audit;
use App\Models\AuditActionType;
use App\Models\BsfStaffAccount;
use App\Models\UnmaskRequest;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->admin = User::factory()->withAppAdmin()->create(['status' => 'VERIFIED']);
    $this->actingAs($this->admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function auditEventViewRecord(User $actor, array $attributes = []): Audit
{
    return Audit::create([
        'actor_id' => $actor->id,
        'actor_role' => AccountRole::AppAdministrator,
        'subject_type' => 'users',
        'subject_id' => $actor->id,
        'action_id' => AuditActionType::where('code', 'PROFILE_UPDATED')->firstOrFail()->id,
        'description' => 'Narrative sentinel for audit event',
        ...$attributes,
    ]);
}

it('leads with summary then narrative and changes before reference context', function (): void {
    $details = ['changes' => [
        'birthdate' => ['old' => '1990-01-01', 'new' => '1991-02-02'],
        'photo' => ['from' => 'none', 'to' => 'added'],
        'display_name' => ['Former name', 'New name'],
    ], 'reason' => 'Correction sentinel'];
    $audit = auditEventViewRecord($this->admin, ['details' => $details]);

    Livewire::test(ViewAudit::class, ['record' => $audit->id])
        ->assertSeeInOrder(['Event details', 'Narrative sentinel for audit event', 'Before', 'After', '1990-01-01', '1991-02-02', 'Details', 'Correction sentinel', 'Context', 'Subject', 'Actor'])
        ->assertDontSee('whitespace-pre-wrap', escape: false)
        ->assertSee('none')->assertSee('added')
        ->assertSee('Former name')->assertSee('New name');

    expect($audit->fresh()->details)->toEqual($details);
});

it('preserves intentional narrative and change line breaks without preserving template whitespace', function (): void {
    $audit = auditEventViewRecord($this->admin, [
        'description' => "First narrative line\nSecond narrative line",
        'details' => ['changes' => ['note' => ['old' => "Old first\nOld second", 'new' => '<script>layoutSentinel()</script>']]],
    ]);

    Livewire::test(ViewAudit::class, ['record' => $audit->id])
        ->assertSee("First narrative line<br />\nSecond narrative line", escape: false)
        ->assertSee("Old first<br />\nOld second", escape: false)
        ->assertSee('<script>layoutSentinel()</script>')
        ->assertDontSee('<script>layoutSentinel()</script>', escape: false)
        ->assertDontSee('whitespace-pre-wrap', escape: false);
});

it('hides empty blocks and preserves malformed changes and falsey values safely', function (): void {
    $audit = auditEventViewRecord($this->admin, ['details' => []]);
    Livewire::test(ViewAudit::class, ['record' => $audit->id])
        ->assertDontSee('Before')->assertDontSee('After')->assertDontSee('Details');

    $audit->update(['details' => ['changes' => ['malformed' => ['unexpected' => 'kept-sentinel']], 'flag' => false, 'zero' => 0, 'empty' => '', 'nothing' => null, 'script' => '<script>auditSentinel()</script>']]);
    Livewire::test(ViewAudit::class, ['record' => $audit->id])
        ->assertSee('kept-sentinel')->assertSee('false')->assertSee('0')->assertSee('null')->assertSee('""')
        ->assertDontSee('Before')
        ->assertSee('<script>auditSentinel()</script>')
        ->assertDontSee('<script>auditSentinel()</script>', escape: false);
});

it('renders remaining details as native repeatable rows with visible column headings', function (): void {
    $audit = auditEventViewRecord($this->admin, ['details' => ['verified' => true]]);

    $page = Livewire::test(ViewAudit::class, ['record' => $audit->id])
        ->assertSee('Details')->assertSee('Verified')->assertSee('true')
        ->assertSee('fi-in-table-repeatable', escape: false)
        ->assertDontSee('fi-fdw-details', escape: false)
        ->assertDontSee('fi-in-key-value', escape: false);

    preg_match_all('/<th\b[^>]*>(.*?)<\/th>/s', $page->html(), $headers);
    expect($headers[1])->toHaveCount(2);
    foreach ($headers[1] as $header) {
        expect($header)->not->toContain('fi-sr-only');
    }
    expect(array_map(fn (string $header): string => trim(strip_tags($header)), $headers[1]))->toBe(['Field', 'Value']);
});

it('rechecks masking when remaining details refresh after temporary access expires', function (): void {
    $subject = User::factory()->create();
    $audit = auditEventViewRecord($this->admin, ['subject_id' => $subject->id, 'details' => ['reason' => 'private-widget-sentinel-492']]);
    UnmaskRequest::create([
        'audit_id' => $audit->id,
        'requested_by' => $this->admin->appAdminAccount->id,
        'justification' => 'Review case 492',
        'requested_at' => now(),
        'expires_at' => now()->addMinutes(15),
    ]);

    $widget = Livewire::test(ViewAudit::class, ['record' => $audit->id])
        ->assertSee('private-widget-sentinel-492');

    $this->travel(16)->minutes();
    $widget->call('$refresh')->assertDontSee('private-widget-sentinel-492');
});

it('refuses audit details outside facility visibility', function (): void {
    $audit = auditEventViewRecord($this->admin, ['details' => ['reason' => 'private-outside-widget-sentinel']]);
    $staff = BsfStaffAccount::factory()->administrator()->create();
    $this->actingAs($staff->user, 'facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($staff->bsfVerified);

    // Livewire answers a record the query does not return with a 404 response instead of rethrowing it.
    Livewire::test(ViewFacilityAudit::class, ['record' => $audit->id])->assertNotFound();
});

it('masks narrative and changes even for the actor and supports inline unmasking', function (): void {
    Queue::fake([DeliverNotificationContact::class]);
    $subject = User::factory()->create();
    $audit = auditEventViewRecord($this->admin, ['subject_id' => $subject->id, 'description' => 'private-narrative-492', 'details' => ['changes' => ['private-field-492' => ['old' => 'private-old-492', 'new' => 'private-new-492']]]]);
    $inline = TestAction::make('unmask')->schemaComponent('masked_evidence', schema: 'infolist');
    $page = Livewire::test(ViewAudit::class, ['record' => $audit->id])
        ->assertSee('Description and details are masked')
        ->assertDontSee('private-narrative-492')->assertDontSee('private-field-492')->assertDontSee('private-old-492')->assertDontSee('private-new-492')
        ->assertActionVisible($inline);

    $page->callAction($inline, ['justification' => ''])->assertHasActionErrors(['justification' => 'required']);
    $page->setActionData(['justification' => 'Review case 492'])->callMountedAction()
        ->assertHasNoActionErrors()->assertSee('private-narrative-492')->assertSee('private-new-492')
        ->assertDontSee('Description and details are masked');

    $this->travel(16)->minutes();
    $page->call('$refresh')->assertSee('Description and details are masked')->assertDontSee('private-new-492');
});

it('attributes system events and preserves falsey and structured change values', function (): void {
    $audit = auditEventViewRecord($this->admin, [
        'actor_id' => null,
        'actor_role' => null,
        'is_system' => true,
        'details' => ['changes' => [
            'active' => ['old' => true, 'new' => false],
            'count' => ['from' => 1, 'to' => 0],
            'removed' => ['old' => '<script>privateChangeSentinel()</script>', 'new' => null],
            'nested' => ['old' => ['value' => 'before-array-sentinel'], 'new' => ['value' => 'after-array-sentinel']],
        ]],
    ]);

    Livewire::test(ViewAudit::class, ['record' => $audit->id])
        ->assertSee('System')->assertSee('System-triggered')->assertDontSee('Actor unavailable')
        ->assertSee('Before')->assertSee('After')->assertSee('true')->assertSee('false')->assertSee('0')->assertSee('null')
        ->assertSee('before-array-sentinel')->assertSee('after-array-sentinel')
        ->assertDontSee('Details')
        ->assertSee('<script>privateChangeSentinel()</script>')
        ->assertDontSee('<script>privateChangeSentinel()</script>', escape: false);
});

it('shares the masked composition with facility staff without granting unmask access', function (): void {
    $staff = BsfStaffAccount::factory()->administrator()->create();
    $this->actingAs($staff->user, 'facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($staff->bsfVerified);
    $audit = auditEventViewRecord($staff->user, ['subject_id' => $this->admin->id, 'description' => 'facility-private-sentinel']);

    Livewire::test(ViewFacilityAudit::class, ['record' => $audit->id])
        ->assertSee('Event details')->assertSee('Context')->assertSee('Description and details are masked')
        ->assertDontSee('facility-private-sentinel')->assertDontSee('Unmask audit log');
});
