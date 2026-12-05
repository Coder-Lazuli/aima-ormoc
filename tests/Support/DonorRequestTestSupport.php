<?php

namespace Tests\Support;

use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\BloodRequest;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\User;
use App\Models\UserTrustedDevice;
use Illuminate\Support\Str;

/**
 * Fixtures for R7.4's request tiers.
 *
 * The public website's progress card and the signed-in donor's request page
 * answer the same question with different amounts of detail, so they share
 * their fixtures. They live in a class rather than in either test file because
 * Pest loads every test file into one process: a helper function declared in
 * two files is a fatal error that only appears in a full-suite run.
 */
class DonorRequestTestSupport
{
    /** A blood bank with a staff account, ready to raise a request. */
    public static function support(): object
    {
        $facility = DonationAttemptTestSupport::facility('Ormoc Public Bank');
        $staff = DonationAttemptTestSupport::staff(DonationAttemptTestSupport::user(DonationAttemptTestSupport::profile()), $facility);

        return (object) ['facility' => $facility, 'staff' => $staff];
    }

    /**
     * A published request with one slot per given status.
     *
     * Components cycle through the enum's four real values rather than being
     * invented per slot: blood_request_units.component is a MySQL enum, so a
     * made-up value is rejected by the driver. The card never selects the
     * column, which is exactly what the tests are checking — the fixture still
     * has to be schema-legal.
     */
    public static function publishedRequest(
        object $support,
        array $slotStatuses = ['PENDING'],
        string $bloodType = 'O',
        string $rh = 'POSITIVE',
        bool $published = true,
    ): BloodRequest {
        $request = DonationAttemptTestSupport::request($support->facility, $support->staff, $bloodType, $rh, $published);
        $components = ['WHOLE_BLOOD', 'PACKED_RBC', 'PLATELETS', 'FRESH_FROZEN_PLASMA'];

        foreach (array_values($slotStatuses) as $index => $status) {
            DonationAttemptTestSupport::requestUnit($request, $components[$index % count($components)], $status);
        }

        return $request;
    }

    /** An attempt in the given status, bound to the request. */
    public static function attempt(BloodRequest $request, DonationAttemptStatus $status, array $attributes = []): DonationAttempt
    {
        $attempt = DonationAttempt::factory()->create([
            'request_id' => $request->getKey(),
            'status' => $status->value,
            'ended_at' => $status->isOpen() ? null : now(),
            ...$attributes,
        ]);

        DonationAttemptTimeline::query()->create([
            'donation_attempt_id' => $attempt->id,
            'action' => DonationAction::Applied,
            'recorded_by' => $attempt->created_by,
            'occured_at' => now(),
        ]);

        return $attempt;
    }

    /** A signed-in donor with the given type, trusted device, gates already cleared. */
    public static function donor(?string $bloodType, ?string $rhFactor = 'POSITIVE'): User
    {
        $user = User::factory()->create([
            'password' => bcrypt('password'),
            'status' => 'VERIFIED',
            'verified_at' => now(),
            'termsconditions_consented' => true,
            'require_pw_change' => false,
        ]);

        Donor::factory()->create(['profile_id' => $user->profile_id, 'blood_type' => $bloodType, 'rh_factor' => $rhFactor]);

        DonorAccount::factory()->create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'active_status' => 'ACTIVE',
            'created_by' => $user->id, 'updated_by' => $user->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        UserTrustedDevice::query()->create([
            'user_id' => $user->id,
            'device_id' => 'feed-device-'.$user->id,
            'platform' => 'WEB',
            'trusted_at' => now(),
        ]);

        return $user->fresh();
    }

    /**
     * The Inertia props a page hands the browser, decoded from the `data-page`
     * attribute. This is the disclosure surface: what a donor's family, or any
     * signed-in staff member, actually receives. Reading it directly is what
     * makes the privacy assertions meaningful — they read the same object the
     * browser is handed.
     *
     * @return array<string, mixed>
     */
    public static function pageProps(string $html): array
    {
        preg_match('/data-page="([^"]*)"/', $html, $matches);

        return json_decode(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true)['props'];
    }
}
