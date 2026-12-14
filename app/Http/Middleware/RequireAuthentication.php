<?php

namespace App\Http\Middleware;

use App\Enums\AuthenticationRequired;
use App\Models\User;
use Closure;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

class RequireAuthentication
{
    private const array LOCAL_SUBNETS = [
        '127.0.0.0/8',
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
        '169.254.0.0/16',
        '::1/128',
        'fe80::/10',
        'fc00::/7',
        'fec0::/10',
    ];

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::check()) {
            return $next($request);
        }

        $authenticationRequired = AuthenticationRequired::current();

        if ($authenticationRequired === AuthenticationRequired::External) {
            Auth::setUser(new GenericUser(['id' => 0, 'remember_token' => null]));
            $request->attributes->set('auth_bypassed', true);

            return $next($request);
        }

        $user = User::query()->first();

        if ($user === null) {
            return to_route('setup');
        }

        if ($authenticationRequired === AuthenticationRequired::DisabledForLocalAddresses && $this->isDirectLocalRequest($request)) {
            Auth::setUser($user);
            $request->attributes->set('auth_bypassed', true);

            return $next($request);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect()->guest(route('login'));
    }

    private function isDirectLocalRequest(Request $request): bool
    {
        $ip = $request->ip();

        return $ip !== null
            && ! $request->headers->has('X-Forwarded-For')
            && IpUtils::checkIp($this->unmapIpv4($ip), self::LOCAL_SUBNETS);
    }

    private function unmapIpv4(string $ip): string
    {
        $ipv4 = Str::after(Str::lower($ip), '::ffff:');

        return Str::startsWith(Str::lower($ip), '::ffff:') && filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            ? $ipv4
            : $ip;
    }
}
