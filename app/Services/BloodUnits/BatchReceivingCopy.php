<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodBatchStatus;
use App\Enums\BloodComponent;
use App\Enums\BloodUnitStatus;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\BsfVerified;
use App\Services\Reports\ReportHeader;
use App\Support\MarkedQrCode;
use Illuminate\Support\Collection;

/**
 * R4.2.10 (drafted, B158): what the receiving copy of a batch the facility sends says, one sheet that travels with the units for
 * the receiving facility to check them against: the sending facility with its logo, the receiving facility, the units (their full
 * numbers, component, collection and expiration) under a heading for each blood type, the batch's number as a QR code, and when
 * it was printed. The time it was handed over is left as a blank line to write on.
 *
 * The facilities are named in full, the type growing smaller for a long name. Before the handoff, only the units that are ready go on it: one still in screening is left out (the staff member is told when
 * printing). From the handoff on, the sheet lists the units as they were handed over, so it reads the same however many have
 * since been received, taken back or come back into the system; it says when the system recorded the handoff, so a sheet that is
 * out of date for a unit that has come back is plain to read. Nothing is recorded that it was printed. It names no staff member, no donor and no patient, and gives no DIN or outside serial number: the
 * receiving facility reads no more of a unit than the incoming page shows it (R7.4).
 *
 * A facility without contacts of its own (an unverified one has none, R3.2, and a verified one may have removed its last, R3.7)
 * is given one by the staff member who prints, which is printed and not kept.
 */
class BatchReceivingCopy
{
    /** The order the blood types are in, each with its positive group before its negative one. */
    private const TYPES = ['O', 'A', 'B', 'AB'];

    /**
     * Why the batch has no copy to print now, or null when it has (the button's tooltip and the action's own check). A batch for a
     * facility outside the network is closed at the handoff, with its units gone with the courier, and its copy is still printed.
     */
    public function blocker(BloodBatch $batch): ?string
    {
        $live = in_array($batch->status, [BloodBatchStatus::Open, BloodBatchStatus::InTransit], true);
        $outside = $batch->status === BloodBatchStatus::Closed && $batch->dispatched_at !== null && $this->verifiedReceiver($batch) === null;

        if (! $live && ! $outside) {
            return 'A batch that is closed or cancelled has no receiving copy.';
        }

        return $this->printable($batch)->isEmpty()
            ? 'No unit of this batch is ready to print: units still in screening are left off.'
            : null;
    }

    /** How many units are left off because they are still in screening. */
    public function screeningCount(BloodBatch $batch): int
    {
        return $batch->units()->where('status', BloodUnitStatus::Quarantined->value)->count();
    }

    /**
     * Which facilities have no contact to print, so the staff member is asked for one.
     *
     * @return array{sender: bool, receiver: bool}
     */
    public function needsContact(BloodBatch $batch): array
    {
        return [
            'sender' => $this->contactsOf($batch->sender)->isEmpty(),
            'receiver' => $this->contactsOf($this->verifiedReceiver($batch))->isEmpty(),
        ];
    }

