<?php

use App\Actions\ScrubAuditCopiesAction;
use App\Models\Audit;
use App\Models\AuditActionType;
use App\Models\User;
use Carbon\Carbon;

beforeEach(function (): void {
    AuditActionType::firstOrCreate(['code' => 'PROFILE_BLOCKED']);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function makeStaleAudit(DateTimeInterface $createdAt, ?User $actor = null): Audit
{
    // audits.actor_id is a real FK to users, so the actor has to exist.
    $actor ??= User::factory()->create();

    return Audit::create([
        'actor_id' => $actor->id,
        'action_id' => AuditActionType::query()->firstOrFail()->id,
        'subject_type' => 'profiles',
        'subject_id' => 1,
        'description' => 'Blocked profile with full name Jane M. Doe of contact jane@example.com',
        'details' => ['reason' => 'Abusive contact attempts', 'profile_id' => 1],
        'created_at' => $createdAt,
    ]);
}

it('anonymizes audit rows older than 10 years while keeping the row', function (): void {
    Carbon::setTestNow(Carbon::create(2026, 9, 16, 12, 0, 0));
    $actor = User::factory()->create();
    $old = makeStaleAudit(now()->subYears(10)->subMinute(), $actor);

    $this->artisan('audit:purge')->assertSuccessful();

    $old->refresh();
    expect($old->description)->toBeNull()
        ->and($old->details)->toBeNull()
        ->and($old->id)->not->toBeNull()
        ->and($old->actor_id)->toBe($actor->id)
        ->and((string) $old->subject_type)->toBe('profiles')
        ->and($old->subject_id)->toBe(1)
        ->and($old->created_at->year)->toBe(2016);
});

it('keeps audit rows newer than 10 years untouched', function (): void {
    Carbon::setTestNow(Carbon::create(2026, 9, 16, 12, 0, 0));
    $fresh = makeStaleAudit(now()->subYears(10)->addMinute());

    $this->artisan('audit:purge')->assertSuccessful();

    $fresh->refresh();
    expect($fresh->description)->not->toBeNull()
        ->and($fresh->details)->not->toBeNull();
});

it('does not touch audit rows that carry no identifying content', function (): void {
    Carbon::setTestNow(Carbon::create(2026, 9, 16, 12, 0, 0));
    $actionId = AuditActionType::query()->firstOrFail()->id;
    $bare = Audit::create([
        'action_id' => $actionId,
        'subject_type' => 'profiles',
        'subject_id' => 1,
        'description' => null,
        'details' => null,
        'created_at' => now()->subYears(11),
    ]);

    $this->artisan('audit:purge')->assertSuccessful();

    expect(Audit::whereKey($bare->id)->exists())->toBeTrue();
});

it('coupled scrub redacts identifying content for the subject regardless of age', function (): void {
    $stale = makeStaleAudit(now()->subYears(5));
    $actionId = AuditActionType::query()->firstOrFail()->id;
    $other = Audit::create([
        'action_id' => $actionId,
        'subject_type' => 'profiles',
        'subject_id' => 2,
        'description' => 'Different profile, case number 42',
        'details' => ['reference' => 'case-42'],
        'created_at' => now(),
    ]);

    $affected = (new ScrubAuditCopiesAction)->handleMany('profiles', [1]);

    $stale->refresh();
    $other->refresh();
    expect($affected)->toBe(1)
        ->and($stale->description)->toBeNull()
        ->and($stale->details)->toBeNull()
        ->and($stale->id)->not->toBeNull()
        ->and($other->description)->toBe('Different profile, case number 42')
        ->and($other->details)->toBe(['reference' => 'case-42']);
});

it('coupled scrub leaves auditors without a matching subject untouched', function (): void {
    $unrelated = makeStaleAudit(now()->subYears(4));

    $affected = (new ScrubAuditCopiesAction)->handleMany('donors', [99]);

    $unrelated->refresh();
    expect($affected)->toBe(0)
        ->and($unrelated->description)->not->toBeNull()
        ->and($unrelated->details)->not->toBeNull();
});
