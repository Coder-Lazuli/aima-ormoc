<?php

namespace App\Services\Drafts;

use App\Models\FormDraft;
use App\Models\User;
use Illuminate\Support\Arr;

/**
 * R8.4: the unfinished entry of a multi-step create form. Each Next keeps what has been entered so far, for that person,
 * at that facility, on that form; opening the form again fills it in, and it is gone once the form is submitted, discarded
 * or seven days old. Only the fields a form lists as keepable are kept (see KeepsFormDraft), so a draft holds choices and
 * references to records that already exist, never details typed about someone who is not on record.
 */
class FormDrafts
{
    /** How long an entry is kept after its last Next. */
    public const DAYS = 7;

    /** How long an entry of clinical measurements is kept after its last save: it goes stale within a visit. */
    public const CLINICAL_HOURS = 24;

    /**
     * Keeps the entry, replacing the person's earlier draft of the same form. Only the listed fields are kept; an entry with
     * none of them is not kept at all.
     *
     * @param  array<string, mixed>  $entry  the form's state
     * @param  list<string>  $keep  the fields that may be kept
     * @param  int|null  $hours  how long to keep it; the usual seven days when null
     */
    public function save(User $user, string $scope, string $form, array $entry, array $keep, ?int $hours = null): void
    {
        $kept = Arr::only($entry, $keep);

        if (collect($kept)->every(fn (mixed $value): bool => blank($value))) {
            $this->discard($user, $scope, $form);

            return;
        }

        FormDraft::query()->updateOrCreate(
            ['user_id' => $user->getKey(), 'scope' => $scope, 'form_key' => $form],
            ['data' => $kept, 'expires_at' => $hours === null ? now()->addDays(self::DAYS) : now()->addHours($hours)],
        );
    }

    /** The person's draft of the form, or null when there is none or it has expired (an expired one is deleted at once). */
    public function find(User $user, string $scope, string $form): ?FormDraft
    {
        $draft = FormDraft::query()
            ->where('user_id', $user->getKey())
            ->where('scope', $scope)
            ->where('form_key', $form)
            ->first();

        if ($draft !== null && $draft->expires_at->isPast()) {
            $draft->delete();

            return null;
        }

        return $draft;
    }

    public function discard(User $user, string $scope, string $form): void
    {
        FormDraft::query()
            ->where('user_id', $user->getKey())
            ->where('scope', $scope)
            ->where('form_key', $form)
            ->delete();
    }

    /** Every person's drafts whose form name starts with this (a record's own, e.g. `record-stage:12:`): for when the record has moved on. */
    public function discardForPrefix(string $prefix): void
    {
        FormDraft::query()->where('form_key', 'like', addcslashes($prefix, '\%_').'%')->delete();
    }

    /** Every draft of the person, at any facility: for when they can no longer use the system. */
    public function discardAll(User $user): void
    {
        FormDraft::query()->where('user_id', $user->getKey())->delete();
    }

    /** Deletes the drafts that have expired; returns how many. */
    public function prune(): int
    {
        return FormDraft::query()->where('expires_at', '<=', now())->delete();
    }
}
