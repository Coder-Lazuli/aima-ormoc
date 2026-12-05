<?php

namespace App\Support\Progression;

/**
 * One line of a progression (a donation attempt's stages, and later a blood unit's path): its name, where it stands, the line
 * of small text under it, and, for a step that is done, the place on the page that holds its record.
 */
final readonly class ProgressionStep
{
    public function __construct(
        public string $label,
        public ProgressionState $state,
        public ?string $note = null,
        public ?string $anchor = null,
    ) {}
}
