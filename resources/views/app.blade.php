<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title inertia>{{ config('app.name', 'Laravel') }}</title>
        <link rel="icon" type="image/png" href="{{ asset('images/brand/aima-logo.png') }}">

        @routes
        @viteReactRefresh
        @vite(['resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        @isset($meta)
            {{-- Link previews are rendered here for crawlers that do not run JavaScript. --}}
            <meta property="og:type" content="website">
            <meta property="og:site_name" content="AIMA ORMOC">
            <meta property="og:title" content="{{ $meta['title'] }}">
            <meta property="og:description" content="{{ $meta['description'] }}">
            <meta property="og:url" content="{{ $meta['url'] }}">
            <meta property="og:image" content="{{ $meta['image'] }}">
            {{-- A size the page does not know is left out (null); a page that names no size at all gets the share banner's 1200 x 630. --}}
            @if (! array_key_exists('width', $meta) || ($meta['width'] !== null && $meta['height'] !== null))
                <meta property="og:image:width" content="{{ $meta['width'] ?? 1200 }}">
                <meta property="og:image:height" content="{{ $meta['height'] ?? 630 }}">
            @endif
            <meta property="og:image:alt" content="{{ $meta['alt'] }}">
        @endisset
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
