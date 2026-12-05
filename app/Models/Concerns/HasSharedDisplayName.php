<?php

namespace App\Models\Concerns;

use App\Models\Builders\FacilityRoleBuilder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Query\Builder;
use LogicException;

/**
 * R3.2 — a facility's display name lives once, on the shared
 * `blood_service_facilities` row, so verified and unverified facilities draw
 * on one unique name. The role models keep a `display_name` attribute so the
 * code that reads and writes it does not have to know where it is stored.
 *
 * Reading goes through the facility relation. Writing is held until the model
 * is saved and then written to the facility (which must already exist: both
 * role models are created with their `bsf_id`).
 */
trait HasSharedDisplayName
{
    private ?string $pendingDisplayName = null;

    public static function bootHasSharedDisplayName(): void
    {
        static::saving(function (self $model): void {
            if ($model->pendingDisplayName === null) {
                return;
            }

            $name = $model->pendingDisplayName;
            $model->pendingDisplayName = null;

            $facility = $model->bsf;

            if ($facility === null) {
                throw new LogicException('A display name needs the facility row it belongs to.');
            }

            if ($facility->display_name !== $name) {
                $facility->display_name = $name;
                $facility->save();
            }
        });
    }

    /** Included in attributesToArray(), so edit forms fill the name like any column. */
    public function initializeHasSharedDisplayName(): void
    {
        $this->append('display_name');
    }

    protected function displayName(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->pendingDisplayName ?? $this->bsf?->display_name,
            set: function (mixed $value): array {
                $this->pendingDisplayName = $value === null ? null : (string) $value;

                // Nothing is stored on this table's own row.
                return [];
            },
        );
    }

    /**
     * @param  Builder  $query
     */
    public function newEloquentBuilder($query): FacilityRoleBuilder
    {
        return new FacilityRoleBuilder($query);
    }
}
