<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Tests\Feature;

use Override;
use Sopheak\JwtAuth\DTO\TokenContext;
use Sopheak\JwtAuth\DTO\TokenPair;
use Sopheak\JwtAuth\Models\JwtAccessToken;
use Sopheak\JwtAuth\Models\JwtRefreshToken;
use Sopheak\JwtAuth\Services\JwtTokenService;
use Sopheak\JwtAuth\Tests\Fixtures\User;
use Sopheak\JwtAuth\Tests\TestCase;

final class SessionRoutesTest extends TestCase
{
    #[Override]
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('sp-jwt-auth.session_routes.enabled', true);
    }

    private function signIn(User $user, ?string $deviceId = null, ?string $deviceName = null): TokenPair
    {
        $context = $deviceId === null ? TokenContext::make() : new TokenContext(deviceId: $deviceId, deviceName: $deviceName);

        return app(JwtTokenService::class)->issueTokenPair($user, $context);
    }

    private function sessionIdOf(TokenPair $pair): string
    {
        return (string) app(JwtTokenService::class)->validateAccessToken($pair->accessToken)->session_id;
    }

    public function test_it_lists_only_the_users_own_sessions_and_marks_the_current_one(): void
    {
        $user = $this->createUser();
        $other = $this->createUser(['email' => 'other@example.com', 'username' => 'other']);
        $phone = $this->signIn($user, 'phone-1', 'Pixel');
        $laptop = $this->signIn($user);
        $this->signIn($other);

        $response = $this->withToken($phone->accessToken)->getJson('/auth/sessions')->assertOk();

        $sessions = collect($response->json('sessions'));
        $this->assertCount(2, $sessions);
        $this->assertSame([$this->sessionIdOf($phone)], $sessions->where('current', true)->pluck('id')->all());
        $this->assertContains($this->sessionIdOf($laptop), $sessions->pluck('id')->all());
        $this->assertSame('Pixel', $sessions->firstWhere('device_id', 'phone-1')['device_name']);
    }

    public function test_it_requires_authentication(): void
    {
        $this->getJson('/auth/sessions')->assertUnauthorized();
        $this->deleteJson('/auth/sessions')->assertUnauthorized();
        $this->deleteJson('/auth/sessions/' . fake()->uuid())->assertUnauthorized();
    }

    public function test_revoking_one_session_signs_it_out_and_leaves_the_others(): void
    {
        $user = $this->createUser();
        $phone = $this->signIn($user);
        $laptop = $this->signIn($user);
        $laptopSession = $this->sessionIdOf($laptop);

        $this->withToken($phone->accessToken)->deleteJson('/auth/sessions/' . $laptopSession)->assertOk();

        $this->withToken($laptop->accessToken)->getJson('/auth/sessions')->assertUnauthorized();
        $this->withToken($phone->accessToken)->getJson('/auth/sessions')->assertOk()->assertJsonCount(1, 'sessions');
        $this->assertNotNull(JwtRefreshToken::query()->where('session_id', $laptopSession)->value('revoked_at'));
    }

    public function test_a_user_cannot_revoke_another_users_session(): void
    {
        $user = $this->createUser();
        $other = $this->createUser(['email' => 'other@example.com', 'username' => 'other']);
        $mine = $this->signIn($user);
        $theirs = $this->signIn($other);

        $this->withToken($mine->accessToken)->deleteJson('/auth/sessions/' . $this->sessionIdOf($theirs))->assertNotFound();
        $this->withToken($mine->accessToken)->deleteJson('/auth/sessions/' . fake()->uuid())->assertNotFound();

        $this->withToken($theirs->accessToken)->getJson('/auth/sessions')->assertOk();
    }

    public function test_revoke_others_keeps_the_current_session(): void
    {
        $user = $this->createUser();
        $current = $this->signIn($user);
        $second = $this->signIn($user);
        $third = $this->signIn($user);

        $this->withToken($current->accessToken)->deleteJson('/auth/sessions')->assertOk();

        $this->withToken($second->accessToken)->getJson('/auth/sessions')->assertUnauthorized();
        $this->withToken($third->accessToken)->getJson('/auth/sessions')->assertUnauthorized();
        $this->withToken($current->accessToken)->getJson('/auth/sessions')->assertOk()->assertJsonCount(1, 'sessions');
    }

    public function test_revoke_others_never_touches_another_user(): void
    {
        $user = $this->createUser();
        $other = $this->createUser(['email' => 'other@example.com', 'username' => 'other']);
        $mine = $this->signIn($user);
        $theirs = $this->signIn($other);

        $this->withToken($mine->accessToken)->deleteJson('/auth/sessions')->assertOk();

        $this->withToken($theirs->accessToken)->getJson('/auth/sessions')->assertOk();
    }

    public function test_revoking_a_device_signs_out_its_sessions_only(): void
    {
        $user = $this->createUser();
        $current = $this->signIn($user);
        $phone = $this->signIn($user, 'phone-1');
        $tablet = $this->signIn($user, 'tablet-1');

        $this->withToken($current->accessToken)->deleteJson('/auth/sessions/devices/phone-1')->assertOk();

        $this->withToken($phone->accessToken)->getJson('/auth/sessions')->assertUnauthorized();
        $this->withToken($tablet->accessToken)->getJson('/auth/sessions')->assertOk();
    }

    public function test_an_unknown_or_foreign_device_is_not_found(): void
    {
        $user = $this->createUser();
        $other = $this->createUser(['email' => 'other@example.com', 'username' => 'other']);
        $mine = $this->signIn($user);
        $theirs = $this->signIn($other, 'their-phone');

        $this->withToken($mine->accessToken)->deleteJson('/auth/sessions/devices/nope')->assertNotFound();
        $this->withToken($mine->accessToken)->deleteJson('/auth/sessions/devices/their-phone')->assertNotFound();

        $this->withToken($theirs->accessToken)->getJson('/auth/sessions')->assertOk();
        $this->assertSame(1, JwtAccessToken::query()->where('device_id', 'their-phone')->whereNull('revoked_at')->count());
    }
}
