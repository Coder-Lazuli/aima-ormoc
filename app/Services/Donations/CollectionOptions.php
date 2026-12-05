<?php

namespace App\Services\Donations;

/**
 * R4.2.1: what the linked request still needs at the moment of collection.
 *
 * QUARANTINED is only offered when an open WHOLE_BLOOD slot exists, which is
 * what guarantees an immediate match on that path; PROCESSING is only offered
 * when an open processed-component slot exists. When only one is possible the
 * system must not present a choice.
 *
 * The lumped counts answer "which paths are possible"; `openSlotsByComponent`
 * answers "which of them, specifically" — the two are different questions and
 * R4.2.1 requires the second one to be answerable, not just the first.
 */
final readonly class CollectionOptions
{
    /**
     * @param  array<string, int>  $openSlotsByComponent  Open PENDING slot counts keyed by exact component value, so the caller can break the need down per component rather than reporting one lumped figure.
     */
    public function __construct(
        public bool $hasOpenSlots,
        public int $openSlots,
        public int $openWholeBloodSlots,
        public int $openComponentSlots,
        public array $openSlotsByComponent = [],
    ) {}

    public function canQuarantine(): bool
    {
        return $this->openWholeBloodSlots > 0;
    }

    public function canProcess(): bool
    {
        return $this->openComponentSlots > 0;
    }
}
