<?php

namespace App\Support;

use Carbon\CarbonImmutable;

final class BloodDriveShare
{
    /** @return array{publicUrl: string, facebookUrl: string} */
    public static function links(int $drive): array
    {
        $publicUrl = self::base().route('blood-drives.show', ['drive' => $drive], absolute: false);

        return [
            'publicUrl' => $publicUrl,
            'facebookUrl' => 'https://www.facebook.com/sharer/sharer.php?u='.rawurlencode($publicUrl),
        ];
    }

    /**
     * @param  array{venue_name: string, complete_address: string, starts_at: string, ends_at: string, host_name: string, phase: string, banner_url?: ?string}  $drive
     * @param  array{int, int}|null  $bannerSize  the cover photo's width and height; without it a cover photo is named without a size
     * @return array{title: string, description: string, url: string, image: string, width: ?int, height: ?int, alt: string}
     */
    public static function previewMeta(array $drive, string $publicUrl, ?array $bannerSize = null): array
    {
        $venue = 'Blood drive at '.$drive['venue_name'];

        [$title, $description] = match ($drive['phase']) {
            'Cancelled' => ['Cancelled · '.$venue, 'This blood drive has been cancelled.'],
            'Ended' => ['Ended · '.$venue, 'This blood drive has ended.'],
            default => self::scheduledPreview($drive, $venue),
        };

        // R5.5: a drive's own cover photo is the picture its link shows; without one, the stock photo.
        if (filled($drive['banner_url'] ?? null)) {
            return [
                'title' => $title,
                'description' => $description,
                'url' => $publicUrl,
                'image' => $drive['banner_url'],
                // An unknown size is left out of the page, not guessed.
                'width' => $bannerSize[0] ?? null,
                'height' => $bannerSize[1] ?? null,
                'alt' => 'Cover photo of the blood drive at '.$drive['venue_name'],
            ];
        }

        return [
            'title' => $title,
            'description' => $description,
            'url' => $publicUrl,
            'image' => self::base().'/images/landing/community-donors.jpg',
            'width' => 1376,
            'height' => 768,
            'alt' => 'Community blood donors',
        ];
    }

    /**
     * @param  array{complete_address: string, starts_at: string, ends_at: string, host_name: string}  $drive
     * @return array{string, string}
     */
    private static function scheduledPreview(array $drive, string $venue): array
    {
        $start = CarbonImmutable::parse($drive['starts_at'])->setTimezone('Asia/Manila');
        $end = CarbonImmutable::parse($drive['ends_at'])->setTimezone('Asia/Manila');
        $schedule = $start->isSameDay($end)
            ? $start->format('M j, Y').' · '.$start->format('g:i A').'–'.$end->format('g:i A')
            : $start->format('M j, Y, g:i A').' – '.$end->format('M j, Y, g:i A');

        return [
            $venue.' · '.$start->format('M j'),
            sprintf('%s PHT. %s. Hosted by %s.', $schedule, $drive['complete_address'], $drive['host_name']),
        ];
    }

    private static function base(): string
    {
        return rtrim((string) config('app.url'), '/');
    }
}
