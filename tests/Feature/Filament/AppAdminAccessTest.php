<?php

use App\Actions\RegisterAccountAction;
use App\Enums\AccountRole;
use App\Filament\Resources\Users\Accounts\Pages\ViewAccount;
use App\Jobs\DeliverNotificationContact;
use App\Models\AppAdminAccount;
use App\Models\Audit;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * R3.5 on a person's details page (this replaced the separate Admin Accounts list): an app admin
 * gives App Administrator access with Add access, and suspends or reactivates it from the Access
 * section, each audited and the person told.
 */
beforeEach(function (): void {
    Queue::fake([DeliverNotificationContact::class]);

    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();

    $this->admin = User::factory()->withAppAdmin()->create(['password' => bcrypt('password')]);
    $this->actingAs($this->admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function adminAccess(string $name): TestAction
{
    return TestAction::make($name)->schemaComponent('app_admin_access', schema: 'infolist');
}

it('gives App Administrator access from Add access and records APP_ADMIN_ACCOUNT_CREATED (R3.5)', function (): void {
    $target = User::factory()->create();

    Livewire::test(ViewAccount::class, ['record' => $target->profile_id])
        ->callAction('addAccess', ['kind' => 'app_admin'])
        ->assertHasNoActionErrors();

    $account = AppAdminAccount::query()->where('user_id', $target->id)->firstOrFail();
    $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'APP_ADMIN_ACCOUNT_CREATED'))->firstOrFail();

    expect($account->suspended)->toBeFalse()
        ->and($audit->subject_id)->toBe($target->id)
        ->and($audit->actor_id)->toBe($this->admin->id)
        ->and(Notification::query()->count())->toBe(0);
});

it('refuses to give App Administrator access to someone who already holds it (R3.5)', function (): void {
    $already = User::factory()->withAppAdmin()->create();

    expect(fn () => app(RegisterAccountAction::class)->addAccess($already, ['app_admin' => true], $this->admin))
        ->toThrow(ValidationException::class, 'already holds');

    expect(AppAdminAccount::query()->where('user_id', $already->id)->count())->toBe(1);
});

it('does not let a suspended app admin give App Administrator access (R3.5)', function (): void {
    $suspended = User::factory()->withAppAdmin(suspended: true)->create();
    $target = User::factory()->create();

    expect(fn () => app(RegisterAccountAction::class)->addAccess($target, ['app_admin' => true], $suspended->fresh()))
        ->toThrow(AuthorizationException::class);

    expect(AppAdminAccount::query()->where('user_id', $target->id)->exists())->toBeFalse();
});

it('lets an app admin suspend another app admin, audited, and tells them (R3.5)', function (): void {
    $colleague = User::factory()->withAppAdmin()->create();
    $account = $colleague->appAdminAccount;

    Livewire::test(ViewAccount::class, ['record' => $colleague->profile_id])
        ->callAction(adminAccess('suspendAdminAccess'), ['reason' => ''])
        ->assertHasNoActionErrors();

    $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'APP_ADMIN_ACCOUNT_SUSPENDED'))->firstOrFail();
    $notification = Notification::query()->firstOrFail();
    $audience = NotificationAudience::query()->firstOrFail();

    expect($account->fresh()->suspended)->toBeTrue()
        ->and($audit->subject_id)->toBe($colleague->id)
        ->and($audit->details['from'])->toBe('ACTIVE')
        ->and($audit->details['to'])->toBe('SUSPENDED')
        ->and($notification->type()->value('code'))->toBe('APP_ADMIN_ACCOUNT_SUSPENDED')
        ->and($notification->notification)->toEqual(['app_admin_account_id' => $account->id, 'from' => 'ACTIVE', 'to' => 'SUSPENDED'])
        ->and($audience->user_id)->toBe($colleague->id)
        ->and($audience->role)->toBe(AccountRole::AppAdministrator);

    Queue::assertPushed(
        DeliverNotificationContact::class,
        fn (DeliverNotificationContact $job): bool => $job->notificationId === $notification->id && $job->userId === $colleague->id && $job->afterCommit,
    );
});

it('lets an app admin reactivate a suspended app admin, audited, and tells them (R3.5)', function (): void {
    $colleague = User::factory()->withAppAdmin(suspended: true)->create();

    Livewire::test(ViewAccount::class, ['record' => $colleague->profile_id])
        ->callAction(adminAccess('reactivateAdminAccess'), ['reason' => ''])
        ->assertHasNoActionErrors();

    $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'APP_ADMIN_ACCOUNT_REACTIVATED'))->firstOrFail();

    expect($colleague->appAdminAccount->fresh()->suspended)->toBeFalse()
        ->and($audit->subject_id)->toBe($colleague->id)
        ->and($audit->details['from'])->toBe('SUSPENDED')
        ->and($audit->details['to'])->toBe('ACTIVE')
        ->and(Notification::query()->firstOrFail()->type()->value('code'))->toBe('APP_ADMIN_ACCOUNT_REACTIVATED');
});

it('never audits a suspend of your own App Administrator access (R3.5)', function (): void {
    expect($this->admin->appAdminAccount->fresh()->suspended)->toBeFalse();

    Livewire::test(ViewAccount::class, ['record' => $this->admin->profile_id])
        ->assertActionDisabled(adminAccess('suspendAdminAccess'));

    expect(Audit::query()->count())->toBe(0);
});
