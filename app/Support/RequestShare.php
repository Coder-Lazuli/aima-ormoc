<?php

namespace App\Support;

use App\Enums\BloodRequestStatus;
use App\Models\BloodRequest;

/**
 * R5.5: sharing a blood request to Facebook.
 *
 * What is shared is the request's public progress card (R7.4) and nothing else, so every link is built from the
 * configured application URL: a request that reaches Laravel through a proxy that ends TLS would otherwise be given
 * `http://` links, which Facebook's crawler turns away. Only a published request that is still open is offered.
 */
class RequestShare
{
    private const BANNER = 'images/share/blood-request.png';

    public static function isShareable(BloodRequest $request): bool
    {
        return self::whyNot($request) === null;
    }

    /** B92: why a request cannot be shared now, for the button's tooltip; null when it can. */
    public static function whyNot(BloodRequest $request): ?string
    {
        return match (true) {
            $request->published_at === null => 'Publish this request before sharing it.',
            in_array($request->status, [BloodRequestStatus::Done, BloodRequestStatus::Cancelled], true) => 'This request is closed.',
            default => null,
        };
    }

    /** The request's public progress card, as an absolute link. */
    public static function cardUrl(string $reference): string
    {
        return self::base().route('requests.progress', ['reference' => $reference], absolute: false);
    }

    /** Facebook's own share dialog, opened on the card. The system holds no Facebook account, app or key. */
    public static function facebookUrl(string $reference): string
    {
        return 'https://www.facebook.com/sharer/sharer.php?u='.rawurlencode(self::cardUrl($reference));
    }

    /** The share link for the public card, or null when the reference is not a published, open request. */
    public static function urlForReference(string $reference): ?string
    {
        $request = BloodRequest::query()->select(['id', 'status', 'published_at'])->published()->find($reference);

        return $request !== null && self::isShareable($request) ? self::facebookUrl($reference) : null;
    }

    /**
     * What the post previews, printed into the page by the server because Facebook's crawler runs no scripts. It says
     * what the card says and no more: the blood type (as the card's heading, only when the card shows it) and the total
     * donations the request asks for. Facebook keeps the first preview it reads, so nothing that moves goes in it: no
     * remaining count, and no emergency mark, facility, patient or physician (R5.5, B136).
     *
     * @param  ?array{blood_type: string, rh_factor: string}  $details  the card's own details, null when the card shows none
     * @return array{title: string, description: string, url: string, image: string, alt: string}
     */
    public static function previewMeta(string $reference, ?array $details = null, int $total = 0): array
    {
        $type = $details === null ? '' : $details['blood_type'].($details['rh_factor'] === 'POSITIVE' ? '+' : '-').' ';
        $headline = ucfirst($type.'blood donors needed in Ormoc City');
        $howMany = $total > 0 ? $total.' total '.($total === 1 ? 'donation' : 'donations').' needed. ' : '';

        return [
            'title' => $headline.' · AIMA ORMOC',
            'description' => $howMany.'Open the link to see the progress of this blood request and how you can help.',
            'url' => self::cardUrl($reference),
            'image' => self::base().'/'.self::BANNER,
            'alt' => 'AIMA ORMOC: '.$headline.'.',
        ];
    }

    private static function base(): string
    {
        return rtrim((string) config('app.url'), '/');
    }
}
