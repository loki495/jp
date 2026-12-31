<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * Intent: access rules and handled failures of the package's management endpoints
 * (passkey.registration-options, passkey.store, passkey.destroy) and the well-known discovery
 * document. Guests are turned away (redirect to login, 401 for JSON); signed-in users need a recent
 * password confirmation (password.confirm: redirect, 423 for JSON); a user can only ever delete
 * their own passkey (403); invalid registration payloads are 422s and create nothing. No real
 * attestation is produced; only the rejection of garbage is covered here.
 */

beforeEach(function (): void {
    /** @var TestCase $this */
    $this->withoutVite(); // @phpstan-ignore method.protected (Pest binds $this to the TestCase at runtime)
});

describe('guests', function (): void {
    test('are redirected to login for registration options', function (): void {
        $this->get(route('passkey.registration-options'))->assertRedirect(route('login'));
    });

    test('get 401 json for registration options', function (): void {
        $this->getJson(route('passkey.registration-options'))->assertUnauthorized();
    });

    test('cannot store a passkey', function (): void {
        $this->postJson(route('passkey.store'), forgedPasskeyAssertion() + ['name' => 'Evil'])->assertUnauthorized();

        expect(DB::table('passkeys')->count())->toBe(0);
    });

    test('cannot delete a passkey', function (): void {
        $owner = User::factory()->create();
        $id = insertPasskey($owner);

        $this->deleteJson(route('passkey.destroy', $id))->assertUnauthorized();
        $this->delete(route('passkey.destroy', $id))->assertRedirect(route('login'));

        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    });
});

describe('signed-in users without a recent password confirmation', function (): void {
    test('are sent to the password confirmation screen for registration options', function (): void {
        $this->actingAs(User::factory()->create())
            ->get(route('passkey.registration-options'))
            ->assertRedirect(route('password.confirm'));
    });

    test('get 423 json for registration options', function (): void {
        $this->actingAs(User::factory()->create())
            ->getJson(route('passkey.registration-options'))
            ->assertStatus(423);
    });

    test('are sent to the password confirmation screen when deleting', function (): void {
        $user = User::factory()->create();
        $id = insertPasskey($user);

        $this->actingAs($user)
            ->delete(route('passkey.destroy', $id))
            ->assertRedirect(route('password.confirm'));

        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    });

    test('get 423 json when deleting through json', function (): void {
        $user = User::factory()->create();
        $id = insertPasskey($user);

        $this->actingAs($user)
            ->deleteJson(route('passkey.destroy', $id))
            ->assertStatus(423);

        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    });

    test('cannot store a passkey', function (): void {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('passkey.store'), forgedPasskeyAssertion() + ['name' => 'Laptop'])
            ->assertStatus(423);

        expect(DB::table('passkeys')->count())->toBe(0);
    });

    test('an expired confirmation counts as unconfirmed', function (): void {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time() - (int) config('auth.password_timeout') - 60])
            ->getJson(route('passkey.registration-options'))
            ->assertStatus(423);
    });
});

describe('registration options', function (): void {
    test('are returned as json for a confirmed user, bound to the APP_URL host', function (): void {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->withSession(confirmedSession())
            ->getJson(route('passkey.registration-options'))
            ->assertOk()
            ->assertJsonStructure(['options' => ['challenge', 'rp' => ['id'], 'user']]);

        expect($response->json('options.rp.id'))->toBe(parse_url((string) config('app.url'), PHP_URL_HOST));
    });

    test('exclude credentials the user already registered', function (): void {
        $user = User::factory()->create();
        // 'AAAA' is base64url for three zero bytes, a valid credential id for the exclude list.
        insertPasskey($user, ['credential_id' => 'AAAA']);

        $this->actingAs($user)
            ->withSession(confirmedSession())
            ->getJson(route('passkey.registration-options'))
            ->assertOk()
            ->assertJsonCount(1, 'options.excludeCredentials');
    });
});

