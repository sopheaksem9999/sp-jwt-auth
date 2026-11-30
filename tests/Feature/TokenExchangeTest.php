<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Tests\Feature;

use InvalidArgumentException;
use Illuminate\Support\Facades\Event;
use Override;
use Sopheak\JwtAuth\DTO\OAuthClientData;
use Sopheak\JwtAuth\DTO\OAuthConsentContext;
use Sopheak\JwtAuth\DTO\OAuthTokenResponse;
use Sopheak\JwtAuth\Events\OAuthTokenExchanged;
use Sopheak\JwtAuth\Exceptions\OAuthInvalidClientException;
use Sopheak\JwtAuth\Exceptions\OAuthInvalidGrantException;
use Sopheak\JwtAuth\Exceptions\OAuthInvalidScopeException;
use Sopheak\JwtAuth\Exceptions\OAuthUnsupportedGrantTypeException;
use Sopheak\JwtAuth\Models\OAuthClient;
use Sopheak\JwtAuth\Services\OAuthClientRepository;
use Sopheak\JwtAuth\Services\OAuthServerService;
use Sopheak\JwtAuth\Tests\TestCase;

final class TokenExchangeTest extends TestCase
{
    private const string GRANT = 'urn:ietf:params:oauth:grant-type:token-exchange';

    private const string SUBJECT_TYPE = 'urn:ietf:params:oauth:token-type:access_token';

