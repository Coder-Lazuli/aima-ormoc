<?php

namespace App\Http\Resources\Api;

use App\Support\Terms\TermsSpan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A run of Terms text with one style.
 *
 * @mixin TermsSpan
 */
class TermsSpanResource extends JsonResource
{
    /**
     * @return array{text: string, bold: bool, italic: bool, href: ?string}
     */
    public function toArray(Request $request): array
    {
        return [
            'text' => $this->text,
            'bold' => $this->bold,
            'italic' => $this->italic,
            /** A web or mail address, or `#section` within the document; null for plain text. */
            'href' => $this->href,
        ];
    }
}
