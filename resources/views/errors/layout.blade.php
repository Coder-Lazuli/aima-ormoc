@php
    $area = in_array(request()->segment(1), ['facility', 'admin', 'donor'], true) ? request()->segment(1) : null;
    [$listingRoute, $listingLabel] = match (request()->segment(1)) {
        'blood-drives' => ['blood-drives.index', 'Browse blood drives'],
        'requests' => ['requests.index', 'View open requests'],
        default => ['facilities.index', 'Find facilities'],
    };
    $canRetry = request()->isMethod('GET') && in_array(trim($__env->yieldContent('code')), ['500', '503'], true);
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · Aima Ormoc</title>
    <link rel="icon" href="{{ asset('images/brand/aima-logo.png') }}">
    <style>
        :root { --bg: #f9fafb; --card: #ffffff; --text: #111827; --muted: #4b5563; --line: #e5e7eb; --accent: #e11d48; }
        @media (prefers-color-scheme: dark) {
            :root { --bg: #0b0f19; --card: #111827; --text: #f3f4f6; --muted: #9ca3af; --line: #1f2937; --accent: #fb7185; }
        }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 16px; background: var(--bg); color: var(--text); font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        main { width: 100%; max-width: 30rem; padding: 32px 24px; background: var(--card); border: 1px solid var(--line); border-radius: 12px; text-align: center; }
        img { width: 48px; height: 48px; }
        .code { margin: 12px 0 0; color: var(--accent); font-weight: 600; letter-spacing: .08em; }
        h1 { margin: 4px 0 8px; font-size: 1.5rem; }
        p { margin: 0 0 24px; color: var(--muted); }
        .actions { display: flex; flex-wrap: wrap; gap: 8px; justify-content: center; }
        a, button { padding: 8px 16px; border-radius: 8px; border: 1px solid var(--line); background: transparent; color: var(--text); font: inherit; text-decoration: none; cursor: pointer; }
        a.primary { background: var(--accent); border-color: var(--accent); color: #fff; }
    </style>
</head>
<body>
    <main>
        <img src="{{ asset('images/brand/aima-logo.png') }}" alt="">
        <p class="code">@yield('code')</p>
        <h1>@yield('title')</h1>
        <p>
            @if (! $area && $__env->hasSection('public-message'))
                @yield('public-message')
            @else
                @yield('message')
            @endif
        </p>
        <div class="actions">
            @if ($area)
                <a class="primary" href="{{ url($area) }}">Go to my home page</a>
                <button type="button" onclick="history.length > 1 ? history.back() : location.assign('{{ url($area) }}')">Go back</button>
            @else
                @if ($canRetry)
                    <a class="primary" href="{{ request()->fullUrl() }}">Try again</a>
                @endif
                <a @class(['primary' => ! $canRetry]) href="{{ route($listingRoute) }}">{{ $listingLabel }}</a>
                <a href="{{ route('home') }}">Go to home page</a>
            @endif
        </div>
    </main>
</body>
</html>
