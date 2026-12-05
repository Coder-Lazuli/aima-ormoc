<?php

namespace App\Services\Reports;

use App\Models\BsfVerified;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * R7.8, R7.9: the header of a printed report and of its PDF: who the report is from, with their logo.
 *
 * A facility's report is headed by a centred block of three lines (the facility's full name; its city, province and country;
 * and the system's name), with the facility's logo beside the block's left edge and the system's mark beside its right edge.
 * The app administrator's report, which names no facility (R7.9), has the system's mark beside its name.
 *
 * A logo is shown about 14 mm high, so it is read once, shrunk to what that needs and kept in the cache: the file it came
 * from may be a megabyte of pixels, which a PDF would carry whole and a print would send whole. The result is handed to the
 * page as a data URI, so the PDF renderer needs no file or network to draw it and the print view needs no request for it.
 * A logo that is missing, unreadable or not a PNG or JPEG leaves its place empty; it never stops a report from printing.
 */
final class ReportHeader
{
    /** The system's own mark, in its small copy. */
    private const BRAND_LOGO = 'images/brand/aima-logo-160.png';

    /** The box a logo is shrunk to fit: 14 mm high at about 290 dpi, and not wider than its place in the header. */
    private const LOGO_HEIGHT_PX = 160;

    private const LOGO_WIDTH_PX = 320;

    /** A picture with more pixels than this is not decoded: shrinking it would need more memory than a header is worth. */
    private const MAX_PIXELS = 16_000_000;

    private const CACHE_DAYS = 30;

    /** The place a logo has in a facility's header. */
    private const BOX_HEIGHT_MM = 14.0;

    private const BOX_WIDTH_MM = 38.0;

    /** Changes when how a logo is made changes, so earlier copies in the cache are not reused. */
    private const CACHE_VERSION = 'v1';

    /**
     * @return array{headerName: string, headerPlace: string, headerLine: string, logo: string|null, brandLogo: string|null}
     */
    public static function forFacility(BsfVerified $facility): array
    {
        $city = $facility->barangay?->cityMunicipality;

        return [
            'headerName' => (string) ($facility->full_name ?? $facility->display_name),
            // "Ormoc City, Leyte, Philippines": what is not known of the place is left out, the country is not.
            'headerPlace' => collect([$city?->name, $city?->province?->name, 'Philippines'])->filter()->implode(', '),
            'headerLine' => 'Aima Ormoc',
            // The facility's logo goes on the left of the block; the system's mark on its right.
            'logo' => self::fromPublicDisk($facility->logo_img),
            'brandLogo' => self::brand(),
        ];
    }

    /**
     * @return array{headerName: string, headerLine: string, logo: string|null}
     */
    public static function forSystem(): array
    {
        return [
            'headerName' => 'Aima Ormoc',
            'headerLine' => 'App administration',
            'logo' => self::brand(),
        ];
    }

    /**
     * How large a logo is drawn in the facility's header, in millimetres: as large as fits its place (14 mm high, 38 mm wide),
     * with its own proportions. Given exactly, so neither the browser nor the PDF renderer has a limit to stretch it to.
     *
     * @return array{width: float, height: float}
     */
    public static function sizeMm(string $dataUri): array
    {
        $comma = strpos($dataUri, ',');
        $size = $comma === false ? false : @getimagesizefromstring((string) base64_decode(substr($dataUri, $comma + 1)));

        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            return ['width' => self::BOX_HEIGHT_MM, 'height' => self::BOX_HEIGHT_MM];
        }

        $height = min(self::BOX_HEIGHT_MM, self::BOX_WIDTH_MM * $size[1] / $size[0]);

        return ['width' => round($height * $size[0] / $size[1], 2), 'height' => round($height, 2)];
    }

    /**
     * The width of each of the two places beside the block, in millimetres: that of the wider logo, so the block stays in the
     * middle of the page whichever side has no logo or the smaller one.
     */
    public static function sideMm(?string $left, ?string $right): float
    {
        return (float) collect([$left, $right])
            ->filter()
            ->map(fn (string $uri): float => self::sizeMm($uri)['width'])
            ->max();
    }

    private static function brand(): ?string
    {
        $path = public_path(self::BRAND_LOGO);

        if (! is_file($path)) {
            return null;
        }

        return self::cached('file|'.$path.'|'.filemtime($path).'|'.filesize($path), function () use ($path): ?string {
            $contents = @file_get_contents($path);

            return $contents === false ? null : self::logo($contents);
        });
    }

    private static function fromPublicDisk(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        $disk = Storage::disk('public');

        try {
            if (! $disk->exists($path)) {
                return null;
            }

            return self::cached('public|'.$path.'|'.$disk->lastModified($path).'|'.$disk->size($path), fn (): ?string => self::logo((string) $disk->get($path)));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * What a logo became, from the cache when this file (its path, when it was changed and its size) has been done before. A
     * replaced logo is another file by that measure, so it is made again; nothing that fails is kept.
     *
     * @param  \Closure(): (string|null)  $make
     */
    private static function cached(string $file, \Closure $make): ?string
    {
        return Cache::remember('report-logo:'.self::CACHE_VERSION.':'.md5($file), now()->addDays(self::CACHE_DAYS), $make);
    }

    /**
     * A PNG or JPEG as a data URI, shrunk to fit the box a logo is shown in (never enlarged), judged by what the bytes are
     * and not by the file's name; anything else, or a picture too large to decode, is no logo. A PNG keeps its transparency.
     */
    private static function logo(string $contents): ?string
    {
        $info = @getimagesizefromstring($contents);

        if ($info === false || ! in_array($info['mime'], ['image/png', 'image/jpeg'], true)) {
            return null;
        }

        [$width, $height] = $info;

        if ($width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS) {
            return null;
        }

        $scale = min(1, self::LOGO_HEIGHT_PX / $height, self::LOGO_WIDTH_PX / $width);

        if ($scale >= 1) {
            return self::dataUri($info['mime'], $contents);
        }

        $source = @imagecreatefromstring($contents);

        if ($source === false) {
            return null;
        }

        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));
        $target = imagecreatetruecolor($newWidth, $newHeight);
        $png = $info['mime'] === 'image/png';

        if ($png) {
            imagealphablending($target, false);
            imagesavealpha($target, true);
            imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));
        }

        imagecopyresampled($target, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        ob_start();
        $png ? imagepng($target, null, 9) : imagejpeg($target, null, 85);
        $bytes = (string) ob_get_clean();

        imagedestroy($source);
        imagedestroy($target);

        return $bytes === '' ? null : self::dataUri($info['mime'], $bytes);
    }

    private static function dataUri(string $mime, string $bytes): string
    {
        return 'data:'.$mime.';base64,'.base64_encode($bytes);
    }
}
