<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Sopheak\JwtAuth\Services\OAuthClientRepository;
use Sopheak\JwtAuth\Services\OAuthServerService;
use Sopheak\JwtAuth\Support\OAuthHttp;
use Sopheak\JwtAuth\Support\OAuthRegistration;
use Sopheak\JwtAuth\Support\OAuthSettings;

Route::prefix((string) config('sp-jwt.oauth_server.route_prefix', 'oauth'))->group(function (): void {
    Route::post('/token', static fn (OAuthServerService $oauth, Request $request) => OAuthHttp::token($oauth, $request));

    if ((bool) config('sp-jwt.oauth_server.device.enabled', false)) {
        Route::post('/device_authorization', static fn (OAuthServerService $oauth, Request $request) => OAuthHttp::deviceAuthorization($oauth, $request));
    }

    if (OAuthSettings::dcrEnabled()) {
        $perMinute = max(1, (int) config('sp-jwt.oauth_server.dcr.rate_limit_per_minute', 10));
        Route::post('/register', static fn (OAuthClientRepository $clients, Request $request): JsonResponse => OAuthRegistration::register($clients, $request))
            ->middleware('throttle:' . $perMinute . ',1,sp-jwt-dcr');
    }

    Route::post('/revoke', static fn (OAuthServerService $oauth, Request $request) => OAuthHttp::revoke($oauth, $request));

    Route::post('/introspect', static fn (OAuthServerService $oauth, Request $request) => OAuthHttp::introspect($oauth, $request));
});
