<?php

declare(strict_types=1);

use App\Models\User;
use Livewire\Volt\Volt;
use Tests\TestCase;

/*
 * Intent: the passkey sign-in surface on the login page and the two guest endpoints
 * (passkey.login-options, passkey.login). Happy path: the page exposes the passkey area and the
 * options endpoint returns browser-ready JSON bound to the APP_URL host and stores a challenge in
 * the session. Sad paths: every malformed, forged or session-less assertion is a handled 422 (never
 * a 500) and leaves the user a guest; signed-in users are bounced by the guest middleware; the
 * throttle (6 per minute) is enforced. No real WebAuthn ceremony is performed here (the runner
 * does that in a browser with a virtual authenticator).
 */

beforeEach(function (): void {
    /** @var TestCase $this */
    $this->withoutVite(); // @phpstan-ignore method.protected (Pest binds $this to the TestCase at runtime)
});

describe('login page', function (): void {
    test('shows the passkey area wired to the login-options and login routes', function (): void {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee(route('passkey.login-options'), false)
            ->assertSee(route('passkey.login'), false);
    });

    test('shows the passkey button label', function (): void {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('Sign in with a passkey');
    });

    test('keeps the password form next to the passkey area', function (): void {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('Email')
            ->assertSee('Password');
    });

    test('password login still works with the passkey feature installed', function (): void {
        $user = User::factory()->create();

        Volt::test('auth.login')
            ->set('email', $user->email)
            ->set('password', 'password')
            ->call('login')
            ->assertHasNoErrors()
            ->assertRedirect(route('home', absolute: false));

        $this->assertAuthenticatedAs($user);
    });
});

describe('login options endpoint', function (): void {
    test('returns json options whose rpId is the host of APP_URL', function (): void {
        $response = $this->getJson(route('passkey.login-options'))
            ->assertOk()
            ->assertJsonStructure(['options' => ['challenge', 'rpId']]);

        $challenge = $response->json('options.challenge');

        expect($response->json('options.rpId'))
            ->toBe(parse_url((string) config('app.url'), PHP_URL_HOST))
            ->toBe('localhost')
            ->and($challenge)->toBeString()
            ->and($challenge !== '')->toBeTrue();
    });

    test('stores the challenge in the session', function (): void {
        $this->getJson(route('passkey.login-options'))->assertOk();

        $this->assertNotNull(session('passkey.verification_options'));
    });

    test('issues a fresh challenge on every request', function (): void {
        $first = $this->getJson(route('passkey.login-options'))->assertOk()->json('options.challenge');
        $second = $this->getJson(route('passkey.login-options'))->assertOk()->json('options.challenge');

        expect($first)->not->toBe($second);
    });

    test('is reachable without a session or a password confirmation', function (): void {
        $this->assertGuest();

        $this->getJson(route('passkey.login-options'))->assertOk();
    });

    test('redirects an already signed-in user instead of issuing options', function (): void {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('passkey.login-options'))
            ->assertRedirect();

        $this->assertAuthenticatedAs($user);
    });
});

describe('login with an invalid assertion', function (): void {
    test('rejects an empty body with a validation error', function (): void {
        $this->postJson(route('passkey.login'), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential']);

        $this->assertGuest();
    });

    test('rejects a credential missing its id', function (): void {
        $payload = forgedPasskeyAssertion();
        unset($payload['credential']['id']);

        $this->postJson(route('passkey.login'), $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential.id']);

        $this->assertGuest();
    });

    test('rejects a credential whose type is not public-key', function (): void {
        $payload = forgedPasskeyAssertion();
        $payload['credential']['type'] = 'password';

        $this->postJson(route('passkey.login'), $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential.type']);

        $this->assertGuest();
    });

    test('rejects a credential that is not an array', function (): void {
        $this->postJson(route('passkey.login'), ['credential' => 'nope'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential']);

        $this->assertGuest();
    });

    test('rejects an assertion when no options were issued first', function (): void {
        $this->postJson(route('passkey.login'), forgedPasskeyAssertion())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential']);

        $this->assertGuest();
    });

    test('rejects a forged assertion for an unknown credential after options were issued', function (): void {
        $this->getJson(route('passkey.login-options'))->assertOk();

        $this->postJson(route('passkey.login'), forgedPasskeyAssertion())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential']);

        $this->assertGuest();
    });

    test('rejects a forged assertion that names a real stored credential', function (): void {
        $user = User::factory()->create();
        insertPasskey($user, ['credential_id' => 'AAAA']);

        $this->getJson(route('passkey.login-options'))->assertOk();

        $this->postJson(route('passkey.login'), forgedPasskeyAssertion('AAAA'))
            ->assertStatus(422);

        $this->assertGuest();
        $this->assertDatabaseHas('passkeys', ['user_id' => $user->id, 'credential_id' => 'AAAA', 'last_used_at' => null]);
    });

    test('options are single use, a replayed submission is rejected', function (): void {
        $this->getJson(route('passkey.login-options'))->assertOk();

        $this->postJson(route('passkey.login'), forgedPasskeyAssertion())->assertStatus(422);
        $this->postJson(route('passkey.login'), forgedPasskeyAssertion())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential']);

        $this->assertGuest();
    });

    test('a non-json form post gets a redirect with errors, not a server error', function (): void {
        $this->post(route('passkey.login'), forgedPasskeyAssertion())
            ->assertSessionHasErrors('credential')
            ->assertRedirect();

        $this->assertGuest();
    });

    test('redirects an already signed-in user posting a form', function (): void {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('passkey.login'), forgedPasskeyAssertion())
            ->assertRedirect();

        $this->assertAuthenticatedAs($user);
    });
});

describe('throttle', function (): void {
    test('login answers 429 after six requests a minute', function (): void {
        for ($i = 0; $i < 6; $i++) {
            $this->postJson(route('passkey.login'), forgedPasskeyAssertion())->assertStatus(422);
        }

        $this->postJson(route('passkey.login'), forgedPasskeyAssertion())->assertStatus(429);

        $this->assertGuest();
    });

    test('the options endpoint answers 429 after six requests a minute', function (): void {
        for ($i = 0; $i < 6; $i++) {
            $this->getJson(route('passkey.login-options'))->assertOk();
        }

        $this->getJson(route('passkey.login-options'))->assertStatus(429);
    });
});
