<?php

use Illuminate\Support\Facades\File;

/*
| The AIMA logo (the drop, the same file the donor app uses): one set of files under public/images/brand, the tab icon,
| and the share banner. A page that points at a file that is not there shows a broken picture, and nothing else fails,
| so these tests are the only thing that notices.
*/

/** The brand files the pages, emails and labels point at, with the side each is cut to. */
const BRAND_FILES = [
    'images/brand/aima-logo.png' => ['images/brand/aima-logo.png', 256],
    'images/brand/aima-logo-160.png' => ['images/brand/aima-logo-160.png', 160],
];

it('has the logo cut to the size each place needs, with a transparent background', function (string $file, int $side): void {
    [$width, $height, $type] = getimagesize(public_path($file));

    expect([$width, $height, $type])->toBe([$side, $side, IMAGETYPE_PNG]);

    // A corner is empty: the logo sits on whatever the page, the sidebar, the email or the QR label's backing is.
    $image = imagecreatefrompng(public_path($file));
    $alpha = (imagecolorat($image, 1, 1) >> 24) & 0x7F;

    expect($alpha)->toBe(127);
})->with(BRAND_FILES);

it('has a real favicon.ico holding more than one size', function (): void {
    $icon = (string) file_get_contents(public_path('favicon.ico'));

    // An ICO starts with the reserved word 0, the type 1 (icon) and the number of pictures it holds.
    expect(strlen($icon))->toBeGreaterThan(100)
        ->and(unpack('vreserved/vtype/vcount', $icon))->toMatchArray(['reserved' => 0, 'type' => 1])
        ->and(unpack('vreserved/vtype/vcount', $icon)['count'])->toBeGreaterThanOrEqual(3);
});

it('keeps the share banner at the size Facebook and the link previews read it at', function (): void {
    expect(array_slice(getimagesize(public_path('images/share/blood-request.png')), 0, 2))->toBe([1200, 630]);
});

it('points every page, email and label at a brand file that exists', function (): void {
    $found = [];

    foreach (['app', 'resources', 'config', 'routes'] as $folder) {
        foreach (File::allFiles(base_path($folder)) as $file) {
            if (preg_match_all('#images/brand/[A-Za-z0-9._-]+#', $file->getContents(), $matches)) {
                foreach ($matches[0] as $path) {
                    $found[$path][] = $file->getRelativePathname();
                }
            }
        }
    }

    expect($found)->not->toBeEmpty();

    foreach ($found as $path => $users) {
        expect(file_exists(public_path($path)))->toBeTrue("{$path} is used by ".implode(', ', array_unique($users)).' but is not in public/');
    }
});

it('no longer points anything at the retired stand-in marks', function (): void {
    $stale = [];

    foreach (['app', 'resources', 'config', 'routes'] as $folder) {
        foreach (File::allFiles(base_path($folder)) as $file) {
            // The built bundle is regenerated; only the sources count.
            if (preg_match('#images/(landing|label)/mark\.png#', $file->getContents())) {
                $stale[] = $file->getRelativePathname();
            }
        }
    }

    expect($stale)->toBe([])
        ->and(file_exists(public_path('images/landing/mark.png')))->toBeFalse()
        ->and(file_exists(public_path('images/label/mark.png')))->toBeFalse();
});
