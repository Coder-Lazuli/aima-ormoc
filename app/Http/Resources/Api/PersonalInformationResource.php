<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * The donor's own recorded details (R4.3), read-only, as the donor panel's Account page shows them
 * (`DonorPersonalInformation`). A detail that was never recorded is null.
 *
 * @mixin stdClass
 */
class PersonalInformationResource extends JsonResource
{
    public static $wrap = null;

    /** @param  array{full_name: string, birthdate: ?string, sex: ?string, address: ?string}  $information */
    public function __construct(array $information)
    {
        parent::__construct((object) $information);
    }

    /**
     * @return array{full_name: string, birthdate: ?string, sex: ?string, address: ?string}
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var string */
            'full_name' => $this->full_name,
            /** @var string|null Date of birth, `YYYY-MM-DD`. */
            'birthdate' => $this->birthdate,
            /** @var string|null As recorded, for example `MALE` or `FEMALE`. */
            'sex' => $this->sex,
            /** @var string|null Barangay, city and province. */
            'address' => $this->address,
        ];
    }
}
