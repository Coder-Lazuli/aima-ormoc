<?php

namespace App\Models\Builders;

use App\Models\BloodServiceFacility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * A facility's name lives on its shared `blood_service_facilities` row, one
 * unique value across verified and unverified facilities. Both role models
 * (`bsf_verified`, `bsf_unverified`) still expose `display_name`, so this
 * builder keeps `where`, `orderBy` and `pluck` on that name working by going
 * through the facility relation, instead of every caller learning the move.
 *
 * @template TModel of \Illuminate\Database\Eloquent\Model
 *
 * @extends Builder<TModel>
 */
class FacilityRoleBuilder extends Builder
{
    private function isDisplayName(mixed $column): bool
    {
        return is_string($column)
            && ($column === 'display_name' || $column === $this->getModel()->getTable().'.display_name');
    }

    public function where($column, $operator = null, $value = null, $boolean = 'and')
    {
        if ($this->isDisplayName($column)) {
            if (func_num_args() === 2) {
                $value = $operator;
                $operator = '=';
            }

            return $this->has(
                'bsf',
                '>=',
                1,
                $boolean,
                fn (Builder $facility) => $facility->where('display_name', $operator, $value),
            );
        }

        return parent::where(...func_get_args());
    }

    public function orderBy($column, $direction = 'asc')
    {
        if ($this->isDisplayName($column)) {
            return parent::orderBy(
                BloodServiceFacility::query()
                    ->select('display_name')
                    ->whereColumn('blood_service_facilities.id', $this->getModel()->getTable().'.bsf_id'),
                $direction,
            );
        }

        return parent::orderBy($column, $direction);
    }

    public function pluck($column, $key = null)
    {
        if ($this->isDisplayName($column)) {
            /** @var Collection<int|string, mixed> $plucked */
            $plucked = $this->with('bsf')->get()->pluck('display_name', $key);

            return $plucked;
        }

        return parent::pluck($column, $key);
    }
}
