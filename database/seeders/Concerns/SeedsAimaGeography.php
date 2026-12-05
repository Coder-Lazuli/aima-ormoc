<?php

namespace Database\Seeders\Concerns;

use App\Models\AppAdminAccount;
use App\Models\User;
use App\Support\BarangayReference;

trait SeedsAimaGeography
{
    /**
     * Resolve (creating on demand, R2.8) a barangay from the reference file and
     * return its id. Names must exist in barangays.json.
     */
    protected function resolveBarangay(string $province, string $city, string $barangay): int
    {
        return BarangayReference::resolve($province, $city, $barangay)->id;
    }

    /**
     * The first app administrator (profile + user + contact + admin account): the only one with no creator, since every
     * other is made by the first. Not "the oldest": created_at is whole seconds, and the extra administrators are seeded
     * in the same second as the first, so the oldest was a coin toss.
     *
     * @return array{user: User, account: AppAdminAccount}
     */
    protected function administrator(): array
    {
        $account = AppAdminAccount::query()
            ->with('user')
            ->whereNull('created_by')
            ->firstOrFail();

        return ['user' => $account->user, 'account' => $account];
    }
}
