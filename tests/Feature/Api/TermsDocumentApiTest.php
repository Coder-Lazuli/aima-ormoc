<?php

use App\Models\DonorAccount;
use App\Models\User;
use App\Services\Device\DeviceTrustService;
use App\Support\Terms\TermsDocumentBlocks;
use App\Support\TermsDocument;
use Database\Seeders\AuditActionTypeSeeder;

const TERMS_API_DEVICE = '5a8c2d41-7e90-4b13-a6f2-3c0d9e1b7a55';

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
});

/** A donor who has NOT accepted the Terms: the case the document is for. */
function termsApiHeaders(): array
{
    $user = User::factory()->create(['status' => 'VERIFIED', 'termsconditions_consented' => false]);
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);
    app(DeviceTrustService::class)->trust($user, TERMS_API_DEVICE, 'ANDROID', 'Terms test');
    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => TERMS_API_DEVICE])->save();

    return ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => TERMS_API_DEVICE];
}

it('gives a donor who has not accepted the official Terms to read, section for section (R1.15)', function (): void {
    $response = $this->withHeaders(termsApiHeaders())->getJson('/api/v1/terms')->assertOk();

    $sections = collect($response->json('blocks'))
        ->filter(fn (array $block): bool => $block['type'] === 'heading' && $block['level'] === 2
            && preg_match('/^\d+\. /', implode('', array_column($block['spans'], 'text'))) === 1)
        ->count();

    // The web builds its table of contents from the same headings.
    expect($sections)->toBe(count(TermsDocument::sections()))
        ->and($response->json('version'))->toBe(TermsDocumentBlocks::versionOf(TermsDocument::markdown()));
});

it('keeps the Terms\' tables and links, and none of its draft notes (R1.15)', function (): void {
    $response = $this->withHeaders(termsApiHeaders())->getJson('/api/v1/terms')->assertOk();
    $blocks = collect($response->json('blocks'));

    expect($blocks->where('type', 'table')->count())->toBeGreaterThan(0)
        ->and($blocks->firstWhere('type', 'table')['rows'][0]['header'])->toBeTrue()
        ->and(json_encode($response->json()))->not->toContain('<!--');
});

it('needs a signed-in donor (R1.15)', function (): void {
    $this->getJson('/api/v1/terms')->assertUnauthorized();
});

it('gives every heading the id the web page gives it, so a link lands on the same section (R1.15, D26)', function (): void {
    $blocks = collect($this->withHeaders(termsApiHeaders())->getJson('/api/v1/terms')->assertOk()->json('blocks'));
    $headings = $blocks->where('type', 'heading');
    $html = TermsDocument::html();

    // The location consent's privacy link points at Part B on the web.
    expect($headings->pluck('anchor')->all())->toContain('part-b--data-privacy-notice')
        ->and($headings->pluck('anchor')->unique()->count())->toBe($headings->count())
        ->and($blocks->where('type', '!=', 'heading')->pluck('anchor')->filter()->all())->toBe([]);

    foreach ($headings as $heading) {
        expect($html)->toContain('id="'.$heading['anchor'].'"');
    }
});