    #[Override]
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('sp-jwt-auth.oauth_server.enabled', true);
        $app['config']->set('sp-jwt-auth.oauth_server.token_exchange.enabled', true);
    }

    /** @return array{0: OAuthClient, 1: string}
     * @param string[] $grants
     * @param string[] $scopes */
    private function client(array $grants = ['authorization_code', self::GRANT], array $scopes = ['invoices.read', 'invoices.write'], array $from = []): array
    {
        $created = app(OAuthClientRepository::class)->createClient(new OAuthClientData(
            name: 'Client ' . bin2hex(random_bytes(3)),
            redirectUris: ['https://client.test/callback'],
            allowedGrants: $grants,
            allowedScopes: $scopes,
            exchangeSubjectClients: $from,
        ));

        return [$created->client, (string) $created->plaintextSecret];
    }

    /** A user's access token (authorization code flow) with the given scopes.
     * @param string[] $scopes */
    private function userToken(OAuthClient $client, string $secret, array $scopes = ['invoices.read', 'invoices.write']): OAuthTokenResponse
    {
        $service = app(OAuthServerService::class);
        $user = $this->createUser();
        $authorization = $service->validateAuthorizationRequest(request()->create('/oauth/authorize', 'GET', [
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => 'https://client.test/callback',
            'scope' => implode(' ', $scopes),
        ]));
        $code = $service->approveAuthorizationRequest($authorization, $user, new OAuthConsentContext(scopes: $scopes, remember: false));

        return $service->issueTokenFromRequest(request()->create('/oauth/token', 'POST', [
            'grant_type' => 'authorization_code',
            'client_id' => $client->id,
            'client_secret' => $secret,
            'redirect_uri' => 'https://client.test/callback',
            'code' => $code->code,
        ]));
    }

    /**
     * @param array<string, string> $extra
     */
    private function exchange(OAuthClient $client, string $secret, string $subject, array $extra = []): OAuthTokenResponse
    {
        return app(OAuthServerService::class)->issueTokenFromRequest(request()->create('/oauth/token', 'POST', array_replace([
            'grant_type' => self::GRANT,
            'client_id' => $client->id,
            'client_secret' => $secret,
            'subject_token' => $subject,
            'subject_token_type' => self::SUBJECT_TYPE,
        ], $extra)));
    }

    public function test_it_is_off_unless_enabled(): void
    {
        config()->set('sp-jwt-auth.oauth_server.token_exchange.enabled', false);
        [$client, $secret] = $this->client();
        $subject = $this->userToken($client, $secret);

        $this->expectException(OAuthUnsupportedGrantTypeException::class);
        $this->exchange($client, $secret, $subject->accessToken, ['scope' => 'invoices.read']);
    }

    public function test_it_narrows_the_scope_keeps_the_user_and_records_who_acted(): void
    {
        Event::fake([OAuthTokenExchanged::class]);
        [$client, $secret] = $this->client();
        $subject = $this->userToken($client, $secret);
        $service = app(OAuthServerService::class);
        $subjectPrincipal = $service->validateResourceToken($subject->accessToken);

        $exchanged = $this->exchange($client, $secret, $subject->accessToken, ['scope' => 'invoices.read']);
        $principal = $service->validateResourceToken($exchanged->accessToken);

        $this->assertSame(['invoices.read'], $principal->scopes);
        $this->assertSame($subjectPrincipal->userId, $principal->userId);
        $this->assertSame($subjectPrincipal->userType, $principal->userType);
        $this->assertNull($exchanged->refreshToken, 'an exchanged token has no refresh token');
        $this->assertSame(['client_id' => $client->id], $principal->claims['act']);
        $this->assertSame($subjectPrincipal->tokenId, $principal->claims['exchanged_from']);
        $this->assertSame(1, $principal->claims['exchange_depth']);
        $this->assertTrue($service->introspect($exchanged->accessToken)->active);
        Event::assertDispatched(OAuthTokenExchanged::class);
    }

    public function test_without_a_scope_it_inherits_what_the_subject_and_the_client_both_allow(): void
    {
        [$client, $secret] = $this->client(scopes: ['invoices.read', 'invoices.write']);
        $subject = $this->userToken($client, $secret, ['invoices.read']);

        $exchanged = $this->exchange($client, $secret, $subject->accessToken);

        $this->assertSame(['invoices.read'], $exchanged->scopes);
    }

    public function test_a_scope_the_subject_does_not_have_is_refused(): void
    {
        [$client, $secret] = $this->client();
        $subject = $this->userToken($client, $secret, ['invoices.read']);

        $this->expectException(OAuthInvalidScopeException::class);
        $this->exchange($client, $secret, $subject->accessToken, ['scope' => 'invoices.write']);
    }

    public function test_a_scope_the_calling_client_is_not_allowed_is_refused(): void
    {
        [$issuer, $issuerSecret] = $this->client(scopes: ['invoices.read', 'users.admin']);
        [$caller, $callerSecret] = $this->client(scopes: ['invoices.read'], from: [$issuer->id]);
        $subject = $this->userToken($issuer, $issuerSecret, ['invoices.read', 'users.admin']);

        $this->expectException(OAuthInvalidScopeException::class);
        $this->exchange($caller, $callerSecret, $subject->accessToken, ['scope' => 'users.admin']);
    }

    public function test_the_exchanged_token_never_outlives_the_subject(): void
    {
        config()->set('sp-jwt-auth.oauth_server.access_token_ttl_minutes', 5);
        [$client, $secret] = $this->client();
        $subject = $this->userToken($client, $secret);
        config()->set('sp-jwt-auth.oauth_server.access_token_ttl_minutes', 60);

        $exchanged = $this->exchange($client, $secret, $subject->accessToken, ['scope' => 'invoices.read']);

        $this->assertLessThanOrEqual(300, $exchanged->expiresIn);
        $this->assertGreaterThan(0, $exchanged->expiresIn);
    }

    public function test_another_clients_token_is_refused_unless_the_caller_lists_that_client(): void
    {
        [$issuer, $issuerSecret] = $this->client();
        $subject = $this->userToken($issuer, $issuerSecret);
        [$stranger, $strangerSecret] = $this->client();
        [$friend, $friendSecret] = $this->client(from: [$issuer->id]);

        try {
            $this->exchange($stranger, $strangerSecret, $subject->accessToken, ['scope' => 'invoices.read']);
            $this->fail('A client exchanged a token of a client it is not allowed to.');
        } catch (OAuthInvalidGrantException) {
            $this->assertTrue(true);
        }

        $exchanged = $this->exchange($friend, $friendSecret, $subject->accessToken, ['scope' => 'invoices.read']);
        $principal = app(OAuthServerService::class)->validateResourceToken($exchanged->accessToken);

        $this->assertSame($friend->id, $principal->clientId);
        $this->assertSame(['client_id' => $friend->id], $principal->claims['act']);
    }

    public function test_a_client_without_the_grant_is_refused(): void
    {
        [$issuer, $issuerSecret] = $this->client();
        $subject = $this->userToken($issuer, $issuerSecret);
        [$plain, $plainSecret] = $this->client(grants: ['authorization_code']);

        $this->expectException(OAuthInvalidClientException::class);
        $this->exchange($plain, $plainSecret, $subject->accessToken);
    }

    public function test_a_wrong_client_secret_is_refused(): void
    {
        [$client, $secret] = $this->client();
        $subject = $this->userToken($client, $secret);

        $this->expectException(OAuthInvalidClientException::class);
        $this->exchange($client, 'not-the-secret', $subject->accessToken);
    }

    public function test_a_revoked_or_unknown_subject_is_refused(): void
    {
        [$client, $secret] = $this->client();
        $subject = $this->userToken($client, $secret);
        $service = app(OAuthServerService::class);

        foreach (['garbage', 'spoat_x.y'] as $bad) {
            try {
                $this->exchange($client, $secret, $bad);
                $this->fail('An unknown subject token was accepted: ' . $bad);
            } catch (OAuthInvalidGrantException) {
                $this->assertTrue(true);
            }
        }

        $service->revokeToken($subject->accessToken);
        $this->expectException(OAuthInvalidGrantException::class);
        $this->exchange($client, $secret, $subject->accessToken);
    }

    public function test_a_subject_token_type_other_than_access_token_is_refused(): void
    {
        [$client, $secret] = $this->client();
        $subject = $this->userToken($client, $secret);

        $this->expectException(InvalidArgumentException::class);
        $this->exchange($client, $secret, $subject->accessToken, ['subject_token_type' => 'urn:ietf:params:oauth:token-type:jwt']);
    }

    public function test_a_missing_subject_token_is_refused(): void
    {
        [$client, $secret] = $this->client();

        $this->expectException(InvalidArgumentException::class);
        $this->exchange($client, $secret, '');
    }

    public function test_the_chain_depth_is_limited(): void
    {
        config()->set('sp-jwt-auth.oauth_server.token_exchange.max_depth', 2);
        [$client, $secret] = $this->client();
        $first = $this->userToken($client, $secret);

        $second = $this->exchange($client, $secret, $first->accessToken, ['scope' => 'invoices.read']);
        $third = $this->exchange($client, $secret, $second->accessToken, ['scope' => 'invoices.read']);

        $this->expectException(OAuthInvalidGrantException::class);
        $this->exchange($client, $secret, $third->accessToken, ['scope' => 'invoices.read']);
    }

    public function test_the_act_claim_nests_one_level_per_exchange(): void
    {
        [$a, $aSecret] = $this->client();
        [$b, $bSecret] = $this->client(from: [$a->id]);
        $subject = $this->userToken($a, $aSecret);
        $service = app(OAuthServerService::class);

        $once = $this->exchange($b, $bSecret, $subject->accessToken, ['scope' => 'invoices.read']);
        [$c, $cSecret] = $this->client(from: [$b->id]);
        $twice = $this->exchange($c, $cSecret, $once->accessToken, ['scope' => 'invoices.read']);

        $this->assertSame(
            ['client_id' => $c->id, 'act' => ['client_id' => $b->id]],
            $service->validateResourceToken($twice->accessToken)->claims['act'],
        );
    }

    public function test_a_machine_subject_without_a_user_can_be_narrowed(): void
    {
        [$client, $secret] = $this->client(grants: ['client_credentials', self::GRANT]);
        $service = app(OAuthServerService::class);
        $subject = $service->issueTokenFromRequest(request()->create('/oauth/token', 'POST', [
            'grant_type' => 'client_credentials',
            'client_id' => $client->id,
            'client_secret' => $secret,
            'scope' => 'invoices.read invoices.write',
        ]));

        $exchanged = $this->exchange($client, $secret, $subject->accessToken, ['scope' => 'invoices.read']);

        $this->assertNull($service->validateResourceToken($exchanged->accessToken)->userId);
        $this->assertSame(['invoices.read'], $exchanged->scopes);
    }

    public function test_over_http_it_answers_rfc_errors_and_a_token(): void
    {
        [$client, $secret] = $this->client();
        $subject = $this->userToken($client, $secret, ['invoices.read']);
        $body = [
            'grant_type' => self::GRANT,
            'client_id' => $client->id,
            'client_secret' => $secret,
            'subject_token' => $subject->accessToken,
            'subject_token_type' => self::SUBJECT_TYPE,
        ];

        $this->postJson('/oauth/token', $body + ['scope' => 'invoices.read'])
            ->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('scope', 'invoices.read')
            ->assertJsonMissingPath('refresh_token')
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->postJson('/oauth/token', $body + ['scope' => 'invoices.write'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_scope');

        $this->postJson('/oauth/token', array_replace($body, ['subject_token' => 'garbage']))
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->postJson('/oauth/token', array_replace($body, ['subject_token_type' => 'nope']))
            ->assertStatus(400)->assertJsonPath('error', 'invalid_request');

        $this->postJson('/oauth/token', array_replace($body, ['client_secret' => 'wrong']))
            ->assertStatus(401)->assertJsonPath('error', 'invalid_client');
    }
}
