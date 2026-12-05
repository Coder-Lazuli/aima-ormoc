<?php

namespace App\Auth;

use App\Enums\ContactKind;
use Closure;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\Eloquent\Builder;

/**
 * Resolves a user for a guard by looking them up through the email address on
 * one of their contacts, scoped to the role account that guard represents.
 *
 * Both panels log in the same `users` row; only the account that authorises it
 * differs (an app admin account, or a facility staff account at an active
 * facility). `$accountRelation` names that relation and `$activeAccount`
 * narrows it to the accounts allowed to authenticate, so a suspended account —
 * or a staff account at a suspended facility — cannot sign in at all.
 *
 * Credential checking is inherited: the parent's validateCredentials()
 * already hashes and compares `users.password`.
 */
class RoleAccountUserProvider extends EloquentUserProvider
{
    public function __construct(
        Hasher $hasher,
        string $model,
        private readonly string $accountRelation,
        private readonly ?Closure $activeAccount = null,
    ) {
        parent::__construct($hasher, $model);
    }

    public function retrieveByCredentials(array $credentials): ?Authenticatable
    {
        $email = $credentials['email'] ?? null;

        if (! is_string($email) || $email === '') {
            return null;
        }

        return $this->createModel()->newQuery()
            ->whereHas($this->accountRelation, $this->activeAccount ?? $this->noConstraint())
            ->whereHas('contacts', function (Builder $query) use ($email): void {
                $query->where('contact', $email)
                    ->where('kind', ContactKind::Email->value);
            })
            ->first();
    }

    public function retrieveById($identifier): ?Authenticatable
    {
        return $this->createModel()->newQuery()
            ->whereKey($identifier)
            ->whereHas($this->accountRelation)
            ->first();
    }

    private function noConstraint(): Closure
    {
        return static function (Builder $query): void {};
    }
}
