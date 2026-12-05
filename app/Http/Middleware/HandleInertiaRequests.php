<?php

namespace App\Http\Middleware;

use App\Support\CurrentUser;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                // Resolved across all role guards, not just the default `web`.
                // A donor is signed in on the `donor` guard, so `$request->user()`
                // alone returned null for them and the landing header never
                // showed them as signed in — with no sign-out available from a
                // public page.
                'user' => CurrentUser::onAnyGuard(),
            ],
        ];
    }
}
