<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ProtegerSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('espaces.hotes') && $request->routeIs('register.store', 'login.store')) {
            $request->merge(['remember' => false]);
        }
        if ($request->routeIs('verification.verify', 'password.update', 'password.email')) {
            $request->session()->forget('demonstration.courrier');
        }
        abort_if($request->routeIs('two-factor.enable') && $request->boolean('force'), 403);
        if ($request->routeIs('two-factor.login.store') && $id = $request->session()->get('login.id')) {
            $response = DB::transaction(function () use ($request, $next, $id): Response {
                $compte = User::query()->whereKey($id)->lockForUpdate()->first();
                if (! $compte?->hasEnabledTwoFactorAuthentication()
                    || $request->session()->get('login.expiration', 0) <= now()->timestamp
                    || $request->session()->get('login.version') !== $compte->authVersion()) {
                    $request->session()->forget('login');

                    return redirect()->route('login')->withErrors(['email' => 'La demande a expiré. Reconnectez-vous.']);
                }

                return $next($request);
            });
        } else {
            $response = $next($request);
        }

        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }
}
