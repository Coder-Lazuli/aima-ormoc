<?php

namespace App\Actions;

use App\Enums\ContactKind;
use App\Exceptions\CodeNotSent;
use App\Models\BsfContact;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Otp\OtpSender;
use App\Support\ActorRole;
use App\Support\ContactNormalizer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * R3.7: a facility administrator adds a contact the facility shows to the public. The
 * contact is recorded only once the code sent to it is entered, so there is never a
 * pending row: the code lives in `$pending`, which the page keeps in its own state.
 *
 * The code follows the contact claim code (R1.3): hashed, five minutes, none sent while one
 * is live, five wrong attempts spend it, and an hourly cap on codes sent per contact and per
 * staff member. It is bound to the facility and the contact it was sent for.
 *
 * @phpstan-type Pending array{facility_id: int, kind: string, value: string, display: string, code_hash: string, expires_at: string, attempts: int}
 */
class AddFacilityContactAction
{
    public const TTL_MINUTES = 5;

    public const MAX_FAILED_ATTEMPTS = 5;

    public const MAX_CODES_PER_CONTACT_PER_HOUR = 5;

    public const MAX_CODES_PER_STAFF_PER_CONTACT_PER_HOUR = 3;

    private const WINDOW_SECONDS = 3600;

    public function __construct(
        private readonly OtpSender $sender,
        private readonly AuditService $audits,
    ) {}

    /**
     * Send a code to the contact and return the pending state to keep until it is entered.
     *
     * @param  array<string, mixed>|null  $pending  the code still live for this page, if any
     * @return Pending
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function sendCode(BsfVerified $facility, string $input, User $actor, ?array $pending = null): array
    {
        $this->authorize($facility, $actor);

        $parsed = ContactNormalizer::parse($input);

        if ($parsed === null) {
            throw ValidationException::withMessages([
                'contact' => 'Enter a valid email address or Philippine mobile number.',
            ]);
        }

        $this->assertNotListed($parsed['value']);

        if ($pending !== null
            && $pending['value'] === $parsed['value']
            && Carbon::parse($pending['expires_at'])->isFuture()) {
            throw ValidationException::withMessages([
                'contact' => 'A code was already sent. Request a new one once it expires.',
            ]);
        }

        $contactKey = 'facility-contact:issue:'.sha1($parsed['value']);
        $staffKey = $contactKey.':staff:'.$actor->id;

        foreach ([[$contactKey, self::MAX_CODES_PER_CONTACT_PER_HOUR, 'Too many codes have been requested for this contact.'],
            [$staffKey, self::MAX_CODES_PER_STAFF_PER_CONTACT_PER_HOUR, 'You have sent too many codes to this contact.']] as [$key, $max, $message]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw ValidationException::withMessages([
                    'contact' => $message.' Try again in '.RateLimiter::availableIn($key).' seconds.',
                ]);
            }
        }

        $code = (string) random_int(100000, 999999);
        $expiresAt = now()->addMinutes(self::TTL_MINUTES);

        // The sender takes a Contact; this one is only the address to deliver to and is
        // never saved.
        try {
            $this->sender->send(new Contact(['contact' => $parsed['value'], 'kind' => $parsed['kind']]), $code, $expiresAt);
        } catch (Throwable $exception) {
            // Nothing is stored and no slot is spent yet, so the actor can simply try again.
            throw CodeNotSent::because($exception, 'contact');
        }

        RateLimiter::hit($contactKey, self::WINDOW_SECONDS);
        RateLimiter::hit($staffKey, self::WINDOW_SECONDS);

        return [
            'facility_id' => $facility->id,
            'kind' => $parsed['kind']->value,
            'value' => $parsed['value'],
            'display' => $parsed['display'],
            'code_hash' => Hash::make($code),
            'expires_at' => $expiresAt->toIso8601String(),
            'attempts' => 0,
        ];
    }

    /**
     * Check the code and record the contact. A wrong code is counted on `$pending`, which is
     * cleared once the attempts are spent or the code has expired.
     *
     * @param  array<string, mixed>|null  $pending
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function handle(BsfVerified $facility, ?array &$pending, string $code, User $actor): BsfContact
    {
        $this->authorize($facility, $actor);

        if ($pending === null || (int) $pending['facility_id'] !== $facility->id) {
            throw ValidationException::withMessages(['code' => 'Send a code to the contact first.']);
        }

        if (Carbon::parse($pending['expires_at'])->isPast()) {
            throw ValidationException::withMessages(['code' => 'The code has expired. Request a new one.']);
        }

        if (! Hash::check(trim($code), $pending['code_hash'])) {
            $pending['attempts'] = (int) $pending['attempts'] + 1;

            if ($pending['attempts'] >= self::MAX_FAILED_ATTEMPTS) {
                // The code is spent, the contact stays: a new code can be sent for it.
                $pending['expires_at'] = now()->subSecond()->toIso8601String();
                $pending['attempts'] = 0;

                throw ValidationException::withMessages(['code' => 'Too many incorrect attempts. Request a new code.']);
            }

            throw ValidationException::withMessages(['code' => 'The code is incorrect.']);
        }

        $held = $pending;

        try {
            $contact = DB::transaction(function () use ($facility, $held, $actor): BsfContact {
                $this->assertNotListed($held['value']);

                $contact = BsfContact::create([
                    'bsf_verified_id' => $facility->id,
                    'contact' => $held['value'],
                    'kind' => ContactKind::from($held['kind']),
                    'verified_at' => now(),
                    'created_at' => now(),
                ]);

                $this->audits->record(
                    code: 'FACILITY_CONTACT_ADDED',
                    subjectType: 'blood_service_facilities',
                    subjectId: $facility->bsf_id,
                    description: "Added contact {$held['display']} to {$facility->display_name}",
                    details: ['contact' => $held['value'], 'kind' => $held['kind']],
                    actor: $actor,
                    actorRole: ActorRole::forFacilityStaff($actor->bsfStaffAccount)->value,
                );

                return $contact;
            });
        } catch (QueryException) {
            // Someone else's add landed between the check and the insert; the unique key won.
            $pending = null;

            throw ValidationException::withMessages(['contact' => 'This contact is already listed by a facility.']);
        }

        $pending = null;

        return $contact;
    }

    private function authorize(BsfVerified $facility, User $actor): void
    {
        if (! Gate::forUser($actor)->allows('manageContacts', $facility)) {
            throw new AuthorizationException('You are not allowed to change this facility\'s contacts.');
        }
    }

    private function assertNotListed(string $value): void
    {
        if (BsfContact::query()->where('contact', $value)->exists()) {
            throw ValidationException::withMessages([
                'contact' => 'This contact is already listed by a facility.',
            ]);
        }
    }
}
