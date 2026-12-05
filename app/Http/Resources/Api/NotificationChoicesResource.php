<?php

namespace App\Http\Resources\Api;

use App\Enums\DonorNotificationGroup;
use App\Models\DonorAccount;
use App\Services\Donors\DonorNotificationChoices;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * What the donor hears about (R6.4): the groups they can switch off and whether each is on, and the break if one is
 * running. The same rules and wording as the donor panel's Notifications page
 * (`DonorNotificationChoices`, `DonorNotificationGroup`). Display text is plain strings in the contract.
 *
 * @mixin stdClass
 */
class NotificationChoicesResource extends JsonResource
{
    public static $wrap = null;

    public function __construct(DonorAccount $account, DonorNotificationChoices $choices)
    {
        $until = $choices->breakUntil($account);
        $enabled = $choices->groups($account);

        parent::__construct((object) [
            'groups' => array_map(fn (DonorNotificationGroup $group): array => [
                'key' => $group->value,
                'label' => $group->getLabel(),
                'description' => $group->description(),
                'enabled' => $enabled[$group->value],
            ], DonorNotificationGroup::cases()),
            'break_until' => $until?->toIso8601String(),
        ]);
    }

    /**
     * @return array{groups: list<array{key: string, label: string, description: string, enabled: bool}>, break_until: ?string}
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var list<array{key: string, label: string, description: string, enabled: bool}> Display text in `label` and `description`; groups may be added, so `key` is a plain string. */
            'groups' => $this->groups,
            /** @var string|null When the running break ends; null when there is none. */
            'break_until' => $this->break_until,
        ];
    }
}
