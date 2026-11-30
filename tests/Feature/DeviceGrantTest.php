<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Override;
use Sopheak\JwtAuth\DTO\OAuthClientData;
use Sopheak\JwtAuth\DTO\OAuthConsentContext;
use Sopheak\JwtAuth\DTO\OAuthDeviceAuthorization;
use Sopheak\JwtAuth\Events\OAuthDeviceCodeApproved;
use Sopheak\JwtAuth\Events\OAuthDeviceCodeDenied;
use Sopheak\JwtAuth\Exceptions\OAuthAccessDeniedException;
use Sopheak\JwtAuth\Exceptions\OAuthAuthorizationPendingException;
use Sopheak\JwtAuth\Exceptions\OAuthExpiredTokenException;
use Sopheak\JwtAuth\Exceptions\OAuthInvalidClientException;
use Sopheak\JwtAuth\Exceptions\OAuthInvalidGrantException;
use Sopheak\JwtAuth\Exceptions\OAuthInvalidScopeException;
use Sopheak\JwtAuth\Exceptions\OAuthSlowDownException;
use Sopheak\JwtAuth\Exceptions\OAuthUnsupportedGrantTypeException;
use Sopheak\JwtAuth\Models\OAuthClient;
use Sopheak\JwtAuth\Services\OAuthClientRepository;
use Sopheak\JwtAuth\Services\OAuthServerService;
use Sopheak\JwtAuth\Tests\TestCase;

final class DeviceGrantTest extends TestCase
{
    private const string GRANT = 'urn:ietf:params:oauth:grant-type:device_code';

