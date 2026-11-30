<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Sopheak\JwtAuth\Models\JwtAccessToken;
use Sopheak\JwtAuth\Services\JwtTokenService;
use Sopheak\JwtAuth\Support\ResponseEnvelope;

$guard = (string) config('sp-jwt-auth.guard', 'api');
$envelope = static fn (array $payload): array => ResponseEnvelope::wrap($payload, (string) config('sp-jwt-auth.token_endpoints.response_envelope', 'raw'));

// Only the signed-in user's own sessions are ever listed or revoked. A session id that
// belongs to someone else answers 404, the same as one that does not exist.
$ownSession = static function (Request $request, string $sessionId) use ($guard): ?JwtAccessToken {
    $user = auth($guard)->user();

    return $user === null ? null : JwtAccessToken::query()
        ->where('user_type', $user::class)
        ->where('user_id', (string) $user->getAuthIdentifier())
        ->where('session_id', $sessionId)
        ->first();
};

Route::prefix(trim((string) config('sp-jwt-auth.session_routes.route_prefix', 'auth/sessions'), '/'))
    ->middleware(array_merge(['auth:' . $guard], (array) config('sp-jwt-auth.session_routes.middleware', [])))
    ->group(static function () use ($guard, $envelope, $ownSession): void {
        // The user's sessions that can still refresh, newest activity first.
        Route::get('/', static function (Request $request, JwtTokenService $jwt) use ($guard, $envelope) {
            $user = auth($guard)->user();
            $current = $user?->token()?->session_id;

            $sessions = $jwt->activeSessionsForUser($user)->map(static fn (JwtAccessToken $token): array => [
                'id' => $token->session_id,
                'current' => $token->session_id === $current,
                'device_id' => $token->device_id,
                'device_name' => $token->device_name,
                'ip_address' => $token->ip_address,
                'user_agent' => $token->user_agent,
                'last_used_at' => $token->last_used_at?->toIso8601String(),
                'created_at' => $token->created_at?->toIso8601String(),
            ])->all();

            return response()->json($envelope(['sessions' => $sessions]));
        });

        // Sign out every other session (this one stays).
        Route::delete('/', static function (JwtTokenService $jwt) use ($guard, $envelope) {
            $user = auth($guard)->user();
            $jwt->revokeAllForUser($user, $user?->token()?->session_id);

            return response()->json($envelope(['revoked' => true]));
        });

        // Sign out every session of one device, this one included when it is on that device.
        Route::delete('/devices/{deviceId}', static function (string $deviceId, JwtTokenService $jwt) use ($guard, $envelope) {
            $user = auth($guard)->user();

            $exists = JwtAccessToken::query()
                ->where('user_type', $user::class)
                ->where('user_id', (string) $user->getAuthIdentifier())
                ->where('device_id', $deviceId)
                ->exists();

            if (! $exists) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            $jwt->revokeDevice($user, $deviceId);

            return response()->json($envelope(['revoked' => true]));
        });

        // Sign out one session by id.
        Route::delete('/{sessionId}', static function (Request $request, string $sessionId, JwtTokenService $jwt) use ($envelope, $ownSession) {
            if ($ownSession($request, $sessionId) === null) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            $jwt->revokeSession($sessionId);

            return response()->json($envelope(['revoked' => true]));
        });
    });
