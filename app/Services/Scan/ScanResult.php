<?php

namespace App\Services\Scan;

/**
 * What the universal scan made of a code (ScanResolver): the page to open, a question (a DIN is found and needs its product
 * code), or nothing.
 */
final class ScanResult
{
    private function __construct(
        public readonly string $outcome,
        public readonly ?string $kind = null,
        public readonly ?string $url = null,
    ) {}

    public static function found(string $kind, string $url): self
    {
        return new self('found', $kind, $url);
    }

    /** The code is a DIN this facility knows: its product code says which unit. */
    public static function needsProductCode(): self
    {
        return new self('needs_product');
    }

    public static function notFound(): self
    {
        return new self('not_found');
    }

    public function isFound(): bool
    {
        return $this->outcome === 'found';
    }

    public function needsProduct(): bool
    {
        return $this->outcome === 'needs_product';
    }
}
