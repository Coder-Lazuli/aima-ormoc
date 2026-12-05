<?php

namespace App\Support;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * R8.1, R8.2, B67, B70: the one way the system draws the QR code of an identifier, for the blood unit's label, the
 * donor's code and the blood request's code, so a code reads the same wherever it is shown.
 *
 * The text is encoded as it is given. The error correction is the highest, H, which is what lets a scanner read past
 * the system's mark in the middle; for an identifier of 36 characters that makes the code 37 squares a side, and the
 * mark covers about a twentieth of it and stays clear of its three corner squares.
 */
final class MarkedQrCode
{
    /** The mark's side, in the code's own squares, and the white backing one square wider all round. */
    private const MARK = 7.0;

    /**
     * The bare <svg> element, quiet border included, without a size of its own: the page that shows it sizes the box.
     */
    public static function svg(string $text): string
    {
        $svg = (new QRCode(new QROptions([
            'eccLevel' => EccLevel::H,
            'outputType' => QROutputInterface::MARKUP_SVG,
            'outputBase64' => false,
            'addQuietzone' => true,
            'quietzoneSize' => 2,
            'svgAddXmlHeader' => false,
        ])))->render($text);

        $svg = preg_replace('/ width="[0-9.]+"/', '', $svg, 1);
        $svg = preg_replace('/ height="[0-9.]+"/', '', $svg, 1);

        return self::withMark($svg);
    }

    /**
     * The mark in the middle of the code: a white square one square wider all round, then the mark itself, sized
     * in the code's own squares (the drawing is in square units), so it scales with the code.
     */
    private static function withMark(string $svg): string
    {
        if (! preg_match('/viewBox="0 0 ([0-9.]+) /', $svg, $size)) {
            return $svg;
        }

        $side = (float) $size[1];
        $backing = self::MARK + 2;

        return str_replace('</svg>', sprintf(
            '<rect x="%1$s" y="%1$s" width="%2$s" height="%2$s" fill="#fff"/><image href="%3$s" x="%4$s" y="%4$s" width="%5$s" height="%5$s"/></svg>',
            ($side - $backing) / 2,
            $backing,
            self::markDataUri(),
            ($side - self::MARK) / 2,
            self::MARK,
        ), $svg);
    }

    /** The system's mark, a small copy of public/images/brand/aima-logo.png, inline so a printed page needs nothing else. */
    private static function markDataUri(): string
    {
        static $uri = null;

        return $uri ??= 'data:image/png;base64,'.base64_encode((string) file_get_contents(public_path('images/brand/aima-logo-160.png')));
    }
}
