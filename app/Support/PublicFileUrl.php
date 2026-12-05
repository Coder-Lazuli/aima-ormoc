<?php

namespace App\Support;

/**
 * The URL of a file on the public disk, as the browser should ask for it.
 *
 * The disk builds URLs from APP_URL, which is not the host the app is opened on when it
 * runs on another port or a vhost, and the file then does not load. This rebuilds a URL
 * that was built from APP_URL on the request's own host, still as a full URL (a table's
 * image column reads a bare path as a file on a disk). A URL on another host, such as a
 * CDN, is left as it is.
 */
final class PublicFileUrl
{
    public static function forRequest(string $url): string
    {
        $root = rtrim((string) config('app.url'), '/');

        return $root !== '' && str_starts_with($url, $root.'/')
            ? asset(ltrim(substr($url, strlen($root)), '/'))
            : $url;
    }
}
