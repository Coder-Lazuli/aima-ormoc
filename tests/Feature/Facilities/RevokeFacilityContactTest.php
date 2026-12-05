<?php

use App\Actions\RevokeFacilityContactAction;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\ViewBsfVerified;
use App\Filament\Resources\BloodServiceFacilities\Verified\RelationManagers\ContactsRelationManager;
use App\Models\Audit;
use App\Models\BsfContact;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
 * R3.7 — an app admin lists the public contacts of every verified facility and revokes any of
 * them with a reason in their own words; the facility's administrators are told.
 */

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->bankAdmin = T::user(T::profile('Admin', 'Bank'));
    $this->bankAdminStaff = T::staff($this->bankAdmin, $this->bank, 'ADMINISTRATOR');

    $this->bankStaff = T::user(T::profile('Plain', 'Staff'));
    T::staff($this->bankStaff, $this->bank, 'STAFF');

    $this->contact = BsfContact::factory()->for($this->bank, 'facility')->create(['contact' => 'bank@example.org']);

    $this->appAdmin = User::factory()->withAppAdmin()->create();
    $this->actingAs($this->appAdmin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('revokes a contact with a reason: deletes it, audits it and tells the facility administrators (R3.7)', function (): void {
    app(RevokeFacilityContactAction::class)->handle($this->contact, $this->appAdmin, '  No longer ours  ');

    $audit = Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'FACILITY_CONTACT_REMOVED'))->firstOrFail();
    $notification = Notification::query()->firstOrFail();

    expect(BsfContact::count())->toBe(0)
        ->and($audit->subject_id)->toBe($this->bank->bsf_id)
        ->and($audit->actor_id)->toBe($this->appAdmin->id)
        ->and($audit->details)->toEqual(['contact' => 'bank@example.org', 'kind' => 'EMAIL', 'by' => 'app_admin', 'reason' => 'No longer ours'])
        ->and($notification->type()->value('code'))->toBe('FACILITY_CONTACT_REVOKED')
        ->and($notification->notification['reason'])->toBe('No longer ours')
        ->and(NotificationAudience::query()->pluck('user_id')->all())->toBe([$this->bankAdmin->id]);
});

it('requires a reason (R3.7)', function (): void {
    expect(fn () => app(RevokeFacilityContactAction::class)->handle($this->contact, $this->appAdmin, '   '))
        ->toThrow(ValidationException::class);

    expect(BsfContact::count())->toBe(1);
});

it('refuses anyone who is not an active app admin (R3.7)', function (): void {
    expect(fn () => app(RevokeFacilityContactAction::class)->handle($this->contact, $this->bankAdmin, 'x'))
        ->toThrow(AuthorizationException::class);

    $suspended = User::factory()->withAppAdmin()->create();
    $suspended->appAdminAccount->update(['suspended' => true]);

    expect(fn () => app(RevokeFacilityContactAction::class)->handle($this->contact, $suspended, 'x'))
        ->toThrow(AuthorizationException::class)
        ->and(BsfContact::count())->toBe(1);
});

it('lists a facility\'s contacts on its View page and revokes one (R3.7)', function (): void {
    $other = T::facility('Other Bank');
    $second = BsfContact::factory()->for($other, 'facility')->create(['contact' => 'other@example.org']);

    Livewire::test(ContactsRelationManager::class, ['ownerRecord' => $this->bank, 'pageClass' => ViewBsfVerified::class])
        ->assertCanSeeTableRecords([$this->contact])
        ->assertCanNotSeeTableRecords([$second])
        ->assertSee('shown to the public')
        ->callTableAction('revoke', $this->contact, ['reason' => 'Dispute'])
        ->assertNotified('Contact revoked');

    expect(BsfContact::pluck('contact')->all())->toBe(['other@example.org']);
});

it('does not show the contacts to facility staff (R3.7)', function (): void {
    $this->actingAs($this->bankAdmin);

    expect(ContactsRelationManager::canViewForRecord($this->bank, ViewBsfVerified::class))->toBeFalse();
});