describe('storing a passkey with invalid input', function (): void {
    test('rejects an empty body', function (): void {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(confirmedSession())
            ->postJson(route('passkey.store'), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'credential']);
    });

    test('rejects a missing name', function (): void {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(confirmedSession())
            ->postJson(route('passkey.store'), forgedPasskeyAssertion())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);
    });

    test('rejects an oversized name', function (): void {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(confirmedSession())
            ->postJson(route('passkey.store'), forgedPasskeyAssertion() + ['name' => str_repeat('a', 256)])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);
    });

    test('rejects a credential of the wrong type', function (): void {
        $user = User::factory()->create();

        $payload = forgedPasskeyAssertion() + ['name' => 'Laptop'];
        $payload['credential']['type'] = 'password';

        $this->actingAs($user)
            ->withSession(confirmedSession())
            ->postJson(route('passkey.store'), $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential.type']);
    });

    test('rejects a submission when no registration options were issued', function (): void {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(confirmedSession())
            ->postJson(route('passkey.store'), forgedPasskeyAssertion() + ['name' => 'Laptop'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential']);
    });

    test('rejects a forged attestation after options were issued', function (): void {
        $user = User::factory()->create();

        $this->actingAs($user)->withSession(confirmedSession());

        $this->getJson(route('passkey.registration-options'))->assertOk();

        $this->postJson(route('passkey.store'), forgedPasskeyAssertion() + ['name' => 'Laptop'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential']);
    });

    afterEach(function (): void {
        expect(DB::table('passkeys')->count())->toBe(0);
    });
});

describe('deleting a passkey', function (): void {
    test('removes the user\'s own passkey', function (): void {
        $user = User::factory()->create();
        $id = insertPasskey($user);

        $this->actingAs($user)
            ->withSession(confirmedSession())
            ->deleteJson(route('passkey.destroy', $id))
            ->assertOk();

        $this->assertDatabaseMissing('passkeys', ['id' => $id]);
    });

    test('leaves the user\'s other passkeys alone', function (): void {
        $user = User::factory()->create();
        $gone = insertPasskey($user);
        $kept = insertPasskey($user);

        $this->actingAs($user)
            ->withSession(confirmedSession())
            ->deleteJson(route('passkey.destroy', $gone))
            ->assertOk();

        $this->assertDatabaseMissing('passkeys', ['id' => $gone]);
        $this->assertDatabaseHas('passkeys', ['id' => $kept]);
    });

    test('refuses to delete another user\'s passkey', function (): void {
        $attacker = User::factory()->create();
        $victim = User::factory()->create();
        $victimPasskey = insertPasskey($victim);

        $this->actingAs($attacker)
            ->withSession(confirmedSession())
            ->deleteJson(route('passkey.destroy', $victimPasskey))
            ->assertForbidden();

        $this->assertDatabaseHas('passkeys', ['id' => $victimPasskey, 'user_id' => $victim->id]);
    });

    test('answers 404 for a passkey that does not exist', function (): void {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(confirmedSession())
            ->deleteJson(route('passkey.destroy', 999999))
            ->assertNotFound();
    });
});

describe('well-known passkey endpoints document', function (): void {
    test('is served as json to guests', function (): void {
        $this->getJson('/.well-known/passkey-endpoints')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson([
                'enroll' => route('settings.passkeys'),
                'manage' => route('settings.passkeys'),
            ]);
    });

    test('is served to signed-in users too', function (): void {
        $this->actingAs(User::factory()->create())
            ->getJson('/.well-known/passkey-endpoints')
            ->assertOk()
            ->assertJsonStructure(['enroll', 'manage']);
    });

    test('is named well-known.passkeys and lives at the well-known path', function (): void {
        expect(route('well-known.passkeys', absolute: false))->toBe('/.well-known/passkey-endpoints');
    });

    test('only answers GET', function (): void {
        $this->postJson('/.well-known/passkey-endpoints')->assertStatus(405);
    });
});
