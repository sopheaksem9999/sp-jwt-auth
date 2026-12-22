<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Tests\Feature;

use Override;
use Sopheak\JwtAuth\DTO\OAuthClientData;
use Sopheak\JwtAuth\DTO\OAuthConsentContext;
use Sopheak\JwtAuth\Exceptions\OAuthInvalidTargetException;
use Sopheak\JwtAuth\Models\OAuthClient;
use Sopheak\JwtAuth\Services\OAuthClientRepository;
use Sopheak\JwtAuth\Services\OAuthServerService;
use Sopheak\JwtAuth\Tests\TestCase;
use Throwable;

/**
 * What an MCP connector needs from the authorization server: RFC 8414 metadata,
 * RFC 7591 registration and RFC 8707 resource binding.
 */
final class OAuthConnectorTest extends TestCase
{
    private const string RESOURCE = 'https://api.example.com/api/v1/mcp';

    private const string CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

    private const string VERIFIER = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    #[Override]
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('sp-jwt.oauth_server.enabled', true);
        $app['config']->set('sp-jwt.oauth_server.issuer', 'https://api.example.com');
        $app['config']->set('sp-jwt.oauth_server.authorization_endpoint', 'https://app.example.com/oauth/authorize');
        $app['config']->set('sp-jwt.oauth_server.dcr.enabled', true);
        $app['config']->set('sp-jwt.oauth_server.dcr.allowed_scopes', 'mcp:read,mcp:write');
        $app['config']->set('sp-jwt.oauth_server.dcr.rate_limit_per_minute', 30);
        $app['config']->set('sp-jwt.oauth_server.resources', self::RESOURCE . ',https://api.example.com/other');
    }

    public function test_both_metadata_documents_describe_the_server(): void
    {
        foreach (['/.well-known/oauth-authorization-server', '/.well-known/openid-configuration'] as $uri) {
            $this->getJson($uri)->assertOk()->assertExactJson([
                'issuer' => 'https://api.example.com',
                'authorization_endpoint' => 'https://app.example.com/oauth/authorize',
                'token_endpoint' => url('/oauth/token'),
                'registration_endpoint' => url('/oauth/register'),
                'revocation_endpoint' => url('/oauth/revoke'),
                'response_types_supported' => ['code'],
                'grant_types_supported' => ['authorization_code', 'refresh_token'],
                'code_challenge_methods_supported' => ['S256'],
                'token_endpoint_auth_methods_supported' => ['none'],
                'scopes_supported' => ['mcp:read', 'mcp:write'],
            ]);
        }
    }

    public function test_registration_creates_a_public_client_capped_to_the_allowed_scopes(): void
    {
        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => [self::CALLBACK, 'http://localhost:6274/callback', 'http://127.0.0.1/cb', 'http://[::1]:8080/cb'],
            'scope' => 'mcp:read admin',
        ])->assertCreated();

        $response->assertJsonPath('token_endpoint_auth_method', 'none')->assertJsonPath('scope', 'mcp:read');
        $this->assertNull($response->json('client_secret'));

        $client = OAuthClient::query()->findOrFail($response->json('client_id'));
        $this->assertFalse($client->confidential);
        $this->assertFalse($client->first_party);
        $this->assertSame(['authorization_code', 'refresh_token'], $client->allowed_grants);
        $this->assertSame(['mcp:read'], $client->allowed_scopes);
    }

    public function test_registration_without_a_scope_gets_every_allowed_scope(): void
    {
        $this->postJson('/oauth/register', ['redirect_uris' => [self::CALLBACK]])
            ->assertCreated()
            ->assertJsonPath('scope', 'mcp:read mcp:write');
    }

    public function test_registration_refuses_unsafe_redirect_uris(): void
    {
        $unsafe = [
            'http://example.com/cb', 'https://*.example.com/cb', 'https://example.com/cb#x', 'https://example.com/cb#',
            'https://user:pw@example.com/cb', 'myapp://cb', 'https:///cb', 'https://example.com\\@evil.com/cb', ' https://example.com/cb', '',
        ];
        foreach ($unsafe as $uri) {
            $this->postJson('/oauth/register', ['redirect_uris' => [$uri]])
                ->assertStatus(400)
                ->assertJsonPath('error', 'invalid_redirect_uri');
        }

        $this->postJson('/oauth/register', ['redirect_uris' => []])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
        $this->postJson('/oauth/register', ['redirect_uris' => [self::CALLBACK], 'token_endpoint_auth_method' => 'client_secret_basic'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_client_metadata');
        $this->assertSame(0, OAuthClient::query()->count());
    }

    public function test_registration_can_be_limited_to_named_redirect_hosts(): void
    {
        config()->set('sp-jwt.oauth_server.dcr.allowed_redirect_hosts', 'claude.ai');

        $this->postJson('/oauth/register', ['redirect_uris' => [self::CALLBACK]])->assertCreated();
        $this->postJson('/oauth/register', ['redirect_uris' => ['https://evil.example/cb']])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_redirect_uri');
    }

    public function test_registration_is_rate_limited(): void
    {
        for ($i = 0; $i < 30; ++$i) {
            $this->postJson('/oauth/register', ['redirect_uris' => []])->assertStatus(400);
        }

        $this->postJson('/oauth/register', ['redirect_uris' => [self::CALLBACK]])->assertStatus(429);
    }

    public function test_a_resource_is_bound_to_the_tokens_and_survives_refresh(): void
    {
        $client = $this->connectorClient('mcp:read');
        $token = $this->exchange($client, $this->code($client, self::RESOURCE), self::RESOURCE);

        $this->assertSame(self::RESOURCE, app(OAuthServerService::class)->validateResourceToken($token->accessToken)->resource);

        $refreshed = $this->token(['grant_type' => 'refresh_token', 'client_id' => $client->id, 'refresh_token' => $token->refreshToken]);
        $this->assertSame(self::RESOURCE, app(OAuthServerService::class)->validateResourceToken($refreshed->accessToken)->resource);

        $this->assertInvalidTarget(fn (): mixed => $this->token([
            'grant_type' => 'refresh_token',
            'client_id' => $client->id,
            'refresh_token' => $refreshed->refreshToken,
            'resource' => 'https://api.example.com/other',
        ]));
    }

    public function test_an_unknown_or_malformed_resource_is_refused_at_authorize(): void
    {
        $client = $this->connectorClient('mcp:read');

        foreach (['https://elsewhere.example/mcp', self::RESOURCE . '#x', 'mcp', self::RESOURCE . '/'] as $resource) {
            $this->assertInvalidTarget(fn (): mixed => $this->code($client, $resource));
        }
    }

    public function test_the_token_request_cannot_change_the_resource_of_the_code(): void
    {
        $client = $this->connectorClient('mcp:read');

        $this->assertInvalidTarget(fn (): mixed => $this->exchange($client, $this->code($client, self::RESOURCE), 'https://api.example.com/other'));
        $this->assertInvalidTarget(fn (): mixed => $this->exchange($client, $this->code($client, null), self::RESOURCE));
    }

    public function test_a_resource_can_be_required(): void
    {
        config()->set('sp-jwt.oauth_server.require_resource', true);
        $client = $this->connectorClient('mcp:read');

        $this->assertInvalidTarget(fn (): mixed => $this->code($client, null));
    }

    public function test_without_configured_resources_the_parameter_is_ignored_as_before(): void
    {
        config()->set('sp-jwt.oauth_server.resources', '');
        $client = $this->connectorClient('mcp:read');

        $token = $this->exchange($client, $this->code($client, 'https://anything.example/mcp'), 'https://anything.example/mcp');

        $this->assertNull(app(OAuthServerService::class)->validateResourceToken($token->accessToken)->resource);
    }

    public function test_unlisted_scopes_are_ignored_only_when_opted_in_and_nothing_is_configured(): void
    {
        $client = app(OAuthClientRepository::class)->createClient(new OAuthClientData(name: 'No scopes', redirectUris: [self::CALLBACK], confidential: false))->client;

        $this->assertNotNull($this->thrown(fn (): mixed => $this->code($client, null, 'openid offline_access')));

        config()->set('sp-jwt.oauth_server.accept_unlisted_scopes', true);
        $token = $this->exchange($client, $this->code($client, null, 'openid offline_access'), null);
        $this->assertSame([], app(OAuthServerService::class)->validateResourceToken($token->accessToken)->scopes);

        $scoped = $this->connectorClient('mcp:read');
        $this->assertNotNull($this->thrown(fn (): mixed => $this->code($scoped, null, 'openid')));
    }

    private function connectorClient(string $scope): OAuthClient
    {
        return app(OAuthClientRepository::class)->createClient(new OAuthClientData(
            name: 'Connector',
            redirectUris: [self::CALLBACK],
            allowedScopes: [$scope],
            confidential: false,
        ))->client;
    }

    private function code(OAuthClient $client, ?string $resource, string $scope = 'mcp:read'): string
    {
        $challenge = rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '=');
        $request = app(OAuthServerService::class)->validateAuthorizationRequest(request()->create('/oauth/authorize', 'GET', array_filter([
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => self::CALLBACK,
            'scope' => $scope,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'resource' => $resource,
        ])));
        $user = $this->createUser(['email' => uniqid() . '@example.com', 'username' => uniqid()]);

        return app(OAuthServerService::class)->approveAuthorizationRequest($request, $user, new OAuthConsentContext(scopes: $request->scopes))->code;
    }

    private function exchange(OAuthClient $client, string $code, ?string $resource): object
    {
        return $this->token(array_filter([
            'grant_type' => 'authorization_code',
            'client_id' => $client->id,
            'redirect_uri' => self::CALLBACK,
            'code' => $code,
            'code_verifier' => self::VERIFIER,
            'resource' => $resource,
        ]));
    }

    /** @param array<string, string> $body */
    private function token(array $body): object
    {
        return app(OAuthServerService::class)->issueTokenFromRequest(request()->create('/oauth/token', 'POST', $body));
    }

    private function thrown(callable $call): ?Throwable
    {
        try {
            $call();
        } catch (Throwable $throwable) {
            return $throwable;
        }

        return null;
    }

    private function assertInvalidTarget(callable $call): void
    {
        $thrown = $this->thrown($call);
        $this->assertSame(OAuthInvalidTargetException::class, $thrown instanceof Throwable ? $thrown::class : null, (string) $thrown?->getMessage());
    }
}