    /**
     * What the sheet is drawn from.
     *
     * @param  array{sender_contact?: string|null, receiver_contact?: string|null}  $typed  the contacts given for a facility that has none
     * @return array<string, mixed>
     */
    public function data(BloodBatch $batch, array $typed = []): array
    {
        $batch->loadMissing(['sender.bsf', 'destination']);

        $sender = $batch->sender;
        $receiver = $this->verifiedReceiver($batch);
        $units = $this->printable($batch);

        $groups = $units
            ->groupBy(fn (BloodUnit $unit): string => $unit->type.($unit->rh_factor === 'POSITIVE' ? '+' : '-'))
            ->sortBy(fn (Collection $group, string $name): string => $this->typeOrder($name))
            ->map(fn (Collection $group, string $name): array => [
                'type' => $name,
                'count' => $group->count(),
                'units' => $group
                    ->sortBy([
                        fn (BloodUnit $a, BloodUnit $b): int => $this->componentOrder($a) <=> $this->componentOrder($b),
                        fn (BloodUnit $a, BloodUnit $b): int => $a->expiration <=> $b->expiration,
                        fn (BloodUnit $a, BloodUnit $b): int => strcmp((string) $a->serial_number, (string) $b->serial_number),
                    ])
                    ->map(fn (BloodUnit $unit): array => [
                        'serial' => (string) $unit->serial_number,
                        'component' => BloodComponent::tryFrom((string) $unit->component)?->getLabel() ?? (string) $unit->component,
                        'collected' => $unit->collection?->format('M j, Y g:i A'),
                        'expires' => $unit->expiration?->format('M j, Y g:i A'),
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();

        $logo = $sender === null ? null : ReportHeader::forFacility($sender)['logo'];

        return [
            'batch' => ['id' => (string) $batch->getKey(), 'short' => $batch->reference()],
            'qr' => str_replace('<svg ', '<svg style="display:block;width:100%;height:100%" ', MarkedQrCode::svg((string) $batch->getKey())),
            'logo' => $logo,
            'logoSize' => $logo === null ? null : ReportHeader::sizeMm($logo),
            'sender' => $this->facility($sender?->full_name ?? $sender?->display_name, $sender?->complete_address, $this->contactsOf($sender), $typed['sender_contact'] ?? null),
            'receiver' => $this->facility($batch->destination?->full_name ?? $batch->destination?->display_name, $receiver?->complete_address, $this->contactsOf($receiver), $typed['receiver_contact'] ?? null),
            'groups' => $groups,
            'total' => $units->count(),
            // When the system recorded the handoff; null before it, so the sheet says it is not recorded yet.
            'handoff' => $batch->dispatched_at?->format('M j, Y g:i A'),
            'printedOn' => now()->format('M j, Y g:i A'),
        ];
    }

    /**
     * The units that go on the sheet. From the handoff on, the units handed over with the batch, as they were, whatever has
     * happened to them since; before it, the units in the batch that are ready (a unit still in screening is left off).
     *
     * @return Collection<int, BloodUnit>
     */
    private function printable(BloodBatch $batch): Collection
    {
        if ($batch->dispatched_at !== null) {
            return $batch->handedOffUnits()->get();
        }

        return $batch->units()->where('status', BloodUnitStatus::Stored->value)->get();
    }

    /**
     * @param  Collection<int, string>  $contacts
     * @return array{name: string, nameSize: string, address: string|null, contacts: list<string>}
     */
    private function facility(?string $name, ?string $address, Collection $contacts, ?string $typed): array
    {
        $typed = $typed === null ? null : trim($typed);
        $name ??= 'A facility';

        return [
            'name' => $name,
            // The full name, as long as it is: the type steps down until it fits its box.
            'nameSize' => $this->nameSize($name),
            'address' => $address === null || trim($address) === '' ? null : trim($address),
            'contacts' => $contacts->when($contacts->isEmpty() && $typed !== null && $typed !== '', fn (Collection $list): Collection => $list->push((string) $typed))->values()->all(),
        ];
    }

    /** The size of a facility's name by how long it is, so a long full name still fits its box in two lines at most. */
    private function nameSize(string $name): string
    {
        return match (true) {
            mb_strlen($name) <= 34 => '12pt',
            mb_strlen($name) <= 50 => '10.5pt',
            mb_strlen($name) <= 70 => '9pt',
            default => '8pt',
        };
    }

    /** @return Collection<int, string> */
    private function contactsOf(?BsfVerified $facility): Collection
    {
        return $facility === null
            ? collect()
            : $facility->contacts()->orderBy('created_at')->orderBy('id')->pluck('contact')->map(fn ($contact): string => (string) $contact)->values();
    }

    /** The receiving facility as a verified one, or null when it is not (an unverified one has no address or contacts, R3.2). */
    private function verifiedReceiver(BloodBatch $batch): ?BsfVerified
    {
        return $batch->destination_bsf_id === null ? null : BsfVerified::query()->where('bsf_id', $batch->destination_bsf_id)->first();
    }

    private function typeOrder(string $name): string
    {
        $type = rtrim($name, '+-');

        return array_search($type, self::TYPES, true).(str_ends_with($name, '+') ? '0' : '1');
    }

    private function componentOrder(BloodUnit $unit): int
    {
        $index = array_search((string) $unit->component, array_map(fn (BloodComponent $component): string => $component->value, BloodComponent::cases()), true);

        return $index === false ? 99 : $index;
    }
}
