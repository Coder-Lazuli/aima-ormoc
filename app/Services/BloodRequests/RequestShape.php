<?php

namespace App\Services\BloodRequests;

use App\Enums\RequestUnitStatus;
use App\Models\BloodRequest;

/**
 * R5.1, R5.2: what the units of a blood request are looked for by: the facility that holds them, the blood type and Rh, the
 * patient (whose failed crossmatches stand against a unit) and how many units of each component the request still takes. It can
 * be made from a request that exists or from what a form has chosen so far, so the units can be offered, checked and counted
 * before the request is made.
 */
final readonly class RequestShape
{
    /**
     * @param  array<string, int>  $open  component => slots still open
     */
    public function __construct(
        public int $facilityId,
        public string $type,
        public string $rhFactor,
        public ?int $patientId,
        public ?string $requestId,
        public array $open,
    ) {}

    /** A request that exists, with the slots it has still waiting for a unit. */
    public static function fromRequest(BloodRequest $request): self
    {
        $open = $request->units()
            ->where('status', RequestUnitStatus::Pending->value)
            ->get()
            ->countBy(fn ($slot): string => (string) $slot->component)
            ->all();

        return new self(
            (int) $request->from_verified_bsf_id,
            (string) $request->blood_type,
            (string) $request->rh_factor,
            $request->patient_id === null ? null : (int) $request->patient_id,
            (string) $request->getKey(),
            $open,
        );
    }

    /**
     * The same, with these units counted as taking slots: a component whose slots they fill is not open any more.
     *
     * @param  array<string, int>  $taken  component => units
     */
    public function without(array $taken): self
    {
        $open = [];

        foreach ($this->open as $component => $count) {
            $left = $count - (int) ($taken[$component] ?? 0);

            if ($left > 0) {
                $open[$component] = $left;
            }
        }

        return new self($this->facilityId, $this->type, $this->rhFactor, $this->patientId, $this->requestId, $open);
    }

    /** @return list<string> the components that still have an open slot */
    public function components(): array
    {
        return array_keys(array_filter($this->open, fn (int $count): bool => $count > 0));
    }
}
