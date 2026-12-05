<?php

use App\Models\BsfVerified;
use App\Services\Reports\ReportHeader;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BloodUnitFixtures as T;

/*
| R7.8, R7.9 - a report is headed with who it is from: a facility's name, place and logo; the app administrator's, which
| names no facility, the system's own. A logo is shrunk once to what the header shows and kept in the cache, and a missing or
| unusable one leaves its place empty without stopping a report.
*/

function headerPng(int $width = 40, int $height = 40, bool $transparent = false): string
{
    $image = imagecreatetruecolor($width, $height);

    if ($transparent) {
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
    } else {
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 30));
    }

    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

function headerJpeg(int $width, int $height): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, 30, 60, 200));

    ob_start();
    imagejpeg($image);

    return (string) ob_get_clean();
}

/** What a data URI holds: [mime, width, height, bytes]. */
function headerUri(string $uri): array
{
    preg_match('#^data:(image/[a-z]+);base64,(.+)$#', $uri, $found);
    $bytes = base64_decode($found[2]);
    [$width, $height] = getimagesizefromstring($bytes);

    return [$found[1], $width, $height, $bytes];
}

/** Sets the logo on the row itself: the model's own update wants a signed-in user. */
function setHeaderLogo(BsfVerified $bank, string $path): void
{
    DB::table('bsf_verified')->where('id', $bank->getKey())->update(['logo_img' => $path]);
}

/** A facility with this file as its logo, and what its header makes of it. */
function headerLogoOf(string $bytes, string $name = 'logo.png'): ?string
{
    $bank = T::facility('Header Bank '.uniqid());
    Storage::disk('public')->put('bsf/logos/'.$name, $bytes);
    setHeaderLogo($bank, 'bsf/logos/'.$name);

    return ReportHeader::forFacility($bank->fresh())['logo'];
}

/** How many logos the cache holds, for the cache tests. */
function cachedLogos(): int
{
    return count(array_filter(
        (fn (): array => array_keys($this->storage))->call(Cache::getStore()),
        fn (string $key): bool => str_contains($key, 'report-logo:'),
    ));
}

beforeEach(function (): void {
    T::seedReferenceData();
    Storage::fake('public');
    Cache::flush();
});

it('heads a facility\'s report with its name, where it is, the system\'s name, its logo and the system\'s mark (R7.8)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    Storage::disk('public')->put('bsf/logos/ormoc.png', headerPng());
    setHeaderLogo($bank, 'bsf/logos/ormoc.png');

    $header = ReportHeader::forFacility($bank->fresh());
    $city = $bank->fresh()->barangay?->cityMunicipality;

    expect($header['headerName'])->toBe($bank->fresh()->full_name)
        ->and($header['headerPlace'])->toBe(collect([$city?->name, $city?->province?->name, 'Philippines'])->filter()->implode(', '))
        ->and($header['headerPlace'])->toEndWith(', Philippines')
        ->and($header['headerLine'])->toBe('Aima Ormoc')
        ->and($header['logo'])->toStartWith('data:image/png;base64,')
        ->and($header['brandLogo'])->toStartWith('data:image/png;base64,');
});
it('gives a facility with no logo, a logo that is gone, or a file that is not an image an empty place on the left (R7.8)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');

    expect(ReportHeader::forFacility($bank)['logo'])->toBeNull();

    setHeaderLogo($bank, 'bsf/logos/gone.png');
    expect(ReportHeader::forFacility($bank->fresh())['logo'])->toBeNull();

    Storage::disk('public')->put('bsf/logos/not-an-image.png', '<?php echo "not an image";');
    setHeaderLogo($bank, 'bsf/logos/not-an-image.png');

    // The mark on the right and the name stay.
    expect(ReportHeader::forFacility($bank->fresh())['logo'])->toBeNull()
        ->and(ReportHeader::forFacility($bank->fresh())['brandLogo'])->not->toBeNull()
        ->and(ReportHeader::forFacility($bank->fresh())['headerName'])->toBe($bank->fresh()->full_name);
});

it('heads the app administrator\'s report with the system\'s mark beside its name, and names no facility (R7.9)', function (): void {
    $header = ReportHeader::forSystem();

    expect($header['headerName'])->toBe('Aima Ormoc')
        ->and($header['headerLine'])->toBe('App administration')
        ->and($header['logo'])->toStartWith('data:image/png;base64,')
        ->and($header)->not->toHaveKey('brandLogo');
});

it('shrinks a large logo to fit the box the header shows, keeping its proportions (R7.8)', function (): void {
    [$mime, $width, $height, $bytes] = headerUri(headerLogoOf(headerPng(1200, 800)));

    expect($mime)->toBe('image/png')
        ->and([$width, $height])->toBe([240, 160])
        ->and(strlen($bytes))->toBeLessThan(strlen(headerPng(1200, 800)));

    expect(array_slice(headerUri(headerLogoOf(headerPng(100, 1000), 'tall.png')), 1, 2))->toBe([16, 160])
        // A very wide one is held to the width of its place, not just the height.
        ->and(array_slice(headerUri(headerLogoOf(headerPng(1000, 100), 'wide.png')), 1, 2))->toBe([320, 32]);
});

it('keeps a JPEG a JPEG and a PNG\'s transparency when it shrinks them (R7.8)', function (): void {
    [$mime, $width, $height] = headerUri(headerLogoOf(headerJpeg(900, 900), 'logo.jpg'));

    expect([$mime, $width, $height])->toBe(['image/jpeg', 160, 160]);

    $bytes = headerUri(headerLogoOf(headerPng(600, 600, transparent: true), 'clear.png'))[3];
    $image = imagecreatefromstring($bytes);

    // Fully transparent stays fully transparent.
    expect((imagecolorat($image, 5, 5) & 0x7F000000) >> 24)->toBe(127);
});

it('leaves a logo that already fits exactly as it was, and never enlarges one (R7.8)', function (): void {
    $small = headerPng(40, 40);

    expect(headerUri(headerLogoOf($small))[3])->toBe($small);
});

it('does not decode a picture with more pixels than a header is worth, and shows none (R7.8)', function (): void {
    // A PNG whose header says 5000 x 5000: far over the limit, and refused before anything is decoded.
    $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    $huge = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 5000, 5000, 8, 2, 0, 0, 0)).$chunk('IEND', '');

    expect(headerLogoOf($huge, 'huge.png'))->toBeNull();
});

it('makes a logo once and keeps it in the cache, and makes a replaced one again (R7.8)', function (): void {
    $bank = T::facility('Cached Bank');
    Storage::disk('public')->put('bsf/logos/cached.png', headerPng(800, 800));
    setHeaderLogo($bank, 'bsf/logos/cached.png');

    $first = ReportHeader::forFacility($bank->fresh())['logo'];
    $kept = cachedLogos();

    // Asked again, it is the same copy, and nothing more is made or kept.
    expect(ReportHeader::forFacility($bank->fresh())['logo'])->toBe($first)
        ->and(cachedLogos())->toBe($kept);

    // A replaced file (another size) is another file to the cache, so it is made again.
    Storage::disk('public')->put('bsf/logos/cached.png', headerPng(500, 250));

    $second = ReportHeader::forFacility($bank->fresh())['logo'];

    expect($second)->not->toBe($first)
        ->and(array_slice(headerUri($second), 1, 2))->toBe([320, 160])
        ->and(cachedLogos())->toBe($kept + 1);
});
