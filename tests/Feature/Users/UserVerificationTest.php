<?php

use App\Actions\ReleaseContactAction;
use App\Models\Contact;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;

/**
 * R1.21: a person is verified when they hold at least one verified contact, and the stored
 * status only mirrors that, recalculated whenever a contact's verification or owner changes.
 */
beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
});

function uvContact(User $user, string $value, bool $verified): Contact
{
    return Contact::create(['contact' => $value, 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'verified_at' => $verified ? now() : null, 'created_at' => now()]);
}

it('makes a person verified when a contact of theirs is verified, and sets the time once (R1.21)', function (): void {
    $user = User::factory()->create(['status' => 'UNVERIFIED', 'verified_at' => null]);
    $contact = uvContact($user, 'a@example.com', false);

    expect($user->fresh()->status->value)->toBe('UNVERIFIED');

    $contact->update(['verified_at' => now()]);
    $firstVerifiedAt = $user->fresh()->verified_at;

    expect($user->fresh()->status->value)->toBe('VERIFIED')
        ->and($firstVerifiedAt)->not->toBeNull();

    // Another contact verified later does not move it.
    $this->travel(1)->hours();
    uvContact($user, 'b@example.com', true);

    expect($user->fresh()->verified_at->equalTo($firstVerifiedAt))->toBeTrue();
});

it('keeps a person verified while another verified contact remains, and unverifies the last one gone (R1.21)', function (): void {
    $user = User::factory()->create();
    $first = uvContact($user, 'a@example.com', true);
    $second = uvContact($user, 'b@example.com', true);
    $admin = User::factory()->withAppAdmin()->create();

    app(ReleaseContactAction::class)->handle($first, 'recycled', $admin);
    expect($user->fresh()->status->value)->toBe('VERIFIED');

    app(ReleaseContactAction::class)->handle($second, 'recycled', $admin);
    expect($user->fresh()->status->value)->toBe('UNVERIFIED')
        ->and($user->fresh()->verified_at)->toBeNull();
});

it('updates the previous owner when a contact changes hands (R1.21)', function (): void {
    $old = User::factory()->create();
    $new = User::factory()->create(['status' => 'UNVERIFIED', 'verified_at' => null]);
    $contact = uvContact($old, 'moving@example.com', true);

    expect($old->fresh()->status->value)->toBe('VERIFIED');

    $contact->update(['claiming_user_id' => $new->id, 'verified_at' => now()]);

    expect($old->fresh()->status->value)->toBe('UNVERIFIED')
        ->and($new->fresh()->status->value)->toBe('VERIFIED');
});

it('unverifies a person whose only verified contact is deleted (R1.21)', function (): void {
    $user = User::factory()->create();
    $contact = uvContact($user, 'gone@example.com', true);

    $contact->delete();

    expect($user->fresh()->status->value)->toBe('UNVERIFIED');
});

it('does nothing for a contact nobody claims (R1.21)', function (): void {
    $contact = Contact::create(['contact' => 'free@example.com', 'kind' => 'EMAIL', 'created_at' => now()]);

    expect($contact->exists)->toBeTrue();
});
