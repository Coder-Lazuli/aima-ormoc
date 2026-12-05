<?php

namespace App\Http\Resources\Api;

use App\Support\Terms\TermsCell;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One cell of a table in the Terms.
 *
 * @mixin TermsCell
 */
class TermsCellResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'spans' => TermsSpanResource::collection($this->spans),
        ];
    }
}
