<?php

namespace App\Http\Resources\Api;

use App\Support\Terms\TermsDocumentData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The official Terms and Data Privacy Notice (R1.15), as the web shows them.
 *
 * @mixin TermsDocumentData
 */
class TermsDocumentResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** A short name for this exact text; it changes when the Terms change. */
            'version' => $this->version,
            'blocks' => TermsBlockResource::collection($this->blocks),
        ];
    }
}
