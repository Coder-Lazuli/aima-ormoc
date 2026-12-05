<?php

use App\Actions\UnmaskAuditAction;
use App\Enums\AccountRole;
use App\Jobs\DeliverNotificationContact;
use App\Models\Audit;
use App\Models\AuditActionType;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\NotificationType;
use App\Models\Profile;
use App\Models\UnmaskRequest;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Queue::fake([DeliverNotificationContact::class]);

    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();
});
function adminWithProfile(string $firstName, string $lastName): User
{
    $profile = Profile::factory()->create([
        'first_name' => $firstName,
        'last_name' => $lastName,
    ]);

    // Only an app admin may request an unmask, so this actor is one. The
    // $plainUser fixture elsewhere in this file deliberately is not.
    $user = User::factory()->withAppAdmin()->create([
        'password' => bcrypt('password'),
        'profile_id' => $profile->id,
    ]);

    return $user;
}

function auditForMasking(): Audit
{
    return Audit::create([
        'actor_role' => AccountRole::AppAdministrator,
        'subject_type' => 'users',
        'subject_id' => 99,
        'action_id' => AuditActionType::where('code', 'CONTACT_CLAIMED')->first()->id,
        'description' => 'Personal detail embedded here',
    ]);
}

it('writes a 15-minute unmask request with the justification for an app admin', function (): void {
    $admin = adminWithProfile('Admin', 'One');
    Auth::login($admin);
    $audit = auditForMasking();

    $request = app(UnmaskAuditAction::class)->handle($audit, 'Case #A-104 review');

    expect(UnmaskRequest::count())->toBe(1)
        ->and($request->requested_by)->toBe($admin->appAdminAccount->id)
        ->and($request->justification)->toBe('Case #A-104 review')
        ->and($request->expires_at->timestamp - $request->requested_at->timestamp)->toBe(900);
});

it('requires a non-empty justification', function (): void {
    $admin = adminWithProfile('Admin', 'One');
    Auth::login($admin);
    $audit = auditForMasking();

    expect(fn () => app(UnmaskAuditAction::class)->handle($audit, '   '))
        ->toThrow(ValidationException::class)
        ->and(UnmaskRequest::count())->toBe(0);
});

it('only allows an app administrator to unmask', function (): void {
    $plainUser = User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    Auth::login($plainUser);
    $audit = auditForMasking();

    expect(fn () => app(UnmaskAuditAction::class)->handle($audit, 'Case review'))
        ->toThrow(ValidationException::class)
        ->and(UnmaskRequest::count())->toBe(0);
});

it('records the disclosure audit and notifies peer app administrators only', function (): void {
    $requester = adminWithProfile('Requester', 'One');
    $bystander = adminWithProfile('Bystander', 'Two');
    Auth::login($requester);
    $audit = auditForMasking();

    app(UnmaskAuditAction::class)->handle($audit, 'Case #A-104 review');

    $notification = Notification::query()->firstOrFail();
    $disclosure = Audit::query()
        ->where('action_id', AuditActionType::where('code', 'AUDIT_UNMASKED')->value('id'))
        ->firstOrFail();

    expect($notification->type()->is(NotificationType::where('code', 'UNMASK_REQUESTED')->first()))->toBeTrue()
        ->and($notification->notification)->toMatchArray([
            'audit_id' => $audit->id,
            'requested_by' => $requester->id,
        ])
        ->and($notification->notification)->not->toHaveKey('type')
        ->and(NotificationAudience::count())->toBe(1)
        ->and(NotificationAudience::where('user_id', $bystander->id)->first()->read)->toBeFalse()
        ->and(NotificationAudience::where('user_id', $requester->id)->exists())->toBeFalse()
        ->and($disclosure->actor_id)->toBe($requester->id)
        ->and($disclosure->subject_type)->toBe($audit->subject_type)
        ->and($disclosure->subject_id)->toBe($audit->subject_id)
        ->and($disclosure->details)->toMatchArray([
            'audit_id' => $audit->id,
            'justification' => 'Case #A-104 review',
        ]);
    Queue::assertPushed(
        DeliverNotificationContact::class,
        fn (DeliverNotificationContact $job): bool => $job->userId === $bystander->id
            && $job->notificationId === $notification->id
            && $job->afterCommit,
    );
});

it('keeps unmask request rows immutable once created', function (): void {
    $admin = adminWithProfile('Admin', 'One');
    Auth::login($admin);
    $audit = auditForMasking();

    $request = app(UnmaskAuditAction::class)->handle($audit, 'Case #A-104 review');

    expect(fn () => $request->update(['justification' => 'Changed']))->toThrow(LogicException::class)
        ->and(fn () => $request->delete())->toThrow(LogicException::class)
        ->and(UnmaskRequest::find($request->id)->justification)->toBe('Case #A-104 review');
});
