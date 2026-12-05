<?php

use App\Models\Contact;
use App\Services\Otp\ContactOtpService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

function otpContact(): Contact
{
    return Contact::create(['contact' => '09171234567', 'kind' => 'PHONE_NUMBER']);
}

beforeEach(function (): void {
    // The hourly cap is cache-backed (ContactOtpService::issueLimitKey).
    Cache::flush();
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('issues a code, stores its hash, and returns the plaintext', function (): void {
    $code = app(ContactOtpService::class)->issue(otpContact());

    $fresh = contactFor('09171234567');

    expect($code)->toMatch('/^\d{6}$/')
        ->and(Hash::check($code, $fresh->claim_otp))->toBeTrue()
        ->and($fresh->claim_otp_expiry)->not->toBeNull()
        ->and($fresh->otp_resend_count)->toBe(1)
        ->and($fresh->failed_attempts)->toBe(0);
});

it('verifies the issued code', function (): void {
    $contact = otpContact();
    $code = app(ContactOtpService::class)->issue($contact);

    expect(app(ContactOtpService::class)->verify($contact->fresh(), $code))->toBeTrue();
});

it('rejects a wrong code and counts the attempt', function (): void {
    $contact = otpContact();
    app(ContactOtpService::class)->issue($contact);

    $service = app(ContactOtpService::class);

    expect($service->verify($contact->fresh(), '000000'))->toBeFalse()
        ->and($contact->fresh()->failed_attempts)->toBe(1);
});

it('throws when no code has been issued yet', function (): void {
    expect(fn () => app(ContactOtpService::class)->verify(otpContact(), '123456'))
        ->toThrow(ValidationException::class, 'expired');
});

it('rejects a code after it has expired', function (): void {
    $contact = otpContact();
    app(ContactOtpService::class)->issue($contact);
    contactFor('09171234567')->update(['claim_otp_expiry' => now()->subMinute()]);

    expect(fn () => app(ContactOtpService::class)->verify($contact->fresh(), '123456'))
        ->toThrow(ValidationException::class, 'expired');
});

it('locks a code out after too many wrong attempts', function (): void {
    $contact = otpContact();
    app(ContactOtpService::class)->issue($contact);

    $service = app(ContactOtpService::class);

    for ($attempt = 1; $attempt < ContactOtpService::MAX_FAILED_ATTEMPTS; $attempt++) {
        expect($service->verify($contact->fresh(), '000000'))->toBeFalse();
    }

    expect(fn () => $service->verify($contact->fresh(), '000000'))
        ->toThrow(ValidationException::class, 'Too many incorrect attempts');

    $fresh = contactFor('09171234567');

    expect($fresh->claim_otp)->toBeNull()
        ->and($fresh->failed_attempts)->toBe(0);
});

it('blocks re-issuing while a code is still live', function (): void {
    $contact = otpContact();
    app(ContactOtpService::class)->issue($contact);

    expect(fn () => app(ContactOtpService::class)->issue($contact->fresh()))
        ->toThrow(ValidationException::class, 'already sent');
});

it('allows re-issuing after the live code expires', function (): void {
    $contact = otpContact();
    app(ContactOtpService::class)->issue($contact);
    contactFor('09171234567')->update(['claim_otp_expiry' => now()->subMinute()]);

    $service = app(ContactOtpService::class);
    $code = $service->issue($contact->fresh());

    expect($service->verify(contactFor('09171234567'), $code))->toBeTrue()
        ->and(contactFor('09171234567')->otp_resend_count)->toBe(2);
});

it('refuses a code beyond the hourly allowance', function (): void {
    $contact = otpContact();
    $service = app(ContactOtpService::class);

    exhaustAllowance($service, $contact);

    expect(fn () => $service->issue($contact->fresh()))
        ->toThrow(ValidationException::class, 'Too many codes have been requested');
});

it('allows a new hour to start clean', function (): void {
    $contact = otpContact();
    $service = app(ContactOtpService::class);

    exhaustAllowance($service, $contact);

    Carbon::setTestNow(now()->addHour()->addSecond());

    $code = $service->issue($contact->fresh());

    expect($service->verify($contact->fresh(), $code))->toBeTrue();
});

it('does not spend an hourly slot on a request the resend cooldown refused', function (): void {
    $contact = otpContact();
    $service = app(ContactOtpService::class);

    $service->issue($contact->fresh());

    // Refused by the cooldown and sends nothing, so it must not be counted —
    // otherwise a user who clicks resend too early silently loses an hour of
    // their allowance.
    expect(fn () => $service->issue($contact->fresh()))
        ->toThrow(ValidationException::class, 'already sent');

    foreach (range(1, ContactOtpService::MAX_ISSUES_PER_HOUR - 1) as $ignored) {
        expireLiveCode();
        $service->issue($contact->fresh());
    }

    expireLiveCode();

    expect(fn () => $service->issue($contact->fresh()))
        ->toThrow(ValidationException::class, 'Too many codes have been requested');
});

it('reports how long to wait once the hourly cap is reached', function (): void {
    $contact = otpContact();
    $service = app(ContactOtpService::class);

    exhaustAllowance($service, $contact);

    expect(fn () => $service->issue($contact->fresh()))
        ->toThrow(ValidationException::class, 'Try again in');
});

/**
 * Use up the contact's whole hourly allowance, each issue preceded by an
 * expiry so the resend cooldown is not what stops the last one.
 */
function exhaustAllowance(ContactOtpService $service, Contact $contact): void
{
    foreach (range(1, ContactOtpService::MAX_ISSUES_PER_HOUR) as $ignored) {
        $service->issue($contact->fresh());

        expireLiveCode();
    }
}

function expireLiveCode(): void
{
    contactFor('09171234567')->update(['claim_otp_expiry' => now()->subMinute()]);
}

function contactFor(string $value): Contact
{
    return Contact::query()->where('contact', $value)->firstOrFail();
}

it('lets a staff member send a conflict code after the shared allowance is used up (R1.4)', function (): void {
    $contact = otpContact();
    $service = app(ContactOtpService::class);

    foreach (range(1, ContactOtpService::MAX_ISSUES_PER_HOUR) as $_) {
        $service->issue($contact->fresh());
        // Past the cooldown, so only the hourly allowance is in play.
        Carbon::setTestNow(now()->addMinutes(ContactOtpService::DEFAULT_TTL_MINUTES + 1));
    }

    expect(fn () => $service->issue($contact->fresh()))->toThrow(ValidationException::class, 'Too many codes');

    expect($service->issue($contact->fresh(), staffId: 42))->toMatch('/^\d{6}$/');
});

it('limits each staff member to their own hourly allowance per contact (R1.4)', function (): void {
    $contact = otpContact();
    $service = app(ContactOtpService::class);

    foreach (range(1, ContactOtpService::MAX_STAFF_ISSUES_PER_HOUR) as $_) {
        $service->issue($contact->fresh(), staffId: 42);
        Carbon::setTestNow(now()->addMinutes(ContactOtpService::DEFAULT_TTL_MINUTES + 1));
    }

    expect(fn () => $service->issue($contact->fresh(), staffId: 42))
        ->toThrow(ValidationException::class, 'You have sent too many codes')
        // Another staff member has their own allowance.
        ->and($service->issue($contact->fresh(), staffId: 43))->toMatch('/^\d{6}$/');
});

it('keeps staff sends from spending the shared allowance (R1.4)', function (): void {
    $contact = otpContact();
    $service = app(ContactOtpService::class);

    foreach (range(1, ContactOtpService::MAX_STAFF_ISSUES_PER_HOUR) as $_) {
        $service->issue($contact->fresh(), staffId: 42);
        Carbon::setTestNow(now()->addMinutes(ContactOtpService::DEFAULT_TTL_MINUTES + 1));
    }

    foreach (range(1, ContactOtpService::MAX_ISSUES_PER_HOUR) as $_) {
        $service->issue($contact->fresh());
        Carbon::setTestNow(now()->addMinutes(ContactOtpService::DEFAULT_TTL_MINUTES + 1));
    }

    // The shared allowance is exactly as large as it was: five went through, the sixth is refused.
    expect(fn () => $service->issue($contact->fresh()))->toThrow(ValidationException::class, 'Too many codes have been requested');
});
