<?php

use App\Enums\BloodRequestStatus;
use App\Enums\RequestUnitStatus;
use App\Models\BloodRequest;
use App\Services\BloodRequests\OpenRequestFinder;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.1, R4.2.7, R5.1, R5.2, R7.4 — the open requests the donation and reserve pickers offer.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Clerk', 'Blood')), $this->bank, 'ADMINISTRATOR');

    $this->other = T::facility('Maasin Blood Bank');
    $this->otherStaff = T::staff(T::user(T::profile('Peer', 'Clerk')), $this->other, 'ADMINISTRATOR');

    $this->finder = app(OpenRequestFinder::class);
});

function openRequest(object $bank, object $staff, string $type = 'O', string $rh = 'POSITIVE', bool $published = false, string $component = 'WHOLE_BLOOD'): BloodRequest
{
    $request = T::request($bank, $staff, $type, $rh, $published);
    T::requestUnit($request, $component);

    return $request;
}

function pickerIds(array $page): array
{
    return array_column($page['cards'], 'id');
}

it('offers only a pending request with a slot still waiting, never an unverified facility\'s (R4.1, R5.2)', function (): void {
    $open = openRequest($this->bank, $this->staff);

    $filled = T::request($this->bank, $this->staff);
    T::requestUnit($filled, 'WHOLE_BLOOD', RequestUnitStatus::OnSite->value);

    $done = openRequest($this->bank, $this->staff);
    $done->update(['status' => BloodRequestStatus::Done->value]);

    $unverified = openRequest($this->bank, $this->staff);
    $unverified->update(['from_unverified_bsf_id' => T::unverifiedFacility()->getKey()]);

    $page = $this->finder->page($this->staff, OpenRequestFinder::OURS, null, null, null);

    expect(pickerIds($page))->toBe([$open->getKey()])
        ->and($page['total'])->toBe(1);
});

it('lists our requests and other facilities\' published ones apart, and never another\'s private one (R7.4)', function (): void {
    $ours = openRequest($this->bank, $this->staff);
    $theirsPublished = openRequest($this->other, $this->otherStaff, published: true);
    $theirsPrivate = openRequest($this->other, $this->otherStaff);

    expect(pickerIds($this->finder->page($this->staff, OpenRequestFinder::OURS, null, null, null)))->toBe([$ours->getKey()])
        ->and(pickerIds($this->finder->page($this->staff, OpenRequestFinder::NETWORK, null, null, null)))->toBe([$theirsPublished->getKey()])
        ->and($this->finder->find($this->staff, $theirsPrivate->getKey(), null, null, null))->toBeNull();
});

it('names the patient on our own requests only, and the facility on the others (R7.4)', function (): void {
    openRequest($this->bank, $this->staff);
    openRequest($this->other, $this->otherStaff, published: true);

    $ours = $this->finder->page($this->staff, OpenRequestFinder::OURS, null, null, null)['cards'][0];
    $network = $this->finder->page($this->staff, OpenRequestFinder::NETWORK, null, null, null)['cards'][0];

    expect($ours['title'])->toContain('Patient')
        ->and($network['title'])->toBe('Maasin Blood Bank')
        ->and(json_encode($network))->not->toContain('Patient');
});

it('narrows by exactly the blood type and Rh and by component, and by neither when none is given (R4.1, R4.2.7, R5.2)', function (): void {
    $own = openRequest($this->bank, $this->staff, 'A', 'NEGATIVE', component: 'PACKED_RBC');
    openRequest($this->bank, $this->staff, 'A', 'POSITIVE', component: 'PACKED_RBC');
    openRequest($this->bank, $this->staff, 'AB', 'NEGATIVE', component: 'PACKED_RBC');
    openRequest($this->bank, $this->staff, 'A', 'NEGATIVE', component: 'PLATELETS');

    $page = $this->finder->page($this->staff, OpenRequestFinder::OURS, 'A', 'NEGATIVE', 'PACKED_RBC');

    expect(pickerIds($page))->toBe([$own->getKey()])
        ->and($this->finder->page($this->staff, OpenRequestFinder::OURS, 'A', 'NEGATIVE', null)['total'])->toBe(2)
        ->and($this->finder->page($this->staff, OpenRequestFinder::OURS, null, null, null)['total'])->toBe(4);
});

it('puts emergencies first, then the oldest, nine at first and six more each time (R4.1)', function (): void {
    $requests = collect(range(1, 16))->map(function (int $day): BloodRequest {
        $request = openRequest($this->bank, $this->staff);
        $request->update(['requested_at' => now()->subDays(20 - $day)]);

        return $request;
    });
    $latest = $requests->last();
    $latest->update(['is_emergency' => true]);

    $first = $this->finder->page($this->staff, OpenRequestFinder::OURS, null, null, null);
    $second = $this->finder->page($this->staff, OpenRequestFinder::OURS, null, null, null, offset: 9);
    $third = $this->finder->page($this->staff, OpenRequestFinder::OURS, null, null, null, offset: 15);

    expect($first['total'])->toBe(16)
        ->and(pickerIds($first))->toBe([$latest->getKey(), ...$requests->take(8)->map->getKey()->all()])
        ->and(pickerIds($second))->toBe($requests->slice(8, 6)->map->getKey()->values()->all())
        ->and(pickerIds($third))->toBe($requests->slice(14, 1)->map->getKey()->values()->all());
});

it('searches a patient among our own requests only, so another facility\'s patient cannot be confirmed (R7.4)', function (): void {
    $ours = openRequest($this->bank, $this->staff);
    $ours->update(['patient_name' => 'Maria Zamora']);
    $theirs = openRequest($this->other, $this->otherStaff, published: true);
    $theirs->update(['patient_name' => 'Maria Zamora']);

    expect(pickerIds($this->finder->page($this->staff, OpenRequestFinder::OURS, null, null, null, 'zamo')))->toBe([$ours->getKey()])
        ->and($this->finder->page($this->staff, OpenRequestFinder::NETWORK, null, null, null, 'zamo')['total'])->toBe(0)
        ->and(pickerIds($this->finder->page($this->staff, OpenRequestFinder::NETWORK, null, null, null, 'Maasin')))->toBe([$theirs->getKey()]);
});

it('counts for what a request asks every slot that is neither issued nor cancelled, filled or not (R5.2)', function (): void {
    $request = T::request($this->bank, $this->staff);
    T::requestUnit($request, 'WHOLE_BLOOD');
    T::requestUnit($request, 'WHOLE_BLOOD', RequestUnitStatus::OnSite->value);
    T::requestUnit($request, 'WHOLE_BLOOD', RequestUnitStatus::Issued->value);
    T::requestUnit($request, 'WHOLE_BLOOD', RequestUnitStatus::Cancelled->value);
    T::requestUnit($request, 'PLATELETS');

    $card = $this->finder->cardFor($request, OpenRequestFinder::OURS);

    expect($card['total'])->toBe('2 Whole blood, 1 Platelets')
        ->and($card['needs'])->toBe('1 Whole blood, 1 Platelets still needed');
});
