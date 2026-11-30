<?php

declare(strict_types=1);

namespace Sopheak\JwtAuth\Tests\Feature;

use Illuminate\Support\Facades\Event;
use Sopheak\JwtAuth\DTO\TokenContext;
use Sopheak\JwtAuth\Events\NewDeviceLogin;
use Sopheak\JwtAuth\Services\JwtTokenService;
use Sopheak\JwtAuth\Tests\TestCase;

final class NewDeviceLoginTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('sp-jwt-auth.new_device_event', true);
    }

    /**
     * @param array<string, string> $metadata
     */
    private function signIn(object $user, ?string $deviceId = null, array $metadata = []): void
    {
        app(JwtTokenService::class)->issueTokenPair($user, new TokenContext(deviceId: $deviceId, metadata: $metadata));
    }

    public function test_the_first_sign_in_ever_is_not_a_new_device(): void
    {
        Event::fake([NewDeviceLogin::class]);

        $this->signIn($this->createUser(), 'phone-1');

        Event::assertNotDispatched(NewDeviceLogin::class);
    }

    public function test_a_new_device_id_fires_the_event_once(): void
    {
        $user = $this->createUser();
        $this->signIn($user, 'phone-1');

        Event::fake([NewDeviceLogin::class]);
        $this->signIn($user, 'tablet-1');
        $this->signIn($user, 'tablet-1');

        Event::assertDispatchedTimes(NewDeviceLogin::class, 1);
        Event::assertDispatched(NewDeviceLogin::class, fn (NewDeviceLogin $event): bool => $event->user->is($user) && $event->accessToken->device_id === 'tablet-1');
    }

    public function test_a_known_device_does_not_fire_even_after_its_session_was_revoked(): void
    {
        $user = $this->createUser();
        $this->signIn($user, 'phone-1');
        app(JwtTokenService::class)->revokeAllForUser($user);

        Event::fake([NewDeviceLogin::class]);
        $this->signIn($user, 'phone-1');

        Event::assertNotDispatched(NewDeviceLogin::class);
    }

    public function test_without_a_device_id_a_new_ip_or_user_agent_fires(): void
    {
        $user = $this->createUser();
        $home = ['ip_address' => '203.0.113.1', 'user_agent' => 'Firefox'];
        $this->signIn($user, null, $home);

        Event::fake([NewDeviceLogin::class]);
        $this->signIn($user, null, $home);
        Event::assertNotDispatched(NewDeviceLogin::class);

        $this->signIn($user, null, ['ip_address' => '198.51.100.9', 'user_agent' => 'Firefox']);
        $this->signIn($user, null, ['ip_address' => '203.0.113.1', 'user_agent' => 'Safari']);
        Event::assertDispatchedTimes(NewDeviceLogin::class, 2);
    }

    public function test_another_users_history_does_not_make_a_device_known(): void
    {
        $other = $this->createUser(['email' => 'other@example.com', 'username' => 'other']);
        $user = $this->createUser();
        $this->signIn($other, 'shared-pc');
        $this->signIn($user, 'phone-1');

        Event::fake([NewDeviceLogin::class]);
        $this->signIn($user, 'shared-pc');

        Event::assertDispatchedTimes(NewDeviceLogin::class, 1);
    }

    public function test_a_refresh_never_fires_it(): void
    {
        $user = $this->createUser();
        $jwt = app(JwtTokenService::class);
        $pair = $jwt->issueTokenPair($user, new TokenContext(deviceId: 'phone-1'));
        $jwt->issueTokenPair($user, new TokenContext(deviceId: 'tablet-1'));

        Event::fake([NewDeviceLogin::class]);
        $jwt->rotateRefreshToken($pair->refreshToken);

        Event::assertNotDispatched(NewDeviceLogin::class);
    }

    public function test_the_shipped_default_is_off(): void
    {
        $defaults = require __DIR__ . '/../../config/sp-jwt-auth.php';

        $this->assertFalse($defaults['new_device_event']);
    }

    public function test_it_fires_nothing_when_the_option_is_off(): void
    {
        config()->set('sp-jwt-auth.new_device_event', false);
        $user = $this->createUser();
        $this->signIn($user, 'phone-1');

        Event::fake([NewDeviceLogin::class]);
        $this->signIn($user, 'tablet-1');

        Event::assertNotDispatched(NewDeviceLogin::class);
    }
}
