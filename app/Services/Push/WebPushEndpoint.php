<?php

namespace App\Services\Push;

/**
 * R6.1 (B176): which addresses a browser may give the server to push to. The server posts to whatever address a browser
 * gives it, so an address that is not one of the push services' own (Google's for Chrome and Edge, Mozilla's, Microsoft's,
 * Apple's: config `push.web.allowed_hosts`) would let a donor make the server call any other host, such as an internal
 * one. Only plain `https` on the usual port, with no sign-in in the address, on one of those hosts.
 */
final class WebPushEndpoint
{
    public static function isAllowed(string $endpoint): bool
    {
        $parts = parse_url($endpoint);

        if ($parts === false || ($parts['scheme'] ?? null) !== 'https' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        if (isset($parts['port']) && $parts['port'] !== 443) {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($host === '') {
            return false;
        }

        foreach ((array) config('push.web.allowed_hosts') as $allowed) {
            $allowed = strtolower((string) $allowed);

            // `*.example.com` is any host under it (not example.com itself); anything else is that exact host.
            if (str_starts_with($allowed, '*.') ? str_ends_with($host, substr($allowed, 1)) : $host === $allowed) {
                return true;
            }
        }

        return false;
    }
}
