<?php

use App\Enums\BloodRequestStatus;
use App\Enums\BsfStatus;
use App\Enums\DonationAttemptStatus;
use App\Filament\Donor\Resources\OpenRequests\Pages\ViewOpenRequest;
use App\Filament\Facility\Resources\BloodRequests\Pages\ViewBloodRequest;
use App\Models\BloodRequest;
use App\Support\RequestShare;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Tests\Support\DonationAttemptTestSupport as Fixtures;
use Tests\Support\DonorRequestTestSupport as RequestFixtures;

/*
 * R5.5 — a published request that is still open is shared to Facebook from the public progress card, a facility's
 * request page and a donor's request page. Only the link and the preview are the system's; the rest is Facebook's.
 */

it('prints the preview tags into the first response, linked from the configured application URL (R5.5)', function (): void {
    config(['app.url' => 'https://aima.example']);
    $request = RequestFixtures::publishedRequest(RequestFixtures::support());

    $this->get('/requests/'.$request->getKey())
        ->assertOk()
        ->assertSee('<meta property="og:url" content="https://aima.example/requests/'.$request->getKey().'">', false)
        ->assertSee('<meta property="og:image" content="https://aima.example/images/share/blood-request.png">', false)
        ->assertSee('<meta property="og:title" content="O+ blood donors needed in Ormoc City · AIMA ORMOC">', false);

    expect(public_path('images/share/blood-request.png'))->toBeFile();
});

/** The og: tags of a card, as the crawler reads them. */
function previewTags(object $test, BloodRequest $request): string
{
    preg_match_all('/<meta property="og:[^>]*>/', $test->get('/requests/'.$request->getKey())->assertOk()->getContent(), $tags);

    return implode("\n", $tags[0]);
}

it('names the blood type and the total donations the request asks for, and nothing else about it (R5.5, B136)', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING', 'ON_SITE'], 'A', 'NEGATIVE');
    $request->update(['is_emergency' => true, 'patient_name' => 'PatientSentinel', 'physician' => 'PhysicianSentinel']);
    RequestFixtures::attempt($request, DonationAttemptStatus::WaitingPhlebotomy);

    $tags = previewTags($this, $request);

    expect($tags)
        ->toContain('content="A- blood donors needed in Ormoc City · AIMA ORMOC"')
        ->toContain('content="3 total donations needed. Open the link to see the progress of this blood request and how you can help."')
        // The same rule as the public card (R7.4): no remaining count, emergency mark, facility, patient or physician.
        ->not->toContain('still needed')
        ->not->toContain('Emergency')
        ->not->toContain($support->facility->getFilamentName())
        ->not->toContain('PatientSentinel')
        ->not->toContain('PhysicianSentinel');
});

it('counts the slots the request still asks for, so a cancelled slot is not a donation needed (R5.5, B136)', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'CANCELLED']);

    expect(previewTags($this, $request))->toContain('content="1 total donation needed. Open the link');
});

it('says only that donors are needed when the requesting facility is not an active one, as the card does (R5.5, R7.4, B136)', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING']);
    $support->facility->forceFill(['status' => BsfStatus::Suspended])->saveQuietly();

    expect(previewTags($this, $request))
        ->toContain('content="Blood donors needed in Ormoc City · AIMA ORMOC"')
        ->toContain('content="2 total donations needed.');
});

it('hands the public card a share link only while the request is open (R5.5)', function (string $status, bool $offered): void {
    $request = RequestFixtures::publishedRequest(RequestFixtures::support(), ['PENDING']);
    $request->forceFill(['status' => $status])->save();

    $this->get('/requests/'.$request->getKey())
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('shareUrl', $offered ? RequestShare::facebookUrl($request->getKey()) : null));
})->with([
    'pending' => ['PENDING', true],
    'units on site' => ['UNITS_ON_SITE', true],
    'done' => ['DONE', false],
    'cancelled' => ['CANCELLED', false],
]);

it('shares only a published request that is not done or cancelled (R5.5)', function (BloodRequestStatus $status, bool $published, bool $shareable): void {
    $request = (new BloodRequest)->forceFill(['status' => $status, 'published_at' => $published ? now() : null]);

    expect(RequestShare::isShareable($request))->toBe($shareable);
})->with([
    'open and published' => [BloodRequestStatus::Pending, true, true],
    'open and not published' => [BloodRequestStatus::Pending, false, false],
    'done' => [BloodRequestStatus::Done, true, false],
    'cancelled' => [BloodRequestStatus::Cancelled, true, false],
]);

it('offers a facility Share to Facebook on a published open request, its own or another\'s, and disables it with a reason otherwise (R5.5, B92)', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support);
    $unpublished = RequestFixtures::publishedRequest($support, published: false);
    $done = RequestFixtures::publishedRequest($support);
    $done->forceFill(['status' => 'DONE'])->save();

    $peer = Fixtures::facility('Peer Blood Bank');
    $peerStaff = Fixtures::staff(Fixtures::user(Fixtures::profile('Peer', 'Clerk')), $peer);
    $share = 'shareToFacebook';

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($support->staff->user, 'facility');
    Filament::setTenant($support->facility);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertActionVisible('share')
        ->mountAction('share')
        ->assertSchemaStateSet([
            'public_progress_link' => route('requests.progress', ['reference' => $request->getKey()]),
            'handoff_reference' => $request->getKey(),
        ])
        ->assertMountedActionModalSee('readonly')
        ->assertActionVisible($share)
        ->assertActionHasUrl($share, RequestShare::facebookUrl($request->getKey()))
        ->assertActionShouldOpenUrlInNewTab($share);
    Livewire::test(ViewBloodRequest::class, ['record' => $unpublished->getKey()])
        ->mountAction('share')
        ->assertActionDisabledWithReason($share);
    Livewire::test(ViewBloodRequest::class, ['record' => $done->getKey()])
        ->mountAction('share')
        ->assertActionDisabledWithReason($share);

    $this->actingAs($peerStaff->user, 'facility');
    Filament::setTenant($peer);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->mountAction('share')
        ->assertMountedActionModalDontSee(['Public progress link', 'Request reference'])
        ->assertActionVisible($share);
});

it('offers a donor Share to Facebook on an open request, and disables it with a reason once it is done (R5.5, B92)', function (): void {
    $support = RequestFixtures::support();
    $open = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING']);
    $closed = RequestFixtures::publishedRequest($support, ['PENDING']);
    $closed->forceFill(['status' => 'DONE'])->save();
    $share = TestAction::make('shareRequest')->schemaComponent('request-summary', schema: 'infolist');

    $this->actingAs(RequestFixtures::donor('O'), 'donor');
    Filament::setCurrentPanel(Filament::getPanel('donor'));

    Livewire::test(ViewOpenRequest::class, ['record' => $open->getKey()])
        ->assertActionVisible($share)
        ->mountAction($share)
        ->assertSchemaStateSet([
            'public_progress_link' => RequestShare::cardUrl($open->getKey()),
            'handoff_reference' => $open->getKey(),
        ])
        ->assertMountedActionModalSee(['Share this request', 'Public progress link', 'Request reference', 'Share to Facebook', 'Close'])
        ->assertActionHasUrl('shareToFacebook', RequestShare::facebookUrl($open->getKey()))
        ->assertActionShouldOpenUrlInNewTab('shareToFacebook')
        ->assertSee('2 donations still needed')
        ->unmountAction()
        ->assertSee('2 donations still needed');
    Livewire::test(ViewOpenRequest::class, ['record' => $closed->getKey()])->assertActionDisabledWithReason($share);
});
