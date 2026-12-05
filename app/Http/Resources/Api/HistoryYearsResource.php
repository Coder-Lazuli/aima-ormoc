<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * The years the donor has finished visits in (R4.3): what the history's year filter offers, as on the donor panel.
 *
 * @mixin stdClass
 */
class HistoryYearsResource extends JsonResource
{
    public static $wrap = null;

    /** @param  list<int>  $years */
    public function __construct(array $years)
    {
        parent::__construct((object) ['years' => $years]);
    }

    /**
     * @return array{years: list<int>}
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var list<int> Newest first. */
            'years' => $this->years,
        ];
    }
}
