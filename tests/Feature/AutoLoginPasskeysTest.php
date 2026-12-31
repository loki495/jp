<?php

declare(strict_types=1);

use App\Models\User;
use Tests\TestCase;

/*
 * Intent: the opt-in owner auto-login keeps working, and keeps its safety properties, now that
 * passkeys are installed and trusted proxies are an explicit list instead of '*'. A LAN client (also
 * one forwarded by a trusted proxy) is signed in; a spoofed X-Forwarded-For from an untrusted public
 * peer is not; a signed-in LAN request to the guest-only passkey endpoints is redirected, never a
 * 500; a Cloudflare-routed request without an Access identity stays a guest and still gets options.
 */
beforeEach(function (): void {
    /** @var TestCase $this */
    $this->withoutVite(); // @phpstan-ignore method.protected (Pest binds $this to the TestCase at runtime)

    User::factory()->create(['email' => 'owner@example.com']);
    config(['app.auto_login_lan' => true, 'app.auto_login_email' => 'owner@example.com']);
});

it('still signs the owner in for a direct LAN request', function (): void {
    $this->call('GET', '/', server: ['REMOTE_ADDR' => '192.168.1.50'])->assertOk();

    $this->assertAuthenticated();
    expect(auth()->user()?->email)->toBe('owner@example.com');
});

it('signs the owner in for a LAN client forwarded by a trusted docker proxy', function (): void {
    $this->call('GET', '/', server: ['REMOTE_ADDR' => '172.18.0.17', 'HTTP_X_FORWARDED_FOR' => '192.168.1.50'])
        ->assertOk();

    $this->assertAuthenticated();
});

it('signs the owner in for a LAN client forwarded by the local proxy', function (): void {
    $this->call('GET', '/', server: ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '192.168.1.50'])
        ->assertOk();

    $this->assertAuthenticated();
});

it('ignores a spoofed X-Forwarded-For from an untrusted public peer', function (): void {
    $this->call('GET', '/', server: ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '192.168.1.50'])
        ->assertRedirect('/login');

    $this->assertGuest();
});

it('ignores a spoofed X-Forwarded-For from a peer just outside the trusted docker range', function (): void {
    $this->call('GET', '/', server: ['REMOTE_ADDR' => '172.32.0.1', 'HTTP_X_FORWARDED_FOR' => '192.168.1.50'])
        ->assertRedirect('/login');

    $this->assertGuest();
});

it('redirects a trusted LAN request away from the guest-only passkey options instead of failing', function (): void {
    $response = $this->call('GET', route('passkey.login-options'), server: ['REMOTE_ADDR' => '192.168.1.50']);

    $response->assertRedirect();
    expect($response->getStatusCode())->toBeLessThan(500);
    $this->assertAuthenticated();
});

it('redirects a trusted LAN passkey login post instead of failing', function (): void {
    $response = $this->call('POST', route('passkey.login'), forgedPasskeyAssertion(), server: ['REMOTE_ADDR' => '192.168.1.50']);

    $response->assertRedirect();
    expect($response->getStatusCode())->toBeLessThan(500);
});

it('keeps a Cloudflare-routed request without an Access identity a guest and gives it options', function (): void {
    $response = $this->call('GET', route('passkey.login-options'), server: [
        'REMOTE_ADDR' => '192.168.1.50',
        'HTTP_CF_CONNECTING_IP' => '1.2.3.4',
        'HTTP_CF_RAY' => 'abc123-AMS',
        'HTTP_ACCEPT' => 'application/json',
    ]);

    $response->assertOk()->assertJsonStructure(['options' => ['challenge', 'rpId']]);
    $this->assertGuest();
});

it('shows the login page with the passkey button to a Cloudflare-routed guest', function (): void {
    $this->call('GET', route('login'), server: ['REMOTE_ADDR' => '192.168.1.50', 'HTTP_CF_RAY' => 'abc123-AMS'])
        ->assertOk()
        ->assertSee('Sign in with a passkey');

    $this->assertGuest();
});
