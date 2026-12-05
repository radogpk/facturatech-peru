<?php

namespace App\Http\Middleware;

use App\Support\Subscription;
use App\Support\SupportMode;
use Illuminate\Foundation\Inspiring;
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
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

        return array_merge(parent::share($request), [
            ...parent::share($request),
            'name' => config('app.name'),
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            'auth' => [
                'user' => $request->user(),
            ],
            'canRegister' => (bool) config('auth.registration_enabled'),
            'companySuspension' => function () use ($request) {
                $company = $request->user()?->company;

                return $company && ! $company->is_active
                    ? ['reason' => $company->suspended_reason]
                    : null;
            },
            // Only the merchant's admins see it: they are the ones who renew.
            'subscriptionNotice' => function () use ($request) {
                $user = $request->user();
                if (! $user?->company || $user->role !== 'admin') {
                    return null;
                }
                $state = Subscription::state($user->company);

                return in_array($state['status'], ['due_soon', 'expired'], true) ? $state : null;
            },
            'support' => function () use ($request) {
                $state = $request->attributes->get('support_admin') ? SupportMode::active($request) : null;

                return $state ? [
                    'company' => $request->user()?->company?->razon_social,
                    'as' => $request->user()?->email,
                    'minutes_left' => max(1, (int) ceil(($state['expires_at'] - now()->getTimestamp()) / 60)),
                ] : null;
            },
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ]);
    }
}
