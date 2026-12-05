{{--
    What the white label of a unit bag says, for an Alpine `card` of the unit list (see unit-scanner): the blood type, the
    component, the expiry with its time, a line of the page's own (`note`, green for a `noteTone` of success and amber otherwise: a crossmatch's state), the serial number the unit arrived with or its DIN and product code (when it has them,
    as plain text), and, for a listed unit ($showBlocked), what keeps it from being added. The unit's own serial number is the
    bag's footer (unit-serial).
--}}
<span class="text-2xl font-bold leading-none" x-text="card.type"></span>
<span class="text-xs font-bold" x-text="card.component"></span>
<span class="text-xs text-gray-950" x-text="'Expires ' + card.expires"></span>
<span class="break-all text-xs text-gray-950" x-show="card.external" x-text="'Ext. serial: ' + card.external" x-cloak></span>
<span class="break-all text-xs text-gray-950" x-show="card.din" x-text="'DIN: ' + card.din" x-cloak></span>
<span class="break-all text-xs text-gray-950" x-show="card.din" x-text="'Product code: ' + card.product" x-cloak></span>
<span class="text-xs font-medium" x-bind:class="card.noteTone === 'success' ? 'text-success-600' : 'text-warning-600'" x-show="card.note" x-text="card.note" x-cloak></span>
<span class="text-xs text-gray-950" x-show="card.handling" x-text="'Held by: ' + card.handling" x-cloak></span>
<span class="text-xs font-medium text-gray-600" x-show="card.locked" x-text="card.lockedReason" x-cloak></span>
<x-filament::badge color="warning" size="sm" x-show="card.waiting" x-cloak>Still in screening</x-filament::badge>
@if ($showBlocked ?? false)
    <span class="text-xs font-medium text-danger-600" x-show="blockedFor(card)" x-text="blockedFor(card)" x-cloak></span>
@endif
