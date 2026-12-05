<?php

namespace App\Http\Resources\Api;

use App\Support\Terms\TermsRow;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of a table in the Terms.
 *
 * @mixin TermsRow
 */
class TermsRowResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'header' => $this->header,
            'cells' => TermsCellResource::collection($this->cells),
        ];
    }
}
