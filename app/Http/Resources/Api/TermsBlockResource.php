<?php

namespace App\Http\Resources\Api;

use App\Support\Terms\TermsBlock;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One block of the Terms: flat, so a client can draw it without recursion.
 *
 * @mixin TermsBlock
 */
class TermsBlockResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** `heading`, `paragraph`, `list_item`, `quote`, `rule` or `table`. */
            'type' => $this->type,
            /** A heading's level (1 to 6) or a list item's depth (0 is the top); 0 otherwise. */
            'level' => $this->level,
            /** True for an item of a numbered list. */
            'ordered' => $this->ordered,
            /** A numbered list item's number. */
            'number' => $this->number,
            /** A heading's id on the web page (the target of a `#section` link, such as `part-b--data-privacy-notice`); null for any other block. */
            'anchor' => $this->anchor,
            'spans' => TermsSpanResource::collection($this->spans),
            'rows' => TermsRowResource::collection($this->rows),
        ];
    }
}