    #[Override]
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('sp-jwt-auth.oauth_server.enabled', true);
        $app['config']->set('sp-jwt-auth.oauth_server.device.enabled', true);
        $app['config']->set('sp-jwt-auth.oauth_server.device.verification_uri', 'https://app.test/device');
    }

    /** @return array{0: OAuthClient, 1: string|null}
     * @param string[] $grants
     * @param string[] $scopes */
    private function client(bool $confidential = false, array $grants = [self::GRANT, 'refresh_token'], array $scopes = ['invoices.read', 'invoices.write']): array
    {
        $created = app(OAuthClientRepository::class)->createClient(new OAuthClientData(
            name: 'CLI ' . bin2hex(random_bytes(3)),
            allowedGrants: $grants,
            allowedScopes: $scopes,
            confidential: $confidential,
        ));

        return [$created->client, $created->plaintextSecret];
    }

    private function request(OAuthClient $client, ?string $secret = null, string $scope = 'invoices.read'): OAuthDeviceAuthorization
    {
        return app(OAuthServerService::class)->requestDeviceAuthorization(request()->create('/oauth/device_authorization', 'POST', array_filter([
            'client_id' => $client->id,
            'client_secret' => $secret,
            'scope' => $scope,
        ])));
    }

    private function poll(OAuthClient $client, string $deviceCode, ?string $secret = null): mixed
    {
        return app(OAuthServerService::class)->issueTokenFromRequest(request()->create('/oauth/token', 'POST', array_filter([
            'grant_type' => self::GRANT,
            'client_id' => $client->id,
            'client_secret' => $secret,
            'device_code' => $deviceCode,
        ])));
    }

    public function test_it_is_off_unless_enabled(): void
    {
        config()->set('sp-jwt-auth.oauth_server.device.enabled', false);
        [$client] = $this->client();

        $this->expectException(OAuthUnsupportedGrantTypeException::class);
        $this->request($client);
    }

    public function test_the_request_returns_the_rfc_8628_fields_and_stores_only_hashes(): void
    {
        [$client] = $this->client();
        $auth = $this->request($client);
        $payload = $auth->toArray();

        $this->assertMatchesRegularExpression('/^[BCDFGHJKLMNPQRSTVWXZ]{4}-[BCDFGHJKLMNPQRSTVWXZ]{4}$/', $payload['user_code']);
        $this->assertSame('https://app.test/device', $payload['verification_uri']);
        $this->assertSame('https://app.test/device?user_code=' . $payload['user_code'], $payload['verification_uri_complete']);
        $this->assertSame(900, $payload['expires_in']);
        $this->assertSame(5, $payload['interval']);

        $rows = json_encode(DB::table('sp_oauth_device_codes')->get()->all());
        $this->assertStringNotContainsString($payload['device_code'], (string) $rows);
        $this->assertStringNotContainsString(str_replace('-', '', $payload['user_code']), (string) $rows);
    }

    public function test_a_scope_the_client_may_not_have_is_refused(): void
    {
        [$client] = $this->client(scopes: ['invoices.read']);

        $this->expectException(OAuthInvalidScopeException::class);
        $this->request($client, scope: 'invoices.write');
    }

    public function test_a_client_without_the_grant_is_refused(): void
    {
        [$client] = $this->client(grants: ['authorization_code']);

        $this->expectException(OAuthInvalidClientException::class);
        $this->request($client);
    }

    public function test_a_confidential_client_needs_its_secret(): void
    {
        [$client, $secret] = $this->client(confidential: true);

        $this->assertInstanceOf(OAuthDeviceAuthorization::class, $this->request($client, $secret));

        $this->expectException(OAuthInvalidClientException::class);
        $this->request($client, 'wrong');
    }

    public function test_polling_before_approval_is_authorization_pending(): void
    {
        [$client] = $this->client();
        $auth = $this->request($client);

        $this->expectException(OAuthAuthorizationPendingException::class);
        $this->poll($client, $auth->deviceCode);
    }

    public function test_polling_faster_than_the_interval_is_slow_down_and_the_interval_grows(): void
    {
        [$client] = $this->client();
        $auth = $this->request($client);

        try {
            $this->poll($client, $auth->deviceCode);
        } catch (OAuthAuthorizationPendingException) {
        }

        try {
            $this->poll($client, $auth->deviceCode);
            $this->fail('A poll inside the interval was not slowed down.');
        } catch (OAuthSlowDownException) {
            $this->assertSame(10, (int) DB::table('sp_oauth_device_codes')->value('interval_seconds'));
        }

        $this->travel(11)->seconds();
        $this->expectException(OAuthAuthorizationPendingException::class);
        $this->poll($client, $auth->deviceCode);
    }

    public function test_after_approval_the_poll_returns_tokens_once(): void
    {
        Event::fake([OAuthDeviceCodeApproved::class]);
        [$client] = $this->client();
        $user = $this->createUser();
        $auth = $this->request($client);
        $service = app(OAuthServerService::class);

        $service->approveDeviceCode($auth->userCode, $user);
        $this->travel(6)->seconds();
        $token = $this->poll($client, $auth->deviceCode);

        $principal = $service->validateResourceToken($token->accessToken);
        $this->assertSame('Bearer', $token->tokenType);
        $this->assertSame(['invoices.read'], $token->scopes);
        $this->assertNotNull($token->refreshToken, 'the client may refresh, so it gets a refresh token');
        $this->assertSame((string) $user->getAuthIdentifier(), $principal->userId);
        $this->assertSame($user::class, $principal->userType);
        Event::assertDispatched(OAuthDeviceCodeApproved::class);

        $this->travel(6)->seconds();
        $this->expectException(OAuthInvalidGrantException::class);
        $this->poll($client, $auth->deviceCode);
    }

    public function test_the_user_code_is_accepted_in_any_case_and_with_or_without_the_dash(): void
    {
        [$client] = $this->client();
        $this->createUser();
        $service = app(OAuthServerService::class);

        foreach ([strtolower(...), fn (string $c): string => str_replace('-', '', $c), fn (string $c): string => ' ' . $c . ' '] as $variant) {
            $auth = $this->request($client);
            $request = $service->resolveDeviceUserCode($variant($auth->userCode), 'test');

            $this->assertSame($client->id, $request->client->id);
            $this->assertSame(['invoices.read'], $request->scopes);
        }
    }

    public function test_the_approver_can_narrow_the_scope_but_not_widen_it(): void
    {
        [$client] = $this->client();
        $user = $this->createUser();
        $service = app(OAuthServerService::class);

        $auth = $this->request($client, scope: 'invoices.read invoices.write');
        $service->approveDeviceCode($auth->userCode, $user, new OAuthConsentContext(scopes: ['invoices.read'], remember: false));
        $this->travel(6)->seconds();
        $this->assertSame(['invoices.read'], $this->poll($client, $auth->deviceCode)->scopes);

        $other = $this->request($client, scope: 'invoices.read');
        $this->expectException(OAuthInvalidScopeException::class);
        $service->approveDeviceCode($other->userCode, $user, new OAuthConsentContext(scopes: ['invoices.read', 'invoices.write'], remember: false));
    }

    public function test_a_denied_request_is_access_denied(): void
    {
        Event::fake([OAuthDeviceCodeDenied::class]);
        [$client] = $this->client();
        $auth = $this->request($client);

        app(OAuthServerService::class)->denyDeviceCode($auth->userCode, $this->createUser());
        $this->travel(6)->seconds();

        Event::assertDispatched(OAuthDeviceCodeDenied::class);
        $this->expectException(OAuthAccessDeniedException::class);
        $this->poll($client, $auth->deviceCode);
    }

    public function test_an_expired_code_is_expired_token_and_can_no_longer_be_approved(): void
    {
        [$client] = $this->client();
        $auth = $this->request($client);
        $service = app(OAuthServerService::class);
        $this->travel(16)->minutes();

        try {
            $service->approveDeviceCode($auth->userCode, $this->createUser());
            $this->fail('An expired code was approved.');
        } catch (OAuthInvalidGrantException) {
        }

        $this->expectException(OAuthExpiredTokenException::class);
        $this->poll($client, $auth->deviceCode);
    }

    public function test_another_clients_or_a_wrong_device_code_is_invalid_grant(): void
    {
        [$client] = $this->client();
        [$other] = $this->client();
        $auth = $this->request($client);

        foreach ([[$other, $auth->deviceCode], [$client, 'nope'], [$client, 'spdc_unknown.' . str_repeat('a', 64)]] as [$who, $code]) {
            try {
                $this->poll($who, $code);
                $this->fail('A wrong device code or client was accepted.');
            } catch (OAuthInvalidGrantException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_an_unknown_user_code_is_refused_and_repeated_guessing_is_throttled(): void
    {
        RateLimiter::clear('sp-oauth-device:guesser');
        [$client] = $this->client();
        $auth = $this->request($client);
        $service = app(OAuthServerService::class);

        foreach (range(1, 5) as $ignored) {
            try {
                $service->resolveDeviceUserCode('BBBB-BBBB', 'guesser');
                $this->fail('A made-up user code was accepted.');
            } catch (OAuthInvalidGrantException) {
            }
        }

        try {
            $service->resolveDeviceUserCode($auth->userCode, 'guesser');
            $this->fail('The right code worked for a throttled guesser.');
        } catch (OAuthInvalidGrantException $oAuthInvalidGrantException) {
            $this->assertStringContainsString('Too many', $oAuthInvalidGrantException->getMessage());
        }

        $this->assertSame($client->id, $service->resolveDeviceUserCode($auth->userCode, 'someone-else')->client->id);
    }

    public function test_over_http_it_answers_rfc_bodies(): void
    {
        [$client] = $this->client();

        $response = $this->postJson('/oauth/device_authorization', ['client_id' => $client->id, 'scope' => 'invoices.read'])
            ->assertOk()
            ->assertJsonStructure(['device_code', 'user_code', 'verification_uri', 'verification_uri_complete', 'expires_in', 'interval'])
            ->assertHeader('Cache-Control', 'no-store, private');

        $poll = ['grant_type' => self::GRANT, 'client_id' => $client->id, 'device_code' => $response->json('device_code')];

        $this->postJson('/oauth/token', $poll)->assertStatus(400)->assertJsonPath('error', 'authorization_pending');
        $this->postJson('/oauth/token', $poll)->assertStatus(400)->assertJsonPath('error', 'slow_down');

        $this->postJson('/oauth/device_authorization', ['client_id' => $client->id, 'scope' => 'nope'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_scope');
        $this->postJson('/oauth/device_authorization', ['client_id' => 'unknown'])
            ->assertStatus(401)->assertJsonPath('error', 'invalid_client');
    }
}
